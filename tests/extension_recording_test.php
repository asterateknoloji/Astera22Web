<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/extension_recording.php';
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$policies = extension_recording_policies_from_post([
    'record_inbound_external' => 'always',
    'record_outbound_external' => 'never',
    'record_inbound_internal' => 'dontcare',
    'record_outbound_internal' => 'invalid',
    'record_on_demand' => '1',
    'record_priority' => '42',
], null, ['record' => true]);

$assert($policies['record_inbound_external'] === 'always', 'Inbound external not stored');
$assert($policies['record_outbound_external'] === 'never', 'Outbound external not stored');
$assert($policies['record_inbound_internal'] === 'dontcare', 'Inbound internal fallback failed');
$assert($policies['record_outbound_internal'] === 'dontcare', 'Invalid policy must fall back to dontcare');
$assert($policies['record_on_demand'] === true, 'On demand must be true');
$assert($policies['record_priority'] === 20, 'Priority must clamp to 20');

$legacy = extension_recording_legacy_record($policies, null, ['record' => false]);
$assert($legacy === true, 'Any always policy should keep legacy record enabled');

$allNever = extension_recording_policies_from_post([
    'record_inbound_external' => 'never',
    'record_outbound_external' => 'never',
    'record_inbound_internal' => 'never',
    'record_outbound_internal' => 'never',
], null, []);
$assert(
    extension_recording_legacy_record($allNever, null, ['record' => true]) === false,
    'All-never policy must disable legacy record'
);

$assert(extension_recording_policy_ast('always') === 'a', 'Ast mapping failed');
$assert(extension_recording_outbound_ast_flag('never', true) === '0', 'Outbound never must win');

$dontcareAll = extension_recording_policies_from_post([
    'record_inbound_external' => 'dontcare',
    'record_outbound_external' => 'dontcare',
    'record_inbound_internal' => 'dontcare',
    'record_outbound_internal' => 'dontcare',
], ['record' => true], ['record' => true]);
$assert(
    extension_recording_legacy_record($dontcareAll, ['record' => true], ['record' => true]) === true,
    'Dontcare policies must preserve legacy recording'
);
$assert(
    extension_recording_outbound_ast_flag('dontcare', true) === '1',
    'Dontcare outbound must follow legacy enabled flag'
);
$assert(
    extension_recording_outbound_ast_flag('dontcare', false) === '0',
    'Dontcare outbound must follow legacy disabled flag'
);

$inboundPolicyDialplan = extension_recording_policy_dialplan('120', '121', '120_121');
$assert(
    str_contains($inboundPolicyDialplan, 'ASTERA_RECORD_TYPE}"="disarama"'),
    'Inbound policy must classify outbound legs via record type'
);
$assert(
    !str_contains($inboundPolicyDialplan, 'recpol_120_121_out_int'),
    'Inbound policy must not misclassify unknown direction as outbound-internal'
);
$assert(
    str_contains($inboundPolicyDialplan, 'RECPOUTINT/120/${CALLERID(num)}'),
    'Inbound policy must honor caller outbound-internal policy'
);

$outboundPolicyDialplan = extension_recording_outbound_policy_dialplan('120', '120out1');
$assert(
    str_contains($outboundPolicyDialplan, 'recpol_out_120out1_on'),
    'Outbound policy labels must be unique per route'
);

$onDemandGuard = extension_recording_on_demand_guard_dialplan('120');
$assert(
    substr_count($onDemandGuard, '?recorddone)') === 1,
    'On-demand guard may only skip recording when ASTERA_RECORD_ENABLED is not 1'
);
$assert(
    !str_contains($onDemandGuard, 'ASTERA_REC_ONDEM'),
    'On-demand guard must not suppress automatic recording'
);

echo "extension recording tests passed\n";