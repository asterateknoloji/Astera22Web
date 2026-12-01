<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/visual_ivr.php';
require_once dirname(__DIR__) . '/includes/visual_ivr_contexts.php';

function variable_http_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function variable_document(array $config): array
{
    return ['contexts' => [[
        'key' => 'main', 'name' => 'Main', 'sourceAlias' => 'main',
        'description' => '', 'role' => 'entry', 'status' => 'draft',
        'nodes' => [
            ['id' => 'start', 'type' => 'start', 'label' => 'Başla', 'config' => []],
            ['id' => 'set', 'type' => 'set_variable', 'label' => 'Set', 'config' => $config],
            ['id' => 'end', 'type' => 'hangup', 'label' => 'Kapat', 'config' => []],
        ],
        'edges' => [
            ['id' => 'e1', 'source' => 'start', 'target' => 'set', 'sourcePort' => 'out'],
            ['id' => 'e2', 'source' => 'set', 'target' => 'end', 'sourcePort' => 'out'],
        ],
    ]]];
}

$cases = [
    'literal' => [
        'valueType' => 'string', 'sourceType' => 'literal',
        'operands' => [['type' => 'literal', 'value' => 'Merhaba,(dünya)']],
        'expected' => 'Set(TestVar=Merhaba\\,\\(dünya\\))',
    ],
    'existing_variable' => [
        'valueType' => 'string', 'sourceType' => 'existing_variable',
        'operands' => [['type' => 'existing_variable', 'name' => 'CustomerNo']],
        'expected' => 'Set(TestVar=${CustomerNo})',
    ],
    'call_field' => [
        'valueType' => 'number', 'sourceType' => 'call_field',
        'operands' => [['type' => 'call_field', 'field' => 'callerid_num']],
        'expected' => 'Set(TestVar=${CALLERID(num)})',
    ],
    'system_field' => [
        'valueType' => 'string', 'sourceType' => 'system_field',
        'operands' => [['type' => 'system_field', 'field' => 'linkedid']],
        'expected' => 'Set(TestVar=${LINKEDID})',
    ],
    'concatenate' => [
        'valueType' => 'string', 'sourceType' => 'concatenate',
        'operands' => [
            ['type' => 'literal', 'value' => 'Müşteri-'],
            ['type' => 'existing_variable', 'name' => 'CustomerNo'],
        ],
        'expected' => 'Set(TestVar=Müşteri-${CustomerNo})',
    ],
];

foreach ($cases as $name => $case) {
    $config = array_merge([
        'targetName' => 'TestVar', 'scope' => 'channel', 'inheritance' => 'none',
    ], $case);
    unset($config['expected']);
    $document = variable_document($config);
    $validation = visual_ivr_validate_document($document);
    variable_http_assert($validation['ok'], $name . ' kaynağı reddedildi: ' . implode(', ', $validation['errors']));
    foreach ([13, 22] as $asterisk) {
        $preview = visual_ivr_compile_document($document, 'tenant_01', 1, 1, $asterisk);
        variable_http_assert(
            str_contains($preview['dialplan'], $case['expected']),
            $name . ' Asterisk ' . $asterisk . ' için yanlış derlendi'
        );
    }
}

foreach (['none' => 'Set(TestVar=', 'single' => 'Set(_TestVar=', 'recursive' => 'Set(__TestVar='] as $mode => $expected) {
    $document = variable_document([
        'targetName' => 'TestVar', 'scope' => 'channel', 'inheritance' => $mode,
        'valueType' => 'string', 'sourceType' => 'literal',
        'operands' => [['type' => 'literal', 'value' => 'ok']],
    ]);
    $preview = visual_ivr_compile_document($document, 'tenant_01', 1, 1, 22);
    variable_http_assert(str_contains($preview['dialplan'], $expected), $mode . ' kalıtımı yanlış');
}

$local = variable_document([
    'targetName' => 'TestVar', 'scope' => 'local', 'inheritance' => 'none',
    'valueType' => 'boolean', 'sourceType' => 'literal',
    'operands' => [['type' => 'literal', 'value' => 'true']],
]);
variable_http_assert(
    str_contains(visual_ivr_compile_document($local, 'tenant_01', 1, 1, 22)['dialplan'], 'Set(LOCAL(TestVar)=1)'),
    'Local Boolean Set yanlış derlendi'
);

foreach ([
    ['targetName' => 'EXTEN', 'value' => 'ok'],
    ['targetName' => 'Bad-Name', 'value' => 'ok'],
    ['targetName' => 'SafeName', 'value' => '${SHELL(id)}'],
    ['targetName' => 'SafeName', 'value' => "satır\nSystem(id)"],
] as $unsafe) {
    $document = variable_document([
        'targetName' => $unsafe['targetName'], 'scope' => 'channel', 'inheritance' => 'none',
        'valueType' => 'string', 'sourceType' => 'literal',
        'operands' => [['type' => 'literal', 'value' => $unsafe['value']]],
    ]);
    variable_http_assert(!visual_ivr_validate_document($document)['ok'], 'Set injection/ayrılmış ad kabul edildi');
}

$httpConfig = [
    'endpointRef' => 'validationApi', 'method' => 'GET',
    'path' => '/api/Operation/validateuser', 'requestMode' => 'query',
    'timeoutMs' => 3000, 'maxResponseBytes' => 65536, 'responseType' => 'string',
    'redirectLimit' => 0,
    'parameters' => [
        ['name' => 'IdentityNumber', 'sourceType' => 'variable', 'value' => 'CustomerNo'],
        ['name' => 'Password', 'sourceType' => 'secret_ref', 'value' => 'customerPassword'],
    ],
    'output' => [
        'name' => 'HasAccountSonuc', 'scope' => 'channel',
        'inheritance' => 'none', 'valueType' => 'string',
    ],
];
$httpDocument = ['contexts' => [[
    'key' => 'main', 'name' => 'Main', 'sourceAlias' => 'main',
    'description' => '', 'role' => 'entry', 'status' => 'draft',
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'label' => 'Başla', 'config' => []],
        ['id' => 'request', 'type' => 'http_request', 'label' => 'Doğrula', 'config' => $httpConfig],
        ['id' => 'ok', 'type' => 'hangup', 'label' => 'Başarılı', 'config' => []],
        ['id' => 'error', 'type' => 'hangup', 'label' => 'Hata', 'config' => []],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'request', 'sourcePort' => 'out'],
        ['id' => 'e2', 'source' => 'request', 'target' => 'ok', 'sourcePort' => 'success'],
        ['id' => 'e3', 'source' => 'request', 'target' => 'error', 'sourcePort' => 'error'],
    ],
]]];
$httpInventory = [
    'http_endpoints' => [[
        'key' => 'validationApi', 'scheme' => 'https', 'host' => 'api.example.com',
        'port' => 443, 'allowPrivate' => false,
    ]],
    'http_secret_refs' => [['key' => 'customerPassword']],
];
$httpValidation = visual_ivr_validate_document($httpDocument, $httpInventory);
variable_http_assert($httpValidation['ok'], 'HTTP operasyonu reddedildi: ' . implode(', ', $httpValidation['errors']));
foreach ([13, 22] as $asterisk) {
    $preview = visual_ivr_compile_document($httpValidation['document'], 'tenant_01', 1, 1, $asterisk);
    variable_http_assert($preview['deploy_ready'] === false, 'HTTP preview yayınlanabilir işaretlendi');
    variable_http_assert(str_contains($preview['dialplan'], 'PREVIEW-ONLY HTTP GET'), 'HTTP IR açıklaması eksik');
    variable_http_assert(!str_contains($preview['dialplan'], 'customerPassword'), 'Secret reference dialplan içine sızdı');
    variable_http_assert(str_contains($preview['dialplan'], 'Goto('), 'HTTP error kolu üretilmedi');
}

$sensitiveLiteral = $httpDocument;
$sensitiveLiteral['contexts'][0]['nodes'][1]['config']['parameters'][1] = [
    'name' => 'Password', 'sourceType' => 'literal', 'value' => 'plaintext',
];
variable_http_assert(
    !visual_ivr_validate_document($sensitiveLiteral, $httpInventory)['ok'],
    'Düz metin parola kabul edildi'
);
$unsafePath = $httpDocument;
$unsafePath['contexts'][0]['nodes'][1]['config']['path'] = '/api/../admin';
variable_http_assert(!visual_ivr_validate_document($unsafePath, $httpInventory)['ok'], 'Path traversal kabul edildi');
variable_http_assert(
    !visual_ivr_http_endpoint_is_safe([
        'scheme' => 'http', 'host' => '127.0.0.1', 'port' => 80, 'allowPrivate' => false,
    ]),
    'Loopback SSRF endpoint kabul edildi'
);
variable_http_assert(
    visual_ivr_http_endpoint_is_safe([
        'scheme' => 'http', 'host' => '192.168.181.87', 'port' => 8080, 'allowPrivate' => true,
    ]),
    'Admin allowlist private endpoint reddedildi'
);

$migration = (string) file_get_contents(dirname(__DIR__) . '/migrations/063_visual_ivr_http_operations.sql');
variable_http_assert(str_contains($migration, 'FOREIGN KEY (endpoint_id, dept_id)'), 'Endpoint tenant FK eksik');
variable_http_assert(str_contains($migration, 'FOREIGN KEY (secret_ref_id, dept_id)'), 'Secret tenant FK eksik');

echo "Visual IVR variable/HTTP tests: OK\n";
