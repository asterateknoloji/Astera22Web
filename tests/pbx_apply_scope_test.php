<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$assertSame = static function (array $expected, ?array $actual, string $message): void {
    sort($expected);
    if ($actual !== null) {
        sort($actual);
    }
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ': ' . json_encode(['expected' => $expected, 'actual' => $actual])
        );
    }
};

$assertSame(
    ['extensions.conf', 'pjsip_endpoints.conf', 'voicemail_web.conf'],
    pbx_config_names_for_actions(['extension_save']),
    'Extension scope mismatch'
);
$assertSame(
    ['extensions.conf', 'pjsip_trunks.conf'],
    pbx_config_names_for_actions(['trunk_save']),
    'Trunk scope mismatch'
);
$assertSame(
    ['extensions.conf', 'musiconhold_web.conf', 'queues_web.conf'],
    pbx_config_names_for_actions(['queue_save']),
    'Queue scope mismatch'
);
$assertSame(
    ['extensions.conf'],
    pbx_config_names_for_actions(['conference_save']),
    'Conference scope mismatch'
);
$assertSame(
    ['extensions.conf'],
    pbx_config_names_for_actions(['feature_takeover_save']),
    'Feature takeover scope mismatch'
);
$assertSame(
    [],
    pbx_config_names_for_actions(['blacklist_save']),
    'Blacklist must be AstDB-only'
);
$assertSame(
    ['chan_dahdi_web.conf', 'extensions.conf', 'system.conf'],
    pbx_config_names_for_actions(['pri_span_save']),
    'PRI scope mismatch'
);
if (pbx_config_names_for_actions(['department_save']) !== null) {
    throw new RuntimeException('Department changes must use the full safe scope');
}
if (pbx_config_names_for_actions(['unknown_action']) !== null) {
    throw new RuntimeException('Unknown actions must fall back to the full safe scope');
}

echo "PBX apply scope tests passed\n";
