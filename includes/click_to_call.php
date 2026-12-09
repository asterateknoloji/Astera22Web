<?php
declare(strict_types=1);

require_once __DIR__ . '/extension_privacy.php';

function click_to_call_query_param(array $keys): string
{
    foreach ($keys as $key) {
        $value = trim((string) ($_GET[$key] ?? ''));
        if ($value !== '') {
            return $value;
        }
    }
    return '';
}

function click_to_call_sanitize_dial(string $raw): string
{
    return preg_replace('/[^0-9+*#]/', '', substr(trim($raw), 0, 32)) ?? '';
}

function click_to_call_resolve_dial(string $raw): string
{
    $dial = click_to_call_sanitize_dial($raw);
    if ($dial === '') {
        return '';
    }
    $callCode = click_to_call_sanitize_dial(
        click_to_call_query_param(['CallCode', 'callcode', 'prefix'])
    );
    if (
        $callCode !== ''
        && !str_starts_with($dial, $callCode)
        && !str_starts_with($dial, '90')
    ) {
        $dial = $callCode . $dial;
    }

    return $dial;
}

function click_to_call_sanitize_mode(string $raw): string
{
    $mode = strtolower(trim($raw));
    return in_array($mode, ['webrtc', 'softphone', 'desk_phone'], true) ? $mode : '';
}

function click_to_call_rate_file(string $ip): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'astera-click-to-call-' . hash('sha256', $ip) . '.json';
}

function click_to_call_rate_state(string $ip, bool $failed = false, bool $reset = false): array
{
    $file = click_to_call_rate_file($ip);
    if ($reset) {
        @unlink($file);
        return ['count' => 0, 'window' => time(), 'locked_until' => 0];
    }

    $handle = fopen($file, 'c+');
    if ($handle === false) {
        return ['count' => 0, 'window' => time(), 'locked_until' => 0];
    }
    flock($handle, LOCK_EX);
    rewind($handle);
    $state = json_decode((string) stream_get_contents($handle), true);
    if (!is_array($state)) {
        $state = [];
    }
    $now = time();
    $window = (int) ($state['window'] ?? $now);
    if ($now - $window >= 600) {
        $state = ['count' => 0, 'window' => $now, 'locked_until' => 0];
    }
    $state += ['count' => 0, 'window' => $now, 'locked_until' => 0];
    if ($failed) {
        $state['count'] = (int) $state['count'] + 1;
        if ($state['count'] >= 10) {
            $state['locked_until'] = $now + 600;
        }
    }
    rewind($handle);
    ftruncate($handle, 0);
    fwrite($handle, json_encode($state, JSON_UNESCAPED_SLASHES));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    return $state;
}

/**
 * @return array{ext:string,pin:string,dial:string,mode:string,format:string}
 */
function click_to_call_request_params(): array
{
    return [
        'ext' => preg_replace(
            '/\D/',
            '',
            click_to_call_query_param(['ext', 'extension', 'dahili', 'Extention', 'Extension'])
        ) ?? '',
        'pin' => click_to_call_query_param(['pin', 'vm_pin']),
        'dial' => click_to_call_resolve_dial(
            click_to_call_query_param(['dial', 'PhoneNumber', 'phonenumber'])
            ?: (string) ($_GET['dial'] ?? $_POST['dial'] ?? '')
        ),
        'mode' => click_to_call_sanitize_mode(click_to_call_query_param(['mode', 'phone_mode', 'cihaz'])),
        'format' => strtolower(click_to_call_query_param(['format'])),
    ];
}

function click_to_call_find_login(string $extension, string $pin, bool $webrtcOnly = false): ?array
{
    $extension = preg_replace('/\D/', '', $extension) ?? '';
    $pin = trim($pin);
    if ($extension === '' || $pin === '') {
        return null;
    }
    $matches = [];
    foreach (store_read('extensions') as $row) {
        if (strtolower((string) ($row['technology'] ?? 'pjsip')) !== 'pjsip') {
            continue;
        }
        if ($webrtcOnly && empty($row['webrtc'])) {
            continue;
        }
        $rowPin = (string) ($row['vm_pin'] ?? '');
        if (
            (string) ($row['exten'] ?? '') === $extension
            && $rowPin !== ''
            && hash_equals($rowPin, $pin)
        ) {
            $matches[] = $row;
        }
    }
    return count($matches) === 1 ? $matches[0] : null;
}

function click_to_call_allowed_modes(array $extension): array
{
    if (!function_exists('callcenter_extension_phone_modes')) {
        require_once __DIR__ . '/callcenter.php';
    }
    return callcenter_extension_phone_modes($extension);
}

function click_to_call_resolve_mode(array $extension, string $requested = ''): string
{
    $allowed = click_to_call_allowed_modes($extension);
    if ($requested !== '' && in_array($requested, $allowed, true)) {
        return $requested;
    }
    $primary = extension_phone_mode($extension);
    if (in_array($primary, $allowed, true)) {
        return $primary;
    }
    if (!empty($extension['webrtc']) && in_array('webrtc', $allowed, true)) {
        return 'webrtc';
    }
    return $allowed[0] ?? $primary;
}

function click_to_call_extension_uses_webphone_ui(array $extension, string $requestedMode = ''): bool
{
    if (empty($extension['webrtc'])) {
        return false;
    }
    return click_to_call_resolve_mode($extension, $requestedMode) === 'webrtc';
}

function click_to_call_redirect_query(array $overrides = []): string
{
    $params = array_merge(click_to_call_request_params(), $overrides);
    $query = array_filter([
        'ext' => $params['ext'],
        'pin' => $params['pin'],
        'dial' => $params['dial'],
        'mode' => $params['mode'],
        'format' => $params['format'],
    ], static fn(string $value): bool => $value !== '');
    if ($query === []) {
        return 'click_to_call.php';
    }
    return 'click_to_call.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

function click_to_call_redirect_from_webphone(): never
{
    redirect(click_to_call_redirect_query());
}

/** Caller ID name on the agent ring leg; also used to suppress CRM/url triggers. */
function click_to_call_caller_name(): string
{
    return 'Aranacak';
}

/** Eski originateCall 4. parametresi: CallerID = dahili (harici numara değil). */
function click_to_call_agent_display_callerid(string $agentExten): string
{
    $digits = preg_replace('/\D+/', '', $agentExten) ?? '';
    if ($digits === '') {
        return click_to_call_caller_name();
    }

    return sprintf('"%s" <%s>', click_to_call_caller_name(), $digits);
}

function click_to_call_dept_outbound_ready(string $deptId): bool
{
    foreach (store_read('outbound') as $route) {
        if ((string) ($route['dept'] ?? '') !== $deptId) {
            continue;
        }
        $trunkIds = is_array($route['trunks'] ?? null)
            ? array_values(array_filter(array_map('strval', $route['trunks'])))
            : [];
        $primary = trim((string) ($route['trunk'] ?? ''));
        if ($primary !== '') {
            $trunkIds[] = $primary;
        }
        if (array_filter($trunkIds)) {
            return true;
        }
    }
    return false;
}

/**
 * @return array<string, string>
 */
function click_to_call_originate_action(
    string $endpoint,
    string $deptId,
    string $target,
    string $agentExten
): array {
    if (!function_exists('ctx')) {
        require_once __DIR__ . '/tenant.php';
    }
    return [
        'Action' => 'Originate',
        'Channel' => 'PJSIP/' . $endpoint,
        'Context' => ctx($deptId, 'from'),
        'Exten' => $target,
        'Priority' => '1',
        'CallerID' => click_to_call_agent_display_callerid($agentExten),
        'Timeout' => '30000',
        'Async' => 'true',
        'Variable' => 'ASTERA_CLICK_TO_CALL=1,__ASTERA_CLICK_TO_CALL=1,ASTERA_SKIP_URL_TRIGGER=1,__ASTERA_SKIP_URL_TRIGGER=1',
    ];
}

function click_to_call_originate(array $extensionRow, string $target): void
{
    if (!function_exists('callcenter_ami_action')) {
        require_once __DIR__ . '/callcenter.php';
    }
    $dept = (string) ($extensionRow['dept'] ?? '');
    $exten = (string) ($extensionRow['exten'] ?? '');
    $endpoint = sip_user($extensionRow);
    if ($endpoint === '' || $dept === '' || $exten === '') {
        throw new RuntimeException('Dahili santralde bulunamadı');
    }
    if (!preg_match('/^[0-9*#+]{2,32}$/', $target)) {
        throw new InvalidArgumentException('Geçersiz hedef numara');
    }
    $digits = preg_replace('/\D+/', '', $target) ?? '';
    if ($digits !== '' && strlen($digits) < 2) {
        throw new InvalidArgumentException('Geçersiz hedef numara');
    }
    $live = callcenter_ami_snapshot();
    $owned = callcenter_owned_channels($endpoint, (array) ($live['channel_events'] ?? []));
    if ($owned) {
        throw new RuntimeException('Dahilide zaten etkin bir çağrı var');
    }
    if (!click_to_call_dept_outbound_ready($dept)) {
        throw new RuntimeException(
            'Bu departman için giden arama rotası tanımlı değil; click-to-call tamamlanamaz'
        );
    }
    callcenter_ami_action(click_to_call_originate_action($endpoint, $dept, $target, $exten));
}

function click_to_call_start_webphone_session(array $extensionRow, string $dial = ''): never
{
    session_regenerate_id(true);
    $_SESSION['webphone_extension_id'] = (string) ($extensionRow['id'] ?? '');
    $path = 'webphone.php';
    if ($dial !== '') {
        $path .= '?dial=' . rawurlencode($dial);
    }
    redirect($path);
}

function click_to_call_respond(array $payload, int $status = 200): never
{
    http_response_code($status);
    $format = strtolower((string) ($payload['format'] ?? ''));
    unset($payload['format']);
    if ($format === 'json' || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $title = !empty($payload['ok']) ? 'Arama hazır' : 'Click-to-call';
    $message = (string) ($payload['message'] ?? $payload['error'] ?? '');
    $dial = (string) ($payload['dial'] ?? '');
    $extension = (string) ($payload['extension'] ?? '');
    $ok = !empty($payload['ok']);
    $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
        . $h($title)
        . '</title>';
    if ($ok && $dial !== '') {
        echo '<style>body{font-family:system-ui,sans-serif;margin:2rem;color:#1a1a1a}'
            . 'p{margin:.35rem 0}.label{font-size:.85rem;color:#666}'
            . '.dial{font-size:1.85rem;font-weight:600;letter-spacing:.03em;margin:.25rem 0 1rem}'
            . '.ext{font-size:.9rem;color:#555}'
            . '.hint{font-size:.95rem;color:#444;margin-top:1rem;max-width:32rem;line-height:1.5}</style>';
    }
    echo '</head><body>';
    if ($ok && $dial !== '') {
        echo '<p class="label">Aranacak numara</p><p class="dial">' . $h($dial) . '</p>';
        if ($extension !== '') {
            echo '<p class="ext">Dahili: ' . $h($extension) . '</p>';
        }
        if ($message !== '') {
            echo '<p class="hint">' . $h($message) . '</p>';
        }
    } else {
        echo '<p>' . $h($message) . '</p>';
    }
    echo '</body></html>';
    exit;
}