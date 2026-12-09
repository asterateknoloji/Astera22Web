<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/visual_ivr.php';
require_once dirname(__DIR__) . '/includes/visual_ivr_contexts.php';

function context_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$document = ['contexts' => [
    [
        'key' => 'incoming', 'name' => 'Gelen Çağrı', 'sourceAlias' => 'DGFINIVR',
        'description' => 'Ana giriş', 'role' => 'entry', 'status' => 'ready',
        'nodes' => [
            ['id' => 'start_in', 'type' => 'start', 'label' => 'Başla', 'config' => []],
            ['id' => 'gosub_auth', 'type' => 'gosub_context', 'label' => 'Kimlik doğrula',
                'config' => ['targetContextKey' => 'auth', 'loopGuard' => 3]],
            ['id' => 'goto_sales', 'type' => 'goto_context', 'label' => 'Satışa geç',
                'config' => ['targetContextKey' => 'sales', 'loopGuard' => 0]],
        ],
        'edges' => [
            ['id' => 'in_e1', 'source' => 'start_in', 'target' => 'gosub_auth', 'sourcePort' => 'out'],
            ['id' => 'in_e2', 'source' => 'gosub_auth', 'target' => 'goto_sales', 'sourcePort' => 'out'],
        ],
    ],
    [
        'key' => 'auth', 'name' => 'Kimlik Doğrulama', 'sourceAlias' => 'DGFINIVR-AUTH',
        'description' => 'Gosub hedefi', 'role' => 'subroutine', 'status' => 'ready',
        'nodes' => [
            ['id' => 'start_auth', 'type' => 'start', 'label' => 'Başla', 'config' => []],
            ['id' => 'return_auth', 'type' => 'return', 'label' => 'Geri dön', 'config' => []],
        ],
        'edges' => [
            ['id' => 'auth_e1', 'source' => 'start_auth', 'target' => 'return_auth', 'sourcePort' => 'out'],
        ],
    ],
    [
        'key' => 'sales', 'name' => 'Satış', 'sourceAlias' => 'DGFINIVR-SALES',
        'description' => 'Satış terminali', 'role' => 'standard', 'status' => 'ready',
        'nodes' => [
            ['id' => 'start_sales', 'type' => 'start', 'label' => 'Başla', 'config' => []],
            ['id' => 'hangup_sales', 'type' => 'hangup', 'label' => 'Kapat', 'config' => []],
        ],
        'edges' => [
            ['id' => 'sales_e1', 'source' => 'start_sales', 'target' => 'hangup_sales', 'sourcePort' => 'out'],
        ],
    ],
]];

$validation = visual_ivr_validate_document($document);
context_assert($validation['ok'], 'Multi-context belge reddedildi: ' . implode(', ', $validation['errors']));

foreach ([13, 22] as $asterisk) {
    $preview = visual_ivr_compile_document($document, 'tenant_01', 42, 7, $asterisk);
    context_assert($preview['target'] === 'asterisk-' . $asterisk, 'Asterisk hedefi yanlış');
    context_assert($preview['ir']['schema'] === 'astera.visual-ivr.ir.v2', 'Context IR şeması yanlış');
    context_assert(count($preview['context_map']) === 3, 'Tüm contextler derlenmedi');
    context_assert(str_contains($preview['dialplan'], 'Gosub('), 'Gosub derlenmedi');
    context_assert(str_contains($preview['dialplan'], 'Goto('), 'Goto derlenmedi');
    context_assert(str_contains($preview['dialplan'], 'Return()'), 'Return derlenmedi');
    foreach ($preview['context_map'] as $compiled) {
        context_assert(strlen($compiled) <= 79, 'Asterisk context adı uzunluk sınırını aştı');
        context_assert(
            preg_match('/^[a-z0-9_.-]+$/D', $compiled) === 1,
            'Asterisk context adı güvenli değil'
        );
    }
}

$missing = $document;
$missing['contexts'][0]['nodes'][2]['config']['targetContextKey'] = 'other-tenant-context';
$missingResult = visual_ivr_validate_document($missing);
context_assert(!$missingResult['ok'], 'Eksik/tenant dışı context hedefi kabul edildi');

$wrongReturn = $document;
$wrongReturn['contexts'][2]['nodes'][1]['type'] = 'return';
context_assert(!visual_ivr_validate_document($wrongReturn)['ok'], 'Standart context içinde Return kabul edildi');

$cycle = $document;
$cycle['contexts'][2]['nodes'][1] = [
    'id' => 'hangup_sales', 'type' => 'goto_context', 'label' => 'Başa dön',
    'config' => ['targetContextKey' => 'incoming', 'loopGuard' => 0],
];
context_assert(!visual_ivr_validate_document($cycle)['ok'], 'Korumasız context döngüsü kabul edildi');
$cycle['contexts'][2]['nodes'][1]['config']['loopGuard'] = 4;
$cycle['contexts'][0]['nodes'][2]['config']['loopGuard'] = 4;
context_assert(visual_ivr_validate_document($cycle)['ok'], 'Korumalı context döngüsü reddedildi');

echo "Visual IVR context tests: OK\n";
