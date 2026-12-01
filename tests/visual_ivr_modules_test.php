<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/visual_ivr.php';
require_once dirname(__DIR__) . '/includes/visual_ivr_contexts.php';

function modules_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$document = ['variableDefinitions' => [[
    'key' => 'customer_no', 'name' => 'CustomerNo', 'type' => 'number',
    'defaultKind' => 'literal', 'defaultValue' => '1001',
    'description' => 'Müşteri numarası', 'scope' => 'channel',
    'inheritance' => 'recursive', 'sensitive' => false,
]], 'contexts' => [[
    'key' => 'main', 'name' => 'Main', 'sourceAlias' => 'main',
    'description' => '', 'role' => 'entry', 'status' => 'draft',
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'label' => 'Başla', 'config' => []],
        ['id' => 'set', 'type' => 'set_variable', 'label' => 'Set', 'config' => [
            'definitionRef' => 'customer_no', 'targetName' => 'CustomerNo',
            'scope' => 'channel', 'inheritance' => 'recursive', 'valueType' => 'number',
            'sourceType' => 'literal', 'operands' => [['type' => 'literal', 'value' => '42']],
        ]],
        ['id' => 'end', 'type' => 'hangup', 'label' => 'Kapat', 'config' => []],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'set', 'sourcePort' => 'out'],
        ['id' => 'e2', 'source' => 'set', 'target' => 'end', 'sourcePort' => 'out'],
    ],
]]];

$validation = visual_ivr_validate_document($document);
modules_assert($validation['ok'], 'Tipli değişken tanımı reddedildi: ' . implode(', ', $validation['errors']));
$preview = visual_ivr_compile_document($document, 'tenant_01', 1, 1, 22);
modules_assert(str_contains($preview['dialplan'], 'Set(__CustomerNo=1001)'), 'Varsayılan değer derlenmedi');

$secret = $document;
$secret['variableDefinitions'][0]['sensitive'] = true;
$secret['variableDefinitions'][0]['defaultKind'] = 'literal';
modules_assert(!visual_ivr_validate_document($secret)['ok'], 'Hassas düz metin varsayılan kabul edildi');

$wrongType = $document;
$wrongType['contexts'][0]['nodes'][1]['config']['valueType'] = 'string';
modules_assert(!visual_ivr_validate_document($wrongType)['ok'], 'Tanım/Set tip uyumsuzluğu kabul edildi');

$deletedDefinition = $document;
$deletedDefinition['variableDefinitions'] = [];
$deletedValidation = visual_ivr_validate_document($deletedDefinition);
modules_assert(
    !$deletedValidation['ok']
    && str_contains(implode("\n", $deletedValidation['errors']), 'değişken tanımı bulunamadı'),
    'Referanslı değişken tanımı silinince dangling Set kabul edildi'
);

$existingReference = $document;
$existingReference['contexts'][0]['nodes'][1]['config']['sourceType'] = 'existing_variable';
$existingReference['contexts'][0]['nodes'][1]['config']['operands'] = [[
    'type' => 'existing_variable', 'name' => 'MissingVariable',
]];
modules_assert(
    !visual_ivr_validate_document($existingReference)['ok'],
    'Variables modülünde bulunmayan Existing Variable kabul edildi'
);

$duplicate = $document;
$duplicate['variableDefinitions'][] = array_merge(
    $duplicate['variableDefinitions'][0],
    ['key' => 'customer_no_copy', 'name' => 'customerno']
);
modules_assert(!visual_ivr_validate_document($duplicate)['ok'], 'Büyük/küçük harf farkıyla tekrarlı ad kabul edildi');

$unsafeDefault = $document;
$unsafeDefault['variableDefinitions'][0]['defaultValue'] = "1001\nSystem(id)";
modules_assert(!visual_ivr_validate_document($unsafeDefault)['ok'], 'Yeni satırlı başlangıç değeri kabul edildi');

$migration = (string) file_get_contents(dirname(__DIR__) . '/migrations/064_visual_ivr_modules.sql');
modules_assert(str_contains($migration, 'CREATE TABLE IF NOT EXISTS ivr_variable_definitions'), 'Idempotent tablo eksik');
modules_assert(str_contains($migration, 'FOREIGN KEY (project_id, dept_id)'), 'Proje tenant FK eksik');
modules_assert(str_contains($migration, 'FOREIGN KEY (version_id, dept_id)'), 'Sürüm tenant FK eksik');
modules_assert(str_contains($migration, "ON CONFLICT (version) DO NOTHING"), 'Migration kaydı idempotent değil');
modules_assert(str_contains($migration, 'astera_ivr_guard_immutable_version'), 'Değişmez sürüm koruması eksik');

$modules = (string) file_get_contents(dirname(__DIR__) . '/includes/visual_ivr_modules.php');
modules_assert(!str_contains($modules, 'SELECT *'), 'Katalog geniş/secret sızdırabilecek SELECT kullanıyor');
modules_assert(!str_contains($modules, 'provider_ref'), 'Integration API provider secret reference sızdırıyor');

$page = (string) file_get_contents(dirname(__DIR__) . '/pages/visual_ivr.php');
$designerPage = (string) file_get_contents(dirname(__DIR__) . '/pages/visual_ivr_designer.php');
$index = (string) file_get_contents(dirname(__DIR__) . '/index.php');
$api = (string) file_get_contents(dirname(__DIR__) . '/api.php');
$script = (string) file_get_contents(dirname(__DIR__) . '/assets/js/visual-ivr.js');
foreach (['Variable Name', 'Scope / Type', 'Data Type', 'Initial Value', 'Description', 'Actions'] as $heading) {
    modules_assert(str_contains($script, $heading), 'Variables tablo sütunu eksik: ' . $heading);
}
modules_assert(!str_contains($page, 'vivrVariableDialog'), 'Değişken gridinde eski modal kaldı');
modules_assert(str_contains($page, 'vivrPasteVariables'), 'Çok satırlı pano eylemi eksik');
modules_assert(str_contains($script, 'variableUsages'), 'Silme referans taraması eksik');
modules_assert(str_contains($script, 'Kullanılan değişken silinemez'), 'Referanslı silme engeli eksik');
modules_assert(str_contains($script, 'Değişken seçin'), 'Düğüm değişken seçicisi eksik');
modules_assert(str_contains($page, 'vivrSaveVariables'), 'Grid sürüm kaydetme eylemi eksik');
modules_assert(str_contains($script, 'parseClipboardGrid'), 'Excel pano ayrıştırıcısı eksik');
modules_assert(str_contains($script, "event.key !== 'Enter'"), 'Grid klavye gezinmesi eksik');
modules_assert(str_contains($script, 'visual-ivr-context-table'), 'Context tam genişlik tablosu eksik');
modules_assert(str_contains($designerPage, 'ASTERA_VISUAL_IVR_DESIGNER'), 'Ayrı designer route eksik');
modules_assert(str_contains($index, '$permissionPage') && str_contains($index, "'visual_ivr_designer'"), 'Designer yetkisi Visual IVR yetkisine bağlı değil');
modules_assert(str_contains($script, "p: 'visual_ivr_designer'"), 'Context satırı designer route açmıyor');
modules_assert(str_contains($script, 'row.ondblclick'), 'Context çift tıklama designer eylemi eksik');
modules_assert(str_contains($api, 'Context bu tenant/proje sürümünde bulunamadı'), 'Designer tenant/context yetki engeli eksik');
modules_assert(str_contains($api, "\$context['key'] ?? ''") && str_contains($api, '$contextKey'), 'Designer context kimliği tenant belgesinde doğrulanmıyor');

echo "Visual IVR modules tests: OK\n";
