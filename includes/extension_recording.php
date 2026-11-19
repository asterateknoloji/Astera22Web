<?php
declare(strict_types=1);

function extension_recording_policy_fields(): array
{
    return [
        'record_inbound_external',
        'record_outbound_external',
        'record_inbound_internal',
        'record_outbound_internal',
    ];
}

function extension_recording_policy_normalize(mixed $value, string $default = 'dontcare'): string
{
    $policy = strtolower(trim((string) $value));
    if ($policy === '') {
        return $default;
    }
    if (in_array($policy, ['dont_care', "don't care", 'dc'], true)) {
        return 'dontcare';
    }
    if (!in_array($policy, ['always', 'dontcare', 'never'], true)) {
        return $default;
    }

    return $policy;
}

function extension_recording_policies(array $extension, ?array $dept = null): array
{
    $defaults = extension_recording_default_policies($extension, $dept);
    $policies = [];
    foreach (extension_recording_policy_fields() as $field) {
        if (array_key_exists($field, $extension)) {
            $policies[$field] = extension_recording_policy_normalize($extension[$field], $defaults[$field]);
        } else {
            $policies[$field] = $defaults[$field];
        }
    }
    $policies['record_on_demand'] = extension_recording_on_demand($extension);
    $policies['record_priority'] = extension_recording_priority($extension);

    return $policies;
}

function extension_recording_default_policies(array $extension = [], ?array $dept = null): array
{
    $legacy = extension_recording_legacy_default($extension, $dept ?? []);
    $fallback = $legacy ? 'always' : 'dontcare';
    return [
        'record_inbound_external' => $fallback,
        'record_outbound_external' => $fallback,
        'record_inbound_internal' => 'dontcare',
        'record_outbound_internal' => 'dontcare',
        'record_on_demand' => false,
        'record_priority' => 10,
    ];
}

function extension_recording_legacy_default(array $extension, array $dept): bool
{
    if (array_key_exists('record', $extension)) {
        return !empty($extension['record']);
    }

    return !empty($dept['record']);
}

function extension_recording_on_demand(array $extension): bool
{
    return !empty($extension['record_on_demand']);
}

function extension_recording_priority(array $extension): int
{
    $priority = (int) ($extension['record_priority'] ?? 10);
    return max(0, min(20, $priority));
}

function extension_recording_policy_ast(string $policy): string
{
    return match (extension_recording_policy_normalize($policy)) {
        'always' => 'a',
        'never' => 'n',
        default => 'd',
    };
}

function extension_recording_policies_from_post(array $post, ?array $old = null, ?array $dept = null): array
{
    $defaults = extension_recording_default_policies($old ?? [], $dept ?? []);
    $policies = [];
    foreach (extension_recording_policy_fields() as $field) {
        if (!array_key_exists($field, $post)) {
            $policies[$field] = $defaults[$field];
            continue;
        }
        $policies[$field] = extension_recording_policy_normalize($post[$field], $defaults[$field]);
    }
    $policies['record_on_demand'] = !empty($post['record_on_demand']);
    $policies['record_priority'] = extension_recording_priority(
        ['record_priority' => $post['record_priority'] ?? ($old['record_priority'] ?? 10)]
    );

    return $policies;
}

function extension_recording_legacy_record(array $policies, ?array $old, array $dept): bool
{
    foreach (extension_recording_policy_fields() as $field) {
        if (($policies[$field] ?? 'dontcare') === 'always') {
            return true;
        }
    }
    $allNever = true;
    foreach (extension_recording_policy_fields() as $field) {
        if (($policies[$field] ?? 'dontcare') !== 'never') {
            $allNever = false;
            break;
        }
    }
    if ($allNever) {
        return false;
    }

    return extension_recording_legacy_default($old ?? [], $dept);
}

function extension_recording_outbound_ast_flag(string $policy, bool $legacyEnabled): string
{
    return match (extension_recording_policy_normalize($policy)) {
        'always' => '1',
        'never' => '0',
        default => $legacyEnabled ? '1' : '0',
    };
}

function extension_recording_policy_dialplan(string $code, string $exten, string $labelSuffix): string
{
    $ext = ast_sanitize_id($exten);
    $suffix = preg_replace('/[^A-Za-z0-9_]/', '_', $labelSuffix) ?: 'x';
    $inExt = "RECPINEXT/{$code}/{$ext}";
    $outExt = "RECPOUTEXT/{$code}/{$ext}";
    $inInt = "RECPININT/{$code}/{$ext}";
    $outInt = "RECPOUTINT/{$code}/{$ext}";

    return " same => n,Set(ASTERA_REC_IS_INT=\${IF(\$[\${DB_EXISTS(INTEXT/{$code}/\${CALLERID(num)})}]?1:0)})\n"
        . " same => n,GotoIf(\$[\${ASTERA_REC_IS_INT}!=1]?recpol_{$suffix}_scenario)\n"
        . " same => n,Set(ASTERA_REC_CALLER_POL=\${DB(RECPOUTINT/{$code}/\${CALLERID(num)})})\n"
        . " same => n,GotoIf(\$[\"\${ASTERA_REC_CALLER_POL}\"=\"a\"]?recpol_{$suffix}_on)\n"
        . " same => n,GotoIf(\$[\"\${ASTERA_REC_CALLER_POL}\"=\"n\"]?recpol_{$suffix}_off)\n"
        . " same => n(recpol_{$suffix}_scenario),Set(ASTERA_REC_SCENARIO=\${IF(\$[\"\${ASTERA_RECORD_DIRECTION}\"=\"gelen\"]?"
        . "\${IF(\$[\${ASTERA_REC_IS_INT}=1]?in_int:in_ext)}:"
        . "\${IF(\$[\"\${ASTERA_RECORD_DIRECTION}\"=\"giden\"]?out_ext:"
        . "\${IF(\$[\"\${ASTERA_RECORD_TYPE}\"=\"disarama\"]?out_ext:"
        . "\${IF(\$[\${ASTERA_REC_IS_INT}=1]?in_int:in_ext)})})})})\n"
        . " same => n,GotoIf(\$[\"\${ASTERA_REC_SCENARIO}\"=\"in_ext\"]?recpol_{$suffix}_in_ext)\n"
        . " same => n,GotoIf(\$[\"\${ASTERA_REC_SCENARIO}\"=\"out_ext\"]?recpol_{$suffix}_out_ext)\n"
        . " same => n,Set(ASTERA_REC_POL=\${DB({$inInt})})\n"
        . " same => n,Goto(recpol_{$suffix}_apply)\n"
        . " same => n(recpol_{$suffix}_in_ext),Set(ASTERA_REC_POL=\${DB({$inExt})})\n"
        . " same => n,Goto(recpol_{$suffix}_apply)\n"
        . " same => n(recpol_{$suffix}_out_ext),Set(ASTERA_REC_POL=\${DB({$outExt})})\n"
        . " same => n,Goto(recpol_{$suffix}_apply)\n"
        . " same => n(recpol_{$suffix}_apply),GotoIf(\$[\"\${ASTERA_REC_POL}\"=\"a\"]?recpol_{$suffix}_on)\n"
        . " same => n,GotoIf(\$[\"\${ASTERA_REC_POL}\"=\"n\"]?recpol_{$suffix}_off)\n"
        . " same => n,Goto(recpol_{$suffix}_done)\n"
        . " same => n(recpol_{$suffix}_on),Set(ASTERA_RECORD_ENABLED=1)\n"
        . " same => n,Set(ASTERA_RECORD_POLICY_FORCE=1)\n"
        . " same => n,Goto(recpol_{$suffix}_done)\n"
        . " same => n(recpol_{$suffix}_off),Set(ASTERA_RECORD_ENABLED=0)\n"
        . " same => n,Goto(recpol_{$suffix}_done)\n"
        . " same => n(recpol_{$suffix}_done),NoOp(Kayit politikasi uygulandi)\n";
}

function extension_recording_outbound_policy_dialplan(string $code, string $routeId): string
{
    $suffix = preg_replace('/[^A-Za-z0-9_]/', '_', ast_sanitize_id($routeId)) ?: 'route';

    return " same => n,Set(ASTERA_REC_POL=\${DB(RECPOUTEXT/{$code}/\${ASTERA_OUTBOUND_AUTH_EXT})})\n"
        . " same => n,GotoIf(\$[\"\${ASTERA_REC_POL}\"=\"a\"]?recpol_out_{$suffix}_on)\n"
        . " same => n,GotoIf(\$[\"\${ASTERA_REC_POL}\"=\"n\"]?recpol_out_{$suffix}_off)\n"
        . " same => n,Goto(recpol_out_{$suffix}_done)\n"
        . " same => n(recpol_out_{$suffix}_on),Set(ASTERA_RECORD_ENABLED=1)\n"
        . " same => n,Set(ASTERA_RECORD_POLICY_FORCE=1)\n"
        . " same => n,Goto(recpol_out_{$suffix}_done)\n"
        . " same => n(recpol_out_{$suffix}_off),Set(ASTERA_RECORD_ENABLED=0)\n"
        . " same => n,Goto(recpol_out_{$suffix}_done)\n"
        . " same => n(recpol_out_{$suffix}_done),NoOp(Giden dis kayit politikasi uygulandi)\n";
}

function extension_recording_on_demand_guard_dialplan(string $code): string
{
    return " same => n,GotoIf(\$[\"\${ASTERA_RECORD_ENABLED}\"!=\"1\"]?recorddone)\n"
        . " same => n,NoOp(Istege bagli kayit RECONDEM/{$code}/\${IF(\$[\"\${ASTERA_RECORD_INTERNAL}\" != \"\"]?\${ASTERA_RECORD_INTERNAL}:\${ASTERA_RECORD_DEST})} otomatik kaydi bastirmaz)\n";
}