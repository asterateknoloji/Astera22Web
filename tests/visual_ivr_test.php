<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/visual_ivr.php';

function assert_true(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$graph = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'label' => 'Başla', 'x' => 0, 'y' => 0, 'config' => []],
        ['id' => 'menu', 'type' => 'dtmf', 'label' => 'Menü', 'x' => 100, 'y' => 0, 'config' => [
            'promptAudioRef' => 'custom/welcome',
            'timeoutSeconds' => 5,
            'maxAttempts' => 2,
            'options' => [
                ['digit' => '1', 'label' => 'Satış'],
                ['digit' => '2', 'label' => 'Destek'],
            ],
        ]],
        ['id' => 'sales', 'type' => 'route', 'label' => 'Satış', 'x' => 250, 'y' => 0, 'config' => [
            'targetType' => 'queue', 'targetRef' => '600', 'ringSeconds' => 30,
        ]],
        ['id' => 'support', 'type' => 'route', 'label' => 'Destek', 'x' => 250, 'y' => 150, 'config' => [
            'targetType' => 'extension', 'targetRef' => '101', 'ringSeconds' => 20,
        ]],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'menu', 'sourcePort' => 'out'],
        ['id' => 'e2', 'source' => 'menu', 'target' => 'sales', 'sourcePort' => '1'],
        ['id' => 'e3', 'source' => 'menu', 'target' => 'support', 'sourcePort' => '2'],
    ],
];

$inventory = ['audio' => ['custom/welcome'], 'queues' => ['600'], 'extensions' => ['101']];
$validation = visual_ivr_validate_graph($graph, $inventory);
assert_true($validation['ok'], 'Geçerli akış reddedildi: ' . implode(', ', $validation['errors']));

foreach ([13, 22] as $target) {
    $result = visual_ivr_compile($graph, 'tenant_01', 7, 3, $target);
    assert_true($result['target'] === 'asterisk-' . $target, 'Hedef yetenek katmanı yanlış');
    assert_true($result['ir']['schema'] === 'astera.visual-ivr.ir.v1', 'IR şeması eksik');
    assert_true(str_contains($result['dialplan'], 'Background(custom/welcome)'), 'Background üretilmedi');
    assert_true(str_contains($result['dialplan'], 'WaitExten(5)'), 'WaitExten üretilmedi');
    assert_true(str_contains($result['dialplan'], 'Queue(600)'), 'Queue üretilmedi');
    assert_true(str_contains($result['dialplan'], 'Dial(PJSIP/101,20)'), 'Güvenli PJSIP Dial üretilmedi');
    assert_true(!str_contains($result['dialplan'], 'tenant_01'), 'Context adı güvenli normalize edilmedi');
}

$duplicateStart = $graph;
$duplicateStart['nodes'][] = ['id' => 'start2', 'type' => 'start', 'config' => []];
assert_true(!visual_ivr_validate_graph($duplicateStart, $inventory)['ok'], 'Birden fazla Başlangıç kabul edildi');

$duplicateDigit = $graph;
$duplicateDigit['nodes'][1]['config']['options'][1]['digit'] = '1';
assert_true(!visual_ivr_validate_graph($duplicateDigit, $inventory)['ok'], 'Tekrarlı DTMF kabul edildi');

$unsafeTarget = $graph;
$unsafeTarget['nodes'][3]['config']['targetRef'] = '101,System(id)';
assert_true(!visual_ivr_validate_graph($unsafeTarget, $inventory)['ok'], 'Keyfi dialplan hedefi kabul edildi');

$unreachable = $graph;
$unreachable['nodes'][] = ['id' => 'orphan', 'type' => 'hangup', 'config' => []];
assert_true(!visual_ivr_validate_graph($unreachable, $inventory)['ok'], 'Erişilemeyen düğüm kabul edildi');

echo "Visual IVR tests: OK\n";
