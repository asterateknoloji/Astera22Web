<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/click_to_call.php';

header('Cache-Control: no-store, private');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

function webphone_rate_file(string $ip): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'astera-webphone-' . hash('sha256', $ip) . '.json';
}

function webphone_rate_state(string $ip, bool $failed = false, bool $reset = false): array
{
    $file = webphone_rate_file($ip);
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

function webphone_redirect_after_login(string $dial = ''): never
{
    $path = 'webphone.php';
    if ($dial !== '') {
        $path .= '?dial=' . rawurlencode($dial);
    }
    redirect($path);
}

$error = '';
$success = '';
$passwordModalOpen = false;
$loginPrefillExt = '';
$clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$pendingDial = click_to_call_sanitize_dial((string) ($_GET['dial'] ?? $_POST['dial'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['logout'])) {
    if (!csrf_ok()) {
        $error = 'Oturum doğrulaması başarısız.';
    } else {
        unset($_SESSION['webphone_extension_id']);
        redirect('webphone.php');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $rate = webphone_rate_state($clientIp);
    if ((int) ($rate['locked_until'] ?? 0) > time()) {
        $error = 'Çok fazla hatalı deneme yapıldı. 10 dakika sonra tekrar deneyin.';
    } elseif (!csrf_ok()) {
        $error = 'Oturum doğrulaması başarısız.';
    } else {
        $extension = preg_replace('/\D/', '', (string) ($_POST['extension'] ?? '')) ?? '';
        $pin = trim((string) ($_POST['pin'] ?? ''));
        $match = click_to_call_find_login($extension, $pin, true);
        if ($match) {
            session_regenerate_id(true);
            $_SESSION['webphone_extension_id'] = (string) ($match['id'] ?? '');
            webphone_rate_state($clientIp, false, true);
            webphone_redirect_after_login(click_to_call_sanitize_dial((string) ($_GET['dial'] ?? $_POST['dial'] ?? '')));
        }
        usleep(400000);
        webphone_rate_state($clientIp, true);
        $error = 'Dahili numarası veya PIN hatalı.';
        if ($extension !== '') {
            $loginPrefillExt = $extension;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $ext = preg_replace('/\D/', '', click_to_call_query_param(['ext', 'extension', 'dahili'])) ?? '';
    $pin = click_to_call_query_param(['pin', 'vm_pin']);
    $requestedPhoneMode = click_to_call_sanitize_mode(
        click_to_call_query_param(['mode', 'phone_mode', 'cihaz'])
    );
    if ($ext !== '' && $pin !== '' && $pendingDial !== '') {
        $urlTriggerMatch = click_to_call_find_login($ext, $pin);
        if (
            $urlTriggerMatch
            && !click_to_call_extension_uses_webphone_ui($urlTriggerMatch, $requestedPhoneMode)
        ) {
            click_to_call_redirect_from_webphone();
        }
    }
    if ($ext !== '' && $pin !== '') {
        $currentWebphoneId = (string) ($_SESSION['webphone_extension_id'] ?? '');
        $urlLoginSatisfied = false;
        if ($currentWebphoneId !== '') {
            $currentRow = find_by('extensions', 'id', $currentWebphoneId);
            $currentPin = trim((string) ($currentRow['vm_pin'] ?? ''));
            if (
                $currentRow
                && !empty($currentRow['webrtc'])
                && (string) ($currentRow['exten'] ?? '') === $ext
                && $currentPin !== ''
                && hash_equals($currentPin, $pin)
            ) {
                $urlLoginSatisfied = true;
            }
        }
        if (!$urlLoginSatisfied) {
            $rate = webphone_rate_state($clientIp);
            if ((int) ($rate['locked_until'] ?? 0) > time()) {
                $error = 'Çok fazla hatalı deneme yapıldı. 10 dakika sonra tekrar deneyin.';
                $loginPrefillExt = $ext;
                if ($currentWebphoneId !== '') {
                    $currentRow = find_by('extensions', 'id', $currentWebphoneId);
                    if (!$currentRow || (string) ($currentRow['exten'] ?? '') !== $ext) {
                        unset($_SESSION['webphone_extension_id']);
                    }
                }
            } else {
                $match = click_to_call_find_login($ext, $pin, true);
                if ($match) {
                    $matchedId = (string) ($match['id'] ?? '');
                    if ($matchedId !== $currentWebphoneId) {
                        session_regenerate_id(true);
                        $_SESSION['webphone_extension_id'] = $matchedId;
                    }
                    webphone_rate_state($clientIp, false, true);
                    webphone_redirect_after_login($pendingDial);
                }
                if ($currentWebphoneId !== '') {
                    $currentRow = find_by('extensions', 'id', $currentWebphoneId);
                    if (!$currentRow || (string) ($currentRow['exten'] ?? '') !== $ext) {
                        unset($_SESSION['webphone_extension_id']);
                    }
                }
                usleep(400000);
                webphone_rate_state($clientIp, true);
                $error = 'Dahili numarası veya PIN hatalı.';
                $loginPrefillExt = $ext;
            }
        }
    } elseif ($ext !== '') {
        $loginPrefillExt = $ext;
    }
}

$webphoneExtension = null;
$webphoneId = (string) ($_SESSION['webphone_extension_id'] ?? '');
if ($webphoneId !== '') {
    $candidate = find_by('extensions', 'id', $webphoneId);
    if ($candidate && !empty($candidate['webrtc'])) {
        $webphoneExtension = $candidate;
    } else {
        unset($_SESSION['webphone_extension_id']);
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password']) && $webphoneExtension) {
    $passwordModalOpen = true;
    $currentPassword = trim((string) ($_POST['current_password'] ?? ''));
    $newPassword = trim((string) ($_POST['new_password'] ?? ''));
    $newPasswordConfirm = trim((string) ($_POST['new_password_confirm'] ?? ''));
    $storedPassword = (string) ($webphoneExtension['vm_pin'] ?? '');

    if (!csrf_ok()) {
        $error = 'Oturum doğrulaması başarısız.';
    } elseif ($storedPassword === '' || !hash_equals($storedPassword, $currentPassword)) {
        $error = 'Mevcut şifre hatalı.';
    } elseif (!preg_match('/^\d{4,12}$/', $newPassword)) {
        $error = 'Yeni şifre 4-12 rakamdan oluşmalıdır.';
    } elseif (!hash_equals($newPassword, $newPasswordConfirm)) {
        $error = 'Yeni şifre tekrarı eşleşmiyor.';
    } elseif (hash_equals($storedPassword, $newPassword)) {
        $error = 'Yeni şifre mevcut şifreden farklı olmalıdır.';
    } else {
        try {
            $extensionId = (string) ($webphoneExtension['id'] ?? '');
            $dept = (string) ($webphoneExtension['dept'] ?? '');
            $exten = (string) ($webphoneExtension['exten'] ?? '');
            pbx_extension_vm_pin_update(
                $extensionId,
                $dept,
                $newPassword,
                'WebPhone ' . $exten
            );
            store_mark_pending($dept, 'webphone_pin');
            $webphoneExtension['vm_pin'] = $newPassword;
            $success = 'WebPhone şifreniz güncellendi.';
            $passwordModalOpen = false;
        } catch (Throwable $exception) {
            $error = 'Şifre güncellenemedi: ' . $exception->getMessage();
        }
    }
}
if ($webphoneExtension) {
    try {
        crm_local_caller_names((string) ($webphoneExtension['dept'] ?? ''));
    } catch (Throwable) {
        // CRM geçici olarak erişilemezse WebPhone çalışmaya devam etsin.
    }
}
$webphoneUrlTrigger = null;
if ($webphoneExtension) {
    $webphoneDept = (string) ($webphoneExtension['dept'] ?? '');
    if ($webphoneDept !== '') {
        $webphoneUrlTrigger = browser_url_trigger_payload(
            find_by('url_triggers', 'dept', $webphoneDept) ?: null,
            $webphoneExtension,
            $webphoneDept
        );
    }
}
?>
<!doctype html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ASTERA · WebPhone</title>
    <link rel="stylesheet" href="assets/css/tokens.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/tokens.css') ?>">
    <link rel="stylesheet" href="assets/css/app.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body class="login-body webphone-body">
<?php if (!$webphoneExtension): ?>
    <main class="login-card">
        <div class="brand-mark">A</div>
        <h1>WEBPHONE</h1>
        <p class="muted">Dahili numaranız ve PIN’iniz ile giriş yapın.</p>
        <?php if ($error !== ''): ?>
            <div class="alert bad"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <?php if ($pendingDial !== ''): ?>
                <input type="hidden" name="dial" value="<?= e($pendingDial) ?>">
            <?php endif; ?>
            <label>Dahili numarası
                <input name="extension" inputmode="numeric" autocomplete="username"
                       value="<?= e($loginPrefillExt) ?>" required autofocus>
            </label>
            <label>PIN
                <input type="password" name="pin" inputmode="numeric" autocomplete="current-password" required>
            </label>
            <button class="btn primary" type="submit" name="login" value="1">WebPhone’a gir</button>
        </form>
        <p class="tiny muted">Yalnız WebRTC erişimi açık aboneler giriş yapabilir.</p>
        <p class="tiny"><a href="login.php">Yönetim paneline dön</a></p>
    </main>
<?php else: ?>
    <main class="webphone-shell">
        <header class="webphone-head">
            <div>
                <strong>ASTERA WebPhone</strong>
                <span><?= e(($webphoneExtension['name'] ?? '') . ' · ' . ($webphoneExtension['exten'] ?? '')) ?></span>
            </div>
            <button class="btn" type="button" id="openWebphonePassword">Şifre değiştir</button>
        </header>
        <?php if ($error !== ''): ?>
            <div class="alert bad"><?= e($error) ?></div>
        <?php elseif ($success !== ''): ?>
            <div class="alert good"><?= e($success) ?></div>
        <?php endif; ?>
        <?php
        $webphoneMode = true;
        include __DIR__ . '/pages/webrtc.php';
        ?>
    </main>
    <div class="modal" id="webphonePasswordModal" <?= $passwordModalOpen ? '' : 'hidden' ?>>
        <article class="modal-card" style="width:min(440px,100%)">
            <h3>WebPhone şifresini değiştir</h3>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <label>Mevcut şifre
                    <input type="password" name="current_password" inputmode="numeric"
                           autocomplete="current-password" required autofocus>
                </label>
                <label>Yeni şifre
                    <input type="password" name="new_password" inputmode="numeric"
                           pattern="[0-9]{4,12}" minlength="4" maxlength="12"
                           autocomplete="new-password" required>
                </label>
                <label>Yeni şifre tekrar
                    <input type="password" name="new_password_confirm" inputmode="numeric"
                           pattern="[0-9]{4,12}" minlength="4" maxlength="12"
                           autocomplete="new-password" required>
                </label>
                <p class="tiny muted">Şifre 4-12 rakamdan oluşmalıdır.</p>
                <div class="modal-actions">
                    <button class="btn" type="button" id="closeWebphonePassword">Vazgeç</button>
                    <button class="btn primary" type="submit" name="change_password" value="1">Şifreyi güncelle</button>
                </div>
            </form>
        </article>
    </div>
    <div id="toast" class="toast" hidden></div>
    <script>
    window.name = 'astera-webphone';
    window.ASTERA = Object.assign(window.ASTERA || {}, {
        csrf: <?= json_encode(csrf_token()) ?>,
        dept: <?= json_encode((string) ($webphoneExtension['dept'] ?? '')) ?>,
        pbxHost: <?= json_encode(PBX_HOST) ?>,
        ws: <?= json_encode(pbx_ws_url()) ?>,
        wss: <?= json_encode(pbx_wss_url()) ?>,
        webphoneAutoConnect: true,
        webphoneStatusUrl: 'webphone_status.php',
        webphoneCustomerUrl: 'webphone_customer.php',
        privacy: <?= json_encode(extension_identity_privacy($webphoneExtension), JSON_UNESCAPED_UNICODE) ?>,
        urlTrigger: <?= json_encode($webphoneUrlTrigger, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
        webphonePendingDial: <?= json_encode($pendingDial) ?>
    });
    window.Astera = {
        _t: null,
        toast(message, bad = false) {
            const element = document.getElementById('toast');
            element.hidden = false;
            element.classList.toggle('bad', bad);
            element.textContent = message;
            clearTimeout(this._t);
            this._t = setTimeout(() => { element.hidden = true; }, 4200);
        }
    };
    (() => {
        const modal = document.getElementById('webphonePasswordModal');
        document.getElementById('openWebphonePassword')?.addEventListener('click', () => {
            modal.hidden = false;
            modal.querySelector('input[name="current_password"]')?.focus();
        });
        document.getElementById('closeWebphonePassword')?.addEventListener('click', () => {
            modal.hidden = true;
        });
        modal?.addEventListener('click', (event) => {
            if (event.target === modal) modal.hidden = true;
        });
    })();
    </script>
<?php endif; ?>
</body>
</html>
