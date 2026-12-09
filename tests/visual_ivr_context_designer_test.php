<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/visual_ivr.php';
require_once dirname(__DIR__) . '/includes/visual_ivr_contexts.php';

function context_designer_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$document = [
    'variableDefinitions' => [[
        'key' => 'phone_no',
        'name' => 'TelefonNo',
        'type' => 'number',
        'defaultKind' => 'runtime',
        'defaultValue' => null,
        'description' => 'Read hedefi',
        'scope' => 'channel',
        'inheritance' => 'none',
        'sensitive' => false,
    ]],
    'contexts' => [[
        'key' => 'main',
        'name' => 'Main',
        'sourceAlias' => 'main',
        'description' => '',
        'role' => 'entry',
        'status' => 'draft',
        'entries' => [[
            'key' => 'primary',
            'pattern' => '_02129313460',
            'priority' => 1,
            'description' => 'Ekrandaki exact giriş',
            'callerIdMatch' => null,
            'primary' => true,
        ]],
        'nodes' => [
            ['id' => 'start', 'type' => 'start', 'label' => 'Başla', 'config' => []],
            ['id' => 'set', 'type' => 'set_variable', 'label' => 'CallerID', 'config' => [
                'definitionRef' => 'phone_no',
                'targetName' => 'TelefonNo',
                'scope' => 'channel',
                'inheritance' => 'none',
                'valueType' => 'number',
                'sourceType' => 'call_field',
                'operands' => [['type' => 'call_field', 'field' => 'callerid_num']],
            ]],
            ['id' => 'time', 'type' => 'time_condition', 'label' => 'Mesai', 'config' => [
                'startTime' => '21:00',
                'endTime' => '09:00',
                'weekdays' => 'mon-sun',
                'monthDays' => '*',
                'months' => '*',
                'timezone' => 'Europe/Istanbul',
            ]],
            ['id' => 'read', 'type' => 'read_dtmf', 'label' => 'Tuşla', 'config' => [
                'definitionRef' => 'phone_no',
                'variableName' => 'TelefonNo',
                'promptAudioRef' => 'Dgfin/10000',
                'maxDigits' => 2,
                'attempts' => 1,
                'timeoutSeconds' => 3,
                'skipIfUnanswered' => true,
                'noAnswer' => true,
                'indicationTone' => true,
            ]],
            ['id' => 'end', 'type' => 'hangup', 'label' => 'Kapat', 'config' => []],
        ],
        'edges' => [
            ['id' => 'e1', 'source' => 'start', 'target' => 'set', 'sourcePort' => 'out'],
            ['id' => 'e2', 'source' => 'set', 'target' => 'time', 'sourcePort' => 'out'],
            ['id' => 'e3', 'source' => 'time', 'target' => 'read', 'sourcePort' => 'match'],
            ['id' => 'e4', 'source' => 'time', 'target' => 'read', 'sourcePort' => 'no_match'],
            ['id' => 'e5', 'source' => 'read', 'target' => 'end', 'sourcePort' => 'success'],
            ['id' => 'e6', 'source' => 'read', 'target' => 'end', 'sourcePort' => 'timeout'],
            ['id' => 'e7', 'source' => 'read', 'target' => 'end', 'sourcePort' => 'error'],
        ],
    ]],
];

$validation = visual_ivr_validate_document($document);
context_designer_assert(
    $validation['ok'],
    'Context designer belgesi reddedildi: ' . implode("\n", $validation['errors'])
);
context_designer_assert(
    $validation['document']['contexts'][0]['nodes'][2]['config']['overnight'] === true,
    'Geceye taşan saat aralığı normalize edilmedi'
);

foreach ([13, 22] as $asterisk) {
    $preview = visual_ivr_compile_document($document, 'tenant_01', 7, 3, $asterisk);
    $dialplan = $preview['dialplan'];
    context_designer_assert(
        str_contains($dialplan, 'exten => _02129313460,1,NoOp(Astera context main)'),
        "Asterisk $asterisk exact giriş pattern derlenmedi"
    );
    context_designer_assert(
        str_contains(
            $dialplan,
            'GotoIfTime(21:00-09:00,mon-sun,*,*,Europe/Istanbul?'
        ),
        "Asterisk $asterisk GotoIfTime/gece aralığı derlenmedi"
    );
    context_designer_assert(
        str_contains($dialplan, 'Read(TelefonNo,Dgfin/10000,2,sni,1,3)'),
        "Asterisk $asterisk Read seçenekleri derlenmedi"
    );
    context_designer_assert(
        str_contains($dialplan, '${READSTATUS}') && str_contains($dialplan, '"TIMEOUT"'),
        "Asterisk $asterisk READSTATUS dallanması derlenmedi"
    );
    context_designer_assert(
        str_contains($dialplan, 'Set(TelefonNo=${CALLERID(num)})'),
        "Asterisk $asterisk CallerID Number eşlemesi derlenmedi"
    );
}

foreach ([
    '_0212,9313460',
    "_0212\n9313460",
    '_0212(9313460)',
    '_0212;System(id)',
    '_0212 ${SHELL(id)}',
    '_X[2-',
] as $unsafePattern) {
    $unsafe = $document;
    $unsafe['contexts'][0]['entries'][0]['pattern'] = $unsafePattern;
    context_designer_assert(
        !visual_ivr_validate_document($unsafe)['ok'],
        'Güvensiz extension pattern kabul edildi: ' . json_encode($unsafePattern)
    );
}

$foreignVariable = $document;
$foreignVariable['contexts'][0]['nodes'][3]['config']['definitionRef'] = 'other_tenant_variable';
context_designer_assert(
    !visual_ivr_validate_document($foreignVariable)['ok'],
    'Read için belge/sürüm dışı değişken referansı kabul edildi'
);

$unsafeRecording = $document;
$unsafeRecording['contexts'][0]['nodes'][3]['config']['promptAudioRef'] = '../../etc/passwd';
context_designer_assert(
    !visual_ivr_validate_document($unsafeRecording, ['audio' => ['Dgfin/10000']])['ok'],
    'Read için katalog dışı dosya yolu kabul edildi'
);

$migration = (string) file_get_contents(
    dirname(__DIR__) . '/migrations/065_visual_ivr_context_designer.sql'
);
foreach ([
    'CREATE TABLE IF NOT EXISTS ivr_context_entries',
    'CREATE TABLE IF NOT EXISTS ivr_node_time_conditions',
    'CREATE TABLE IF NOT EXISTS ivr_node_reads',
    'FOREIGN KEY (definition_id, dept_id)',
    'ivr_context_entries_one_primary_uidx',
    'astera_ivr_guard_immutable_version',
    "VALUES ('065_visual_ivr_context_designer')",
] as $needle) {
    context_designer_assert(str_contains($migration, $needle), 'Migration parçası eksik: ' . $needle);
}

echo "Visual IVR context designer tests: OK\n";
