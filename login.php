<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (!empty($_SESSION['user'])) {
    redirect('index.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = trim((string) ($_POST['user'] ?? ''));
    $pass = (string) ($_POST['pass'] ?? '');
    if ($user === WEB_USER && $pass === WEB_PASS) {
        session_regenerate_id(true);
        $_SESSION['user'] = $user;
        unset(
            $_SESSION['panel_user_id'],
            $_SESSION['panel_user_role'],
            $_SESSION['panel_user_pages'],
            $_SESSION['panel_can_listen_recordings'],
            $_SESSION['panel_extension_scope'],
            $_SESSION['panel_extension_ids']
        );
        unset($_SESSION['user_dept']);
        $_SESSION['dept'] = '*';
        redirect('index.php');
    }
    $panelUser = panel_user_find_by_username($user);
    if ($panelUser && !empty($panelUser['active'])
        && password_verify($pass, (string) $panelUser['password_hash'])
    ) {
        session_regenerate_id(true);
        $_SESSION['user'] = (string) $panelUser['username'];
        $_SESSION['panel_user_id'] = (int) $panelUser['user_id'];
        $_SESSION['panel_user_role'] = (string) $panelUser['role_code'];
        $_SESSION['panel_user_pages'] = panel_user_permissions((int) $panelUser['user_id']);
        $_SESSION['panel_can_listen_recordings'] = !empty($panelUser['can_listen_recordings']);
        $_SESSION['panel_extension_scope'] = (string) ($panelUser['extension_scope'] ?? 'all');
        $_SESSION['panel_extension_ids'] = panel_user_extension_ids((int) $panelUser['user_id']);
        $_SESSION['user_dept'] = (string) $panelUser['dept_id'];
        $_SESSION['dept'] = (string) $panelUser['dept_id'];
        redirect('index.php');
    }
    foreach (departments() as $dept) {
        $pu = trim((string) ($dept['panel_user'] ?? ''));
        $pp = (string) ($dept['panel_pass'] ?? '');
        if ($pu !== '' && $pp !== '' && $pu === $user && $pp === $pass) {
            session_regenerate_id(true);
            $_SESSION['user'] = $user;
            unset(
                $_SESSION['panel_user_id'],
                $_SESSION['panel_user_role'],
                $_SESSION['panel_user_pages'],
                $_SESSION['panel_can_listen_recordings'],
                $_SESSION['panel_extension_scope'],
                $_SESSION['panel_extension_ids']
            );
            $_SESSION['user_dept'] = $dept['id'];
            $_SESSION['dept'] = $dept['id'];
            redirect('index.php');
        }
    }
    $error = 'Kullanıcı adı veya parola hatalı.';
}
?>
<!doctype html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ASTERA · Giriş</title>
    <link rel="stylesheet" href="assets/css/tokens.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/tokens.css') ?>">
    <link rel="stylesheet" href="assets/css/app.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/app.css') ?>">
    <link rel="stylesheet" href="assets/css/design-system.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/design-system.css') ?>">
</head>
<body class="login-body">
    <main class="login-card">
        <div class="brand-mark">A</div>
        <h1>ASTERA</h1>
        <p class="muted">MultiTenant</p>
        <?php if ($error): ?>
            <div class="alert bad"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" autocomplete="off">
            <label>Kullanıcı
                <input name="user" autocomplete="username" required autofocus>
            </label>
            <label>Parola
                <input type="password" name="pass" required>
            </label>
            <button class="btn primary" type="submit">Giriş yap</button>
        </form>
        <p class="tiny"><a href="webphone.php">WebPhone girişi</a></p>
        <p class="tiny muted">Santral <?= e(PBX_HOST) ?> · Astera 22.11.0</p>
    </main>
</body>
</html>
