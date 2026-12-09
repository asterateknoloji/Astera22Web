<?php
declare(strict_types=1);

/**
 * Bağımsız click-to-call: yalnızca AMI Originate (CRM / webphone / url_trigger yok).
 *
 * Eski çalışan PHP deseni (güvenli AMI + VM PIN ile):
 *   originateCall($CallCode.$PhoneNumber, $Extension, 'from-internal', $Extension)
 * Karşılığı:
 *   Channel PJSIP/{dahili}, Context from-{firma}, Exten {hedef}, CallerID "Aranacak" <dahili>
 *
 * Örnekler:
 *   /clicktocall.php?ext=1001&pin=1234&dial=905551112233
 *   /clicktocall.php?Extention=1001&pin=1234&PhoneNumber=905551112233
 *   /clicktocall.php?Extention=1001&pin=1234&CallCode=9&PhoneNumber=05307711717&format=json
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/ami_client.php';

if (!function_exists('ast_sanitize_id')) {
    function ast_sanitize_id(string $value): string
    {
        return preg_replace('/[^A-Za-z0-9_-]/', '', $value) ?? '';
    }
}

require_once __DIR__ . '/includes/tenant.php';

store_init();

header('Cache-Control: no-store, private');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    clicktocall_respond(['ok' => false, 'error' => 'GET gerekli'], 405, '');
}

$format = strtolower(clicktocall_query(['format']));
$ext = preg_replace(
    '/\D/',
    '',
    clicktocall_query(['ext', 'extension', 'dahili', 'Extention', 'Extension'])
) ?? '';
$pin = clicktocall_query(['pin', 'vm_pin']);
$dial = clicktocall_resolve_dial_target();
$clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

if ($ext === '' || $pin === '' || $dial === '') {
    clicktocall_respond([
        'ok' => false,
        'error' => 'ext (veya Extention), pin ve dial (veya PhoneNumber) zorunludur',
        'aliases' => [
            'extension' => ['ext', 'extension', 'dahili', 'Extention', 'Extension'],
            'dial' => ['dial', 'PhoneNumber', 'phonenumber'],
            'prefix' => ['CallCode', 'callcode', 'prefix'],
        ],
        'example' => 'clicktocall.php?ext=1001&pin=1234&dial=905551112233',
        'legacy_example' => 'clicktocall.php?Extention=1001&pin=1234&PhoneNumber=905551112233',
    ], 422, $format);
}

$rate = clicktocall_rate_state($clientIp);
if ((int) ($rate['locked_until'] ?? 0) > time()) {
    clicktocall_respond([
        'ok' => false,
        'error' => 'Çok fazla hatalı deneme. 10 dakika sonra tekrar deneyin.',
    ], 429, $format);
}

$row = clicktocall_find_extension($ext, $pin);
if ($row === null) {
    usleep(400000);
    clicktocall_rate_state($clientIp, true);
    clicktocall_respond(['ok' => false, 'error' => 'Dahili veya PIN hatalı'], 401, $format);
}

clicktocall_rate_state($clientIp, false, true);

try {
    clicktocall_originate($row, $dial);
    $exten = (string) ($row['exten'] ?? '');
    clicktocall_respond([
        'ok' => true,
        'Extention' => $exten,
        'extension' => $exten,
        'PhoneNumber' => $dial,
        'dial' => $dial,
        'message' => sprintf(
            'Aranan numara: %s. Dahili %s aranıyor; önce dahiliniz çalacak, cevaplayınca hedef numara aranır.',
            $dial,
            $exten
        ),
    ], 200, $format);
} catch (Throwable $error) {
    clicktocall_respond([
        'ok' => false,
        'error' => $error->getMessage(),
        'dial' => $dial,
        'extension' => (string) ($row['exten'] ?? ''),
    ], 422, $format);
}

/** @param list<string> $keys */
function clicktocall_query(array $keys): string
{
    foreach ($keys as $key) {
        $value = trim((string) ($_GET[$key] ?? ''));
        if ($value !== '') {
            return $value;
        }
    }
    return '';
}

function clicktocall_sanitize_dial(string $raw): string
{
    return preg_replace('/[^0-9+*#]/', '', substr(trim($raw), 0, 32)) ?? '';
}

function clicktocall_resolve_dial_target(): string
{
    $raw = clicktocall_query(['dial', 'PhoneNumber', 'phonenumber']);
    $dial = clicktocall_sanitize_dial($raw);
    if ($dial === '') {
        return '';
    }
    $callCode = clicktocall_sanitize_dial(
        clicktocall_query(['CallCode', 'callcode', 'prefix'])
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

function clicktocall_dept_outbound_ready(string $deptId): bool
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

function clicktocall_find_extension(string $extension, string $pin): ?array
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

/** Eski originateCall 4. parametresi: CallerID = dahili (harici numara değil). */
function clicktocall_agent_callerid(string $agentExten): string
{
    $digits = preg_replace('/\D+/', '', $agentExten) ?? '';
    if ($digits === '') {
        return 'Aranacak';
    }

    return sprintf('"Aranacak" <%s>', $digits);
}

/**
 * originateCall(destination, agent, context, agentCallerId) → standart callback originate.
 *
 * @param array<string, mixed> $extensionRow
 */
function clicktocall_originate(array $extensionRow, string $target): void
{
    $dept = (string) ($extensionRow['dept'] ?? '');
    $agentExten = (string) ($extensionRow['exten'] ?? '');
    $endpoint = sip_user($extensionRow);
    if ($endpoint === '' || $dept === '' || $agentExten === '') {
        throw new RuntimeException('Dahili santralde bulunamadı');
    }
    if (!preg_match('/^[0-9*#+]{2,32}$/', $target)) {
        throw new InvalidArgumentException('Geçersiz hedef numara');
    }
    $digits = preg_replace('/\D+/', '', $target) ?? '';
    if ($digits !== '' && strlen($digits) < 2) {
        throw new InvalidArgumentException('Geçersiz hedef numara');
    }
    if (!clicktocall_dept_outbound_ready($dept)) {
        throw new RuntimeException(
            'Bu departman için giden arama rotası tanımlı değil; arama başlatılamaz'
        );
    }

    $context = ctx($dept, 'from');
    $result = ami_request([
        'Action' => 'Originate',
        'Channel' => 'PJSIP/' . $endpoint,
        'Context' => $context,
        'Exten' => $target,
        'Priority' => '1',
        'CallerID' => clicktocall_agent_callerid($agentExten),
        'Timeout' => '30000',
        'Async' => 'true',
        'Variable' => 'ASTERA_CLICK_TO_CALL=1,__ASTERA_CLICK_TO_CALL=1,ASTERA_SKIP_URL_TRIGGER=1,__ASTERA_SKIP_URL_TRIGGER=1',
    ], 0.0, 10.0);

    $response = $result['response'];
    if ($response === null) {
        throw new RuntimeException($result['error'] !== '' ? $result['error'] : 'AMI bağlantısı kurulamadı');
    }
    if (strtolower((string) ($response['response'] ?? '')) !== 'success') {
        throw new RuntimeException(trim((string) ($response['message'] ?? 'AMI Originate başarısız')));
    }
}

function clicktocall_rate_file(string $ip): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'astera-clicktocall-' . hash('sha256', $ip) . '.json';
}

function clicktocall_rate_state(string $ip, bool $failed = false, bool $reset = false): array
{
    $file = clicktocall_rate_file($ip);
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

/** @param array<string, mixed> $payload */
function clicktocall_respond(array $payload, int $status, string $format): never
{
    http_response_code($status);
    if (
        $format === 'json'
        || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
    ) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $ok = !empty($payload['ok']);
    $title = $ok ? 'Arama başlatıldı' : 'Click-to-call';
    $message = (string) ($payload['message'] ?? $payload['error'] ?? '');
    $dial = (string) ($payload['PhoneNumber'] ?? $payload['dial'] ?? '');
    $extension = (string) ($payload['Extention'] ?? $payload['extension'] ?? '');
    $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
        . $h($title)
        . '</title><style>body{font-family:system-ui,sans-serif;margin:2rem;color:#1a1a1a}'
        . 'p{margin:.35rem 0}.label{font-size:.85rem;color:#666}'
        . '.dial{font-size:1.85rem;font-weight:600;letter-spacing:.03em;margin:.25rem 0 1rem}'
        . '.ext{font-size:.9rem;color:#555}'
        . '.hint{font-size:.95rem;color:#444;margin-top:1rem;max-width:32rem;line-height:1.5}'
        . '.err{color:#b00020}</style></head><body>';

    if ($ok && $dial !== '') {
        echo '<p class="label">Aranan numara</p><p class="dial">' . $h($dial) . '</p>';
        if ($extension !== '') {
            echo '<p class="ext">Dahili: ' . $h($extension) . '</p>';
        }
        if ($message !== '') {
            echo '<p class="hint">' . $h($message) . '</p>';
        }
    } else {
        if ($dial !== '') {
            echo '<p class="label">Aranan numara</p><p class="dial">' . $h($dial) . '</p>';
        }
        echo '<p class="err">' . $h($message) . '</p>';
    }
    echo '</body></html>';
    exit;
}