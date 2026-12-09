<?php
declare(strict_types=1);

function extension_phone_mode(array $extension): string
{
    if (strtolower((string) ($extension['technology'] ?? 'pjsip')) !== 'pjsip') {
        return 'desk_phone';
    }
    $modes = $extension['phone_modes'] ?? [];
    if (!is_array($modes)) {
        $modes = [$modes];
    }
    return (string) ($modes[0] ?? (!empty($extension['webrtc']) ? 'webrtc' : 'softphone'));
}

function extension_identity_privacy(array $extension): array
{
    $clientMode = in_array(extension_phone_mode($extension), ['softphone', 'webrtc'], true);
    return [
        'mask_incoming_number' => $clientMode && !empty($extension['mask_incoming_number']),
        'mask_outgoing_number' => $clientMode && !empty($extension['mask_outgoing_number']),
        'show_short_numbers' => !array_key_exists('show_short_numbers', $extension)
            || !empty($extension['show_short_numbers']),
    ];
}

function extension_identity_masked(array $extension, string $direction): bool
{
    $policy = extension_identity_privacy($extension);
    return !empty($policy[$direction === 'incoming'
        ? 'mask_incoming_number'
        : 'mask_outgoing_number']);
}

function extension_mask_phone_number(string $value, array $policy = []): string
{
    if (!preg_match('/\d/u', $value)) {
        return $value;
    }
    if (substr_count($value, '*') >= 4) {
        return $value;
    }
    if (stripos($value, 'sip:') !== false) {
        return preg_replace_callback(
            '/sip:([^@;>\s]+)/iu',
            static fn(array $match): string => 'sip:' . extension_mask_phone_number($match[1], $policy),
            $value
        ) ?? $value;
    }
    if (!preg_match('/^[+*#().\s-]*\d[0-9+*#().\s-]*$/u', trim($value))) {
        return $value;
    }
    preg_match_all('/\d/u', $value, $matches, PREG_OFFSET_CAPTURE);
    $digits = $matches[0] ?? [];
    $showShortNumbers = !array_key_exists('show_short_numbers', $policy)
        || !empty($policy['show_short_numbers']);
    if (count($digits) <= 7 && $showShortNumbers) {
        return $value;
    }
    $maskCount = count($digits) <= 7 ? count($digits) : min(4, count($digits));
    for ($index = count($digits) - 1; $index >= count($digits) - $maskCount; $index--) {
        $value = substr_replace($value, '*', $digits[$index][1], 1);
    }
    return $value;
}

function extension_redact_identity(array $extension, string $direction, array $payload): array
{
    if (!extension_identity_masked($extension, $direction)) {
        return $payload;
    }
    $policy = extension_identity_privacy($extension);
    foreach (['num', 'number', 'peer', 'remote_number', 'remote_uri', 'caller', 'caller_name', 'name'] as $key) {
        if (array_key_exists($key, $payload)) {
            $payload[$key] = extension_mask_phone_number((string) $payload[$key], $policy);
        }
    }
    $payload['identity_masked'] = true;
    return $payload;
}
