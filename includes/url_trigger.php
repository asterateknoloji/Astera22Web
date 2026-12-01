<?php
declare(strict_types=1);

function url_trigger_caller_is_masked(string $number): bool
{
    return str_contains($number, '*');
}

function url_trigger_click_to_call_marker(): string
{
    return function_exists('click_to_call_caller_name')
        ? click_to_call_caller_name()
        : 'Aranacak';
}

function url_trigger_is_click_to_call_caller(?string $callerName): bool
{
    $name = trim((string) $callerName, " \"\t");
    if ($name === '') {
        return false;
    }
    return strcasecmp($name, url_trigger_click_to_call_marker()) === 0;
}

/**
 * AMI click-to-call agent ring leg: harici numara channel exten'de kalır;
 * CallerID genelde dahili numarasıdır (eski originateCall 4. parametresi).
 */
function url_trigger_is_click_to_call_agent_leg(
    ?string $callerName,
    string $callerNum,
    string $ownExtension,
    string $channelExten,
    string $application
): bool {
    if ($application === 'Dial') {
        return false;
    }
    if (url_trigger_is_click_to_call_caller($callerName)) {
        return true;
    }
    $callerNum = preg_replace('/\D+/', '', $callerNum) ?? '';
    $channelExten = preg_replace('/\D+/', '', $channelExten) ?? '';
    if ($ownExtension === '' || $callerNum === '') {
        return false;
    }
    if ($callerNum !== $ownExtension) {
        return false;
    }
    return $channelExten !== ''
        && $channelExten !== $ownExtension
        && strlen($channelExten) >= 7;
}

function url_trigger_blf_leg_should_skip(array $row): bool
{
    if (!empty($row['skip_url_trigger'])) {
        return true;
    }
    if ((string) ($row['direction'] ?? '') === 'outgoing') {
        return true;
    }

    return false;
}

function url_trigger_caller_digits(string $number): string
{
    if (url_trigger_caller_is_masked($number)) {
        return '';
    }
    return preg_replace('/\D+/', '', trim($number)) ?? '';
}

function url_trigger_normalize_number(string $number, string $format): string
{
    if (url_trigger_caller_is_masked($number)) {
        return '';
    }
    $number = trim($number);
    $digits = url_trigger_caller_digits($number);
    if ($format === 'e164_tr') {
        if (str_starts_with($digits, '90')) {
            return '+' . $digits;
        }
        if (str_starts_with($digits, '0')) {
            return '+90' . substr($digits, 1);
        }
        return $digits !== '' ? '+90' . $digits : '';
    }
    return $format === 'raw' ? $number : $digits;
}

function url_trigger_build_url(
    array $config,
    string $caller,
    string $extension,
    string $event,
    string $callId = ''
): string {
    $template = trim((string) ($config['url_template'] ?? ''));
    $caller = url_trigger_normalize_number(
        $caller,
        (string) ($config['number_format'] ?? 'digits')
    );
    if ($caller === '') {
        return '';
    }
    $replacements = [
        '{caller}' => rawurlencode($caller),
        '{extension}' => rawurlencode($extension),
        '{department}' => rawurlencode((string) ($config['dept'] ?? '')),
        '{event}' => rawurlencode($event),
        '{callid}' => rawurlencode($callId),
    ];
    $url = strtr($template, $replacements);
    if (!str_contains($template, '{caller}')) {
        $url .= rawurlencode($caller);
    }
    return $url;
}

function url_trigger_valid_template(string $template): bool
{
    $probe = strtr(trim($template), [
        '{caller}' => '905551112233',
        '{extension}' => '1001',
        '{department}' => 'firma',
        '{event}' => 'ring',
        '{callid}' => '1790168846.436',
    ]);
    $parts = parse_url($probe);
    return is_array($parts)
        && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        && trim((string) ($parts['host'] ?? '')) !== '';
}

function url_trigger_enabled_for_extension(array $config, ?array $extension): bool
{
    $preference = (string) ($extension['crm_trigger'] ?? 'inherit');
    return match ($preference) {
        'enabled' => true,
        'disabled' => false,
        default => !empty($config['enabled']),
    };
}

function browser_url_trigger_payload(
    ?array $config,
    array $extension,
    string $dept
): ?array {
    if (
        !$config
        || empty($config['url_template'])
        || !url_trigger_enabled_for_extension($config, $extension)
    ) {
        return null;
    }
    $mode = (string) ($config['mode'] ?? 'both');
    if (!in_array($mode, ['browser', 'both'], true)) {
        return null;
    }
    return [
        'url_template' => (string) ($config['url_template'] ?? ''),
        'trigger' => (string) ($config['trigger'] ?? 'ring'),
        'number_format' => (string) ($config['number_format'] ?? 'digits'),
        'min_digits' => max(1, min(32, (int) ($config['min_digits'] ?? 7))),
        'dept' => $dept,
    ];
}

function url_trigger_caller_allowed(string $caller, array $config): bool
{
    $digits = url_trigger_caller_digits($caller);
    if ($digits === '') {
        return false;
    }
    $minimum = max(1, min(32, (int) ($config['min_digits'] ?? 7)));
    return strlen($digits) >= $minimum;
}

function softphone_crm_token_create(array $extension, int $ttlSeconds = 120): string
{
    $payload = json_encode([
        'extension_id' => (string) ($extension['id'] ?? ''),
        'expires_at' => time() + max(30, min(300, $ttlSeconds)),
        'nonce' => bin2hex(random_bytes(8)),
    ], JSON_UNESCAPED_SLASHES);
    if ($payload === false || ($extension['id'] ?? '') === '') {
        return '';
    }
    $encoded = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    $signature = hash_hmac('sha256', 'softphone-crm|' . $encoded, AMI_SECRET, true);
    return $encoded . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
}

function softphone_crm_token_extension(string $token): ?array
{
    $parts = explode('.', trim($token), 2);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        return null;
    }
    $expected = rtrim(strtr(base64_encode(
        hash_hmac('sha256', 'softphone-crm|' . $parts[0], AMI_SECRET, true)
    ), '+/', '-_'), '=');
    if (!hash_equals($expected, $parts[1])) {
        return null;
    }
    $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
    $payload = $decoded === false ? null : json_decode($decoded, true);
    $expiresAt = (int) ($payload['expires_at'] ?? 0);
    if (
        !is_array($payload)
        || $expiresAt < time()
        || $expiresAt > time() + 300
    ) {
        return null;
    }
    $extension = find_by(
        'extensions',
        'id',
        (string) ($payload['extension_id'] ?? '')
    );
    return softphone_crm_extension_allowed($extension) ? $extension : null;
}

function softphone_crm_extension_allowed(?array $extension): bool
{
    if (!$extension || empty($extension['dept'])) {
        return false;
    }
    $trigger = find_by('url_triggers', 'dept', (string) $extension['dept']);
    return $trigger
        && url_trigger_enabled_for_extension($trigger, $extension)
        && in_array((string) ($trigger['mode'] ?? 'both'), ['browser', 'both'], true);
}

function url_trigger_request(string $url): array
{
    $parts = parse_url($url);
    if (
        !is_array($parts)
        || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || empty($parts['host'])
    ) {
        return ['ok' => false, 'code' => 0, 'error' => 'Geçersiz tetikleme URL’si'];
    }
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 3,
            'ignore_errors' => true,
            'header' => "User-Agent: ASTERA-URL-Trigger/1.0\r\nConnection: close\r\n",
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    $headers = $http_response_header ?? [];
    $code = 0;
    if (isset($headers[0]) && preg_match('/\s(\d{3})\s/', $headers[0], $match)) {
        $code = (int) $match[1];
    }
    return [
        'ok' => $body !== false && $code >= 200 && $code < 400,
        'code' => $code,
        'error' => $body === false ? 'URL çağrısı başarısız' : null,
    ];
}
