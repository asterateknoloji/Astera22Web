<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/click_to_call.php';

header('Cache-Control: no-store, private');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    click_to_call_respond(['ok' => false, 'error' => 'GET gerekli'], 405);
}

$params = click_to_call_request_params();
$clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$format = $params['format'];

if ($params['ext'] === '' || $params['pin'] === '' || $params['dial'] === '') {
    click_to_call_respond([
        'ok' => false,
        'error' => 'ext, pin ve dial zorunludur',
        'format' => $format,
        'example' => 'click_to_call.php?ext=1001&pin=1234&dial=905551112233',
    ], 422);
}

$rate = click_to_call_rate_state($clientIp);
if ((int) ($rate['locked_until'] ?? 0) > time()) {
    click_to_call_respond([
        'ok' => false,
        'error' => 'Çok fazla hatalı deneme. 10 dakika sonra tekrar deneyin.',
        'format' => $format,
    ], 429);
}

$extensionRow = click_to_call_find_login($params['ext'], $params['pin']);
if (!$extensionRow) {
    usleep(400000);
    click_to_call_rate_state($clientIp, true);
    click_to_call_respond([
        'ok' => false,
        'error' => 'Dahili veya PIN hatalı',
        'format' => $format,
    ], 401);
}

click_to_call_rate_state($clientIp, false, true);

$mode = click_to_call_resolve_mode($extensionRow, $params['mode']);
$dial = $params['dial'];

try {
    if ($mode === 'webrtc') {
        if (empty($extensionRow['webrtc'])) {
            throw new RuntimeException('Bu dahili için WebRTC kapalı');
        }
        click_to_call_start_webphone_session($extensionRow, $dial);
    }

    click_to_call_originate($extensionRow, $dial);
    click_to_call_respond([
        'ok' => true,
        'mode' => $mode,
        'extension' => (string) ($extensionRow['exten'] ?? ''),
        'dial' => $dial,
        'message' => sprintf(
            '%s aranıyor → %s. Önce dahiliniz çalacak, cevaplayınca hedef numara aranır.',
            (string) ($extensionRow['exten'] ?? ''),
            $dial
        ),
        'format' => $format,
    ]);
} catch (Throwable $error) {
    click_to_call_respond([
        'ok' => false,
        'mode' => $mode,
        'error' => $error->getMessage(),
        'format' => $format,
    ], 422);
}