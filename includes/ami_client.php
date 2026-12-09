<?php
declare(strict_types=1);

// Panel AMI'ye kendisi Login olmaz: canlı durum ve işlemler bin/ami_daemon.php
// (astera-ami.service) üzerindeki tek kalıcı AMI oturumundan geçer. Servis
// çalışmıyorsa okuma istekleri tüm PHP-FPM işçileri arasında dosya kilidiyle
// paylaşılan, saniyede en fazla bir kısa AMI oturumuna düşer; böylece servis
// kesintisi bağlantı fırtınasına dönüşmez.

if (!defined('AMI_DAEMON_ENDPOINT')) {
    define(
        'AMI_DAEMON_ENDPOINT',
        function_exists('astera_env')
            ? astera_env('ASTERA_AMI_DAEMON_ENDPOINT', '/run/astera-ami/ami.sock')
            : '/run/astera-ami/ami.sock'
    );
}
if (!defined('AMI_FALLBACK_TTL')) {
    define('AMI_FALLBACK_TTL', 2.0);
}

function ami_clean_value(mixed $value): string
{
    return str_replace(["\r", "\n"], '', (string) $value);
}

/**
 * @param array<string, mixed> $fields
 * @return array<string, string>
 */
function ami_clean_fields(array $fields): array
{
    $clean = [];
    foreach ($fields as $name => $value) {
        $cleanName = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $name) ?? '';
        if ($cleanName === '' || strcasecmp($cleanName, 'ActionID') === 0) {
            continue;
        }
        $clean[$cleanName] = ami_clean_value($value);
    }
    return $clean;
}

function ami_encode_action(array $fields, string $actionId): string
{
    $payload = '';
    foreach (ami_clean_fields($fields) as $name => $value) {
        $payload .= $name . ': ' . $value . "\r\n";
    }
    return $payload . 'ActionID: ' . $actionId . "\r\n\r\n";
}

/**
 * Parses one AMI message block. Header names are lowercased; repeated headers
 * (for example Command "Output:" lines) are joined with a newline.
 *
 * @return array<string, string>
 */
function ami_parse_message(string $block): array
{
    $message = [];
    foreach (preg_split('/\r?\n/', $block) ?: [] as $line) {
        if (!str_contains($line, ':')) {
            continue;
        }
        [$key, $value] = explode(':', $line, 2);
        $key = strtolower(trim($key));
        $value = trim($value);
        $message[$key] = isset($message[$key]) ? $message[$key] . "\n" . $value : $value;
    }
    return $message;
}

/**
 * Feeds one AMI message into a pending action result.
 * Returns true when the action (and its event list, if any) is complete.
 */
function ami_collect_message(array &$result, array $message): bool
{
    if ($result['response'] === null) {
        if (!isset($message['response'])) {
            return false;
        }
        $result['response'] = $message;
        $status = strtolower((string) $message['response']);
        return $status === 'error' || strtolower((string) ($message['eventlist'] ?? '')) !== 'start';
    }
    if (!isset($message['event'])) {
        return false;
    }
    $result['events'][] = $message;
    return strtolower((string) ($message['eventlist'] ?? '')) === 'complete'
        || str_ends_with(strtolower((string) $message['event']), 'complete');
}

/**
 * One request/response exchange with the AMI daemon. Returns null when the
 * daemon is not reachable (socket missing, refused, or no reply).
 */
function ami_daemon_call(array $requests, float $timeout = 10.0): ?array
{
    static $downUntil = 0.0;
    $endpoint = AMI_DAEMON_ENDPOINT;
    if ($endpoint === '' || microtime(true) < $downUntil) {
        return null;
    }
    $isTcp = str_starts_with($endpoint, 'tcp://');
    if (!$isTcp && (PHP_OS_FAMILY === 'Windows' || !file_exists($endpoint))) {
        return null;
    }
    $socket = @stream_socket_client($isTcp ? $endpoint : 'unix://' . $endpoint, $errorNumber, $errorMessage, 0.5);
    if (!is_resource($socket)) {
        $downUntil = microtime(true) + 5.0;
        return null;
    }
    $payload = '';
    foreach (array_values($requests) as $index => $request) {
        $payload .= json_encode(['id' => $index] + $request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
    $replies = [];
    try {
        stream_set_timeout($socket, (int) ceil($timeout + 2));
        if (@fwrite($socket, $payload) !== strlen($payload)) {
            return null;
        }
        $deadline = microtime(true) + $timeout + 2.0;
        while (count($replies) < count($requests) && microtime(true) < $deadline) {
            $line = fgets($socket);
            if ($line === false) {
                break;
            }
            $reply = json_decode($line, true);
            if (is_array($reply) && isset($reply['id'])) {
                $replies[(int) $reply['id']] = $reply;
            }
        }
    } finally {
        fclose($socket);
    }
    return $replies;
}

/**
 * Executes AMI actions. With the daemon up they share its single AMI session;
 * otherwise one short direct AMI session is used (user-initiated writes only
 * reach this path, reads go through ami_live_views()).
 *
 * @param list<array<string, mixed>> $actions
 * @return list<array{response: ?array, events: list<array>, error: string}>
 */
function ami_request_many(array $actions, float $cacheTtl = 0.0, float $timeout = 10.0): array
{
    $actions = array_values($actions);
    if (!$actions) {
        return [];
    }
    $requests = array_map(static fn(array $fields): array => [
        'op' => 'action',
        'fields' => ami_clean_fields($fields),
        'ttl' => max(0.0, min(10.0, $cacheTtl)),
        'timeout' => max(1.0, min(60.0, $timeout)),
    ], $actions);
    $replies = ami_daemon_call($requests, $timeout);
    $results = [];
    $retry = [];
    foreach ($actions as $index => $fields) {
        $reply = $replies === null ? null : ($replies[$index] ?? false);
        if ($reply === null || (is_array($reply) && empty($reply['sent']))) {
            $retry[$index] = $fields;
            continue;
        }
        // false: the daemon accepted the request but did not answer; re-sending could duplicate a write.
        $results[$index] = $reply === false
            ? ['response' => null, 'events' => [], 'error' => 'AMI servisi yanıt vermedi']
            : [
                'response' => is_array($reply['response'] ?? null) ? $reply['response'] : null,
                'events' => is_array($reply['events'] ?? null) ? $reply['events'] : [],
                'error' => (string) ($reply['error'] ?? ''),
            ];
    }
    if ($retry) {
        $direct = ami_direct_request_many(array_values($retry), $timeout);
        foreach (array_keys($retry) as $position => $index) {
            $results[$index] = $direct[$position];
        }
    }
    ksort($results);
    return array_values($results);
}

/**
 * @return array{response: ?array, events: list<array>, error: string}
 */
function ami_request(array $fields, float $cacheTtl = 0.0, float $timeout = 10.0): array
{
    return ami_request_many([$fields], $cacheTtl, $timeout)[0];
}

/**
 * Live datasets kept by the daemon. Each view maps to the AMI action used to
 * (re)build it; Command views return CLI text in 'output'.
 */
function ami_view_actions(): array
{
    return [
        'queues' => ['Action' => 'QueueStatus'],
        'channels' => ['Action' => 'CoreShowChannels'],
        'channels_concise' => ['Action' => 'Command', 'Command' => 'core show channels concise'],
        'endpoints' => ['Action' => 'Command', 'Command' => 'pjsip show endpoints'],
    ];
}

/**
 * Returns live views from the daemon cache, or (daemon down) from a shared,
 * rate-limited direct AMI read.
 *
 * @param list<string> $views
 * @return array{source: string, ok: bool, views: array<string, array{events: list<array>, output: string, updated_at: float, ok: bool}>}
 */
function ami_live_views(array $views): array
{
    $known = ami_view_actions();
    $views = array_values(array_unique(array_filter($views, static fn($view): bool => isset($known[$view]))));
    sort($views);
    $replies = ami_daemon_call([['op' => 'snapshot', 'views' => $views]], 8.0);
    $reply = $replies[0] ?? null;
    if (is_array($reply) && !empty($reply['ok']) && is_array($reply['views'] ?? null)) {
        $result = ['source' => 'daemon', 'ok' => true, 'views' => []];
        foreach ($views as $view) {
            $data = (array) ($reply['views'][$view] ?? []);
            $viewOk = !empty($data['ok']);
            $result['ok'] = $result['ok'] && $viewOk;
            $result['views'][$view] = [
                'events' => (array) ($data['events'] ?? []),
                'output' => (string) ($data['output'] ?? ''),
                'updated_at' => (float) ($data['updated_at'] ?? 0),
                'ok' => $viewOk,
            ];
        }
        if ($result['ok']) {
            return $result;
        }
    }
    return ami_live_views_direct($views);
}

/**
 * Daemon-down path: all PHP workers share one file-locked result per view set,
 * so at most one direct AMI login happens per AMI_FALLBACK_TTL seconds.
 */
function ami_live_views_direct(array $views): array
{
    $known = ami_view_actions();
    $empty = ['source' => 'none', 'ok' => false, 'views' => array_fill_keys(
        $views,
        ['events' => [], 'output' => '', 'updated_at' => 0.0, 'ok' => false]
    )];
    $cacheFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'astera-ami-live-' . sha1(implode(',', $views)) . '.json';
    $readCache = static function () use ($cacheFile): ?array {
        $raw = @file_get_contents($cacheFile);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || (float) ($data['fetched_at'] ?? 0) < microtime(true) - AMI_FALLBACK_TTL) {
            return null;
        }
        return $data['result'] ?? null;
    };
    if (($cached = $readCache()) !== null) {
        return $cached;
    }
    $lock = @fopen($cacheFile . '.lock', 'c');
    if ($lock === false) {
        return $empty;
    }
    try {
        $deadline = microtime(true) + 4.0;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) > $deadline) {
                return $empty;
            }
            usleep(50000);
        }
        if (($cached = $readCache()) !== null) {
            return $cached;
        }
        $actions = array_map(static fn(string $view): array => $known[$view], $views);
        $direct = ami_direct_request_many($actions, 8.0);
        $result = ['source' => 'direct', 'ok' => true, 'views' => []];
        foreach ($views as $index => $view) {
            $item = $direct[$index];
            $status = strtolower((string) ($item['response']['response'] ?? ''));
            $viewOk = $item['error'] === '' && in_array($status, ['success', 'follows'], true);
            $result['ok'] = $result['ok'] && $viewOk;
            $result['views'][$view] = [
                'events' => $item['events'],
                'output' => (string) ($item['response']['output'] ?? ''),
                'updated_at' => microtime(true),
                'ok' => $viewOk,
            ];
        }
        if (!$result['ok']) {
            $result['source'] = 'none';
        }
        @file_put_contents(
            $cacheFile,
            json_encode(['fetched_at' => microtime(true), 'result' => $result], JSON_INVALID_UTF8_SUBSTITUTE),
            LOCK_EX
        );
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Event-maintained state (device/extension/agent) straight from the daemon.
 * Returns null when the daemon is unavailable.
 */
function ami_daemon_state(): ?array
{
    $replies = ami_daemon_call([['op' => 'state']], 3.0);
    $reply = $replies[0] ?? null;
    return is_array($reply) && !empty($reply['ok']) ? (array) ($reply['state'] ?? []) : null;
}

/**
 * Legacy path: one short-lived AMI login for the given actions.
 *
 * @return list<array{response: ?array, events: list<array>, error: string}>
 */
function ami_direct_request_many(array $actions, float $timeout = 10.0): array
{
    $failed = static fn(string $error): array => array_map(
        static fn(): array => ['response' => null, 'events' => [], 'error' => $error],
        $actions
    );
    $errorNumber = 0;
    $errorMessage = '';
    $socket = @fsockopen(PBX_HOST, AMI_PORT, $errorNumber, $errorMessage, 2.0);
    if (!is_resource($socket)) {
        return $failed('AMI bağlantısı kurulamadı' . ($errorMessage !== '' ? ': ' . $errorMessage : ''));
    }
    stream_set_timeout($socket, (int) max(2, ceil($timeout)));
    $readMessage = static function ($stream): ?array {
        $block = '';
        while (!feof($stream)) {
            $line = fgets($stream);
            if ($line === false) {
                break;
            }
            if (rtrim($line, "\r\n") === '') {
                if ($block !== '') {
                    break;
                }
                continue;
            }
            $block .= $line;
        }
        return $block === '' ? null : ami_parse_message($block);
    };
    try {
        fgets($socket);
        fwrite($socket, "Action: Login\r\nUsername: " . ami_clean_value(AMI_USER)
            . "\r\nSecret: " . ami_clean_value(AMI_SECRET) . "\r\nEvents: off\r\n\r\n");
        $login = $readMessage($socket);
        if (strtolower((string) ($login['response'] ?? '')) !== 'success') {
            return $failed('AMI kimlik doğrulaması başarısız');
        }
        $results = [];
        foreach (array_values($actions) as $index => $fields) {
            $actionId = 'astera-d-' . $index . '-' . bin2hex(random_bytes(4));
            fwrite($socket, ami_encode_action((array) $fields, $actionId));
            $result = ['response' => null, 'events' => [], 'error' => ''];
            while (true) {
                $message = $readMessage($socket);
                if ($message === null) {
                    $result['error'] = 'AMI yanıtı alınamadı';
                    break;
                }
                if ((string) ($message['actionid'] ?? '') !== $actionId) {
                    continue;
                }
                if (ami_collect_message($result, $message)) {
                    break;
                }
            }
            $results[] = $result;
        }
        return $results;
    } finally {
        @fwrite($socket, "Action: Logoff\r\n\r\n");
        fclose($socket);
    }
}
