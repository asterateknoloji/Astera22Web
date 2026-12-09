<?php
if (!is_super()) {
    http_response_code(403);
    exit('Yetkisiz');
}

$deptId = ast_sanitize_id((string) ($_GET['dept'] ?? $_POST['dept_id'] ?? ''));
$department = $deptId !== '' ? dept_by_id($deptId) : null;
if (!$department) {
    http_response_code(404);
    exit('Firma bulunamadı');
}
if (!panel_user_schema_available()) {
    echo '<p class="alert bad">Panel kullanıcı tabloları kurulmamış. 071_panel_users migration uygulanmalıdır.</p>';
    return;
}

$pdo = panel_user_pdo();
$message = '';
$error = '';
$pageGroups = panel_user_page_groups();
$pageDefinitions = panel_user_page_definitions();
$departmentExtensions = array_values(array_filter(
    store_read('extensions'),
    static fn(array $extension): bool => (string) ($extension['dept'] ?? '') === $deptId
));
$departmentExtensionIds = array_fill_keys(array_map(
    static fn(array $extension): string => (string) ($extension['id'] ?? ''),
    $departmentExtensions
), true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $error = 'Oturum doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
    } else {
        $operation = (string) ($_POST['user_operation'] ?? 'save');
        try {
            if ($operation === 'delete') {
                $userId = max(0, (int) ($_POST['user_id'] ?? 0));
                $statement = $pdo->prepare('DELETE FROM panel_users WHERE user_id=:user_id AND dept_id=:dept_id');
                $statement->execute(['user_id' => $userId, 'dept_id' => $deptId]);
                $message = $statement->rowCount() > 0 ? 'Kullanıcı silindi.' : 'Kullanıcı bulunamadı.';
            } else {
                $userId = max(0, (int) ($_POST['user_id'] ?? 0));
                $username = trim((string) ($_POST['username'] ?? ''));
                $password = (string) ($_POST['password'] ?? '');
                $role = (string) ($_POST['role_code'] ?? 'custom');
                if (!in_array($role, ['report_user', 'limited_admin', 'custom'], true)) {
                    $role = 'custom';
                }
                if (!preg_match('/^[A-Za-z0-9_.@-]{3,120}$/D', $username)) {
                    throw new RuntimeException('Kullanıcı adı 3-120 karakter olmalı; harf, rakam, nokta, alt çizgi, @ veya tire kullanılabilir.');
                }
                if ($userId === 0 && strlen($password) < 8) {
                    throw new RuntimeException('Yeni kullanıcı parolası en az 8 karakter olmalıdır.');
                }
                if ($password !== '' && strlen($password) < 8) {
                    throw new RuntimeException('Parola en az 8 karakter olmalıdır.');
                }
                $pages = $_POST['pages'] ?? [];
                $pages = is_array($pages) ? $pages : [$pages];
                $pages = array_values(array_intersect(array_keys($pageDefinitions), array_map('strval', $pages)));
                if (!$pages) {
                    throw new RuntimeException('Kullanıcının görebileceği en az bir menü seçin.');
                }
                $extensionScope = (string) ($_POST['extension_scope'] ?? 'all');
                if (!in_array($extensionScope, ['all', 'selected'], true)) {
                    $extensionScope = 'all';
                }
                $extensionIds = $_POST['extension_ids'] ?? [];
                $extensionIds = is_array($extensionIds) ? $extensionIds : [$extensionIds];
                $extensionIds = array_values(array_filter(
                    array_unique(array_map('strval', $extensionIds)),
                    static fn(string $id): bool => isset($departmentExtensionIds[$id])
                ));
                if ($extensionScope === 'selected' && !$extensionIds) {
                    throw new RuntimeException('Seçili aboneler kapsamı için en az bir abone seçin.');
                }

                if ($userId === 0) {
                    license_assert_scoped_capacity('panel.users', 1, $deptId);
                }
                $pdo->beginTransaction();
                if ($userId > 0) {
                    $params = [
                        'user_id' => $userId,
                        'dept_id' => $deptId,
                        'username' => $username,
                        'role_code' => $role,
                        'active' => !empty($_POST['active']) ? 'true' : 'false',
                        'recordings' => !empty($_POST['can_listen_recordings']) ? 'true' : 'false',
                        'extension_scope' => $extensionScope,
                    ];
                    $passwordSql = '';
                    if ($password !== '') {
                        $passwordSql = ',password_hash=:password_hash';
                        $params['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                    }
                    $statement = $pdo->prepare(
                        'UPDATE panel_users SET username=:username,role_code=:role_code,active=:active,'
                        . 'can_listen_recordings=:recordings,extension_scope=:extension_scope,updated_at=now()'
                        . $passwordSql
                        . ' WHERE user_id=:user_id AND dept_id=:dept_id'
                    );
                    $statement->execute($params);
                    if ($statement->rowCount() === 0) {
                        $check = $pdo->prepare('SELECT 1 FROM panel_users WHERE user_id=:user_id AND dept_id=:dept_id');
                        $check->execute(['user_id' => $userId, 'dept_id' => $deptId]);
                        if (!$check->fetchColumn()) {
                            throw new RuntimeException('Kullanıcı bulunamadı.');
                        }
                    }
                } else {
                    $statement = $pdo->prepare(
                        'INSERT INTO panel_users '
                        . '(dept_id,username,password_hash,role_code,active,can_listen_recordings,extension_scope) '
                        . 'VALUES (:dept_id,:username,:password_hash,:role_code,:active,:recordings,:extension_scope) '
                        . 'RETURNING user_id'
                    );
                    $statement->execute([
                        'dept_id' => $deptId,
                        'username' => $username,
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        'role_code' => $role,
                        'active' => !empty($_POST['active']) ? 'true' : 'false',
                        'recordings' => !empty($_POST['can_listen_recordings']) ? 'true' : 'false',
                        'extension_scope' => $extensionScope,
                    ]);
                    $userId = (int) $statement->fetchColumn();
                }
                $pdo->prepare('DELETE FROM panel_user_page_permissions WHERE user_id=:user_id')
                    ->execute(['user_id' => $userId]);
                $permissionStatement = $pdo->prepare(
                    'INSERT INTO panel_user_page_permissions (user_id,dept_id,page_code) '
                    . 'VALUES (:user_id,:dept_id,:page_code)'
                );
                foreach ($pages as $pageCode) {
                    $permissionStatement->execute([
                        'user_id' => $userId,
                        'dept_id' => $deptId,
                        'page_code' => $pageCode,
                    ]);
                }
                $pdo->prepare('DELETE FROM panel_user_extension_permissions WHERE user_id=:user_id')
                    ->execute(['user_id' => $userId]);
                if ($extensionScope === 'selected') {
                    $extensionStatement = $pdo->prepare(
                        'INSERT INTO panel_user_extension_permissions (user_id,dept_id,extension_id) '
                        . 'VALUES (:user_id,:dept_id,:extension_id)'
                    );
                    foreach ($extensionIds as $extensionId) {
                        $extensionStatement->execute([
                            'user_id' => $userId,
                            'dept_id' => $deptId,
                            'extension_id' => $extensionId,
                        ]);
                    }
                }
                $pdo->commit();
                $message = 'Kullanıcı ve menü yetkileri kaydedildi.';
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = str_contains($exception->getMessage(), 'panel_users_username_uq')
                ? 'Bu kullanıcı adı zaten kayıtlı.'
                : $exception->getMessage();
        }
    }
}

$rows = panel_users_for_department($deptId);
$editId = max(0, (int) ($_GET['edit'] ?? 0));
$editing = null;
foreach ($rows as $row) {
    if ((int) $row['user_id'] === $editId) {
        $editing = $row;
        break;
    }
}
$selectedPages = $editing['pages'] ?? panel_user_role_pages('report_user');
$selectedExtensionIds = (array) ($editing['extension_ids'] ?? []);
$extensionScope = (string) ($editing['extension_scope'] ?? 'all');
$licenseLimit = license_limit('panel.users', null);
$licenseUsage = panel_user_count();
?>
<div class="toolbar">
    <div>
        <a href="index.php?p=departments">← Firmalara dön</a>
        <p class="muted"><strong><?= e((string) ($department['name'] ?? $deptId)) ?></strong> için panel kullanıcıları.</p>
    </div>
    <span class="pill <?= $licenseLimit !== null && $licenseUsage >= $licenseLimit ? 'bad' : 'ok' ?>">
        Kullanıcı lisansı: <?= $licenseUsage ?> / <?= $licenseLimit ?? 'Sınırsız' ?>
    </span>
</div>
<?php if ($message !== ''): ?><p class="alert ok"><?= e($message) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="alert bad"><?= e($error) ?></p><?php endif; ?>

<div class="grid-2">
    <article class="card">
        <h2><?= $editing ? 'Kullanıcıyı düzenle' : 'Yeni kullanıcı' ?></h2>
        <form method="post" class="form-grid" id="panelUserForm">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="dept_id" value="<?= e($deptId) ?>">
            <input type="hidden" name="user_id" value="<?= (int) ($editing['user_id'] ?? 0) ?>">
            <label>Kullanıcı adı
                <input name="username" required minlength="3" maxlength="120"
                    value="<?= e((string) ($editing['username'] ?? '')) ?>">
            </label>
            <label>Parola
                <input name="password" type="password" minlength="8"
                    <?= $editing ? '' : 'required' ?> autocomplete="new-password">
                <?php if ($editing): ?><small>Boş bırakırsanız değişmez.</small><?php endif; ?>
            </label>
            <label>Yetki şablonu
                <select name="role_code" id="panelUserRole">
                    <option value="report_user" <?= ($editing['role_code'] ?? 'report_user') === 'report_user' ? 'selected' : '' ?>>Rapor kullanıcısı</option>
                    <option value="limited_admin" <?= ($editing['role_code'] ?? '') === 'limited_admin' ? 'selected' : '' ?>>Kısıtlı admin</option>
                    <option value="custom" <?= ($editing['role_code'] ?? '') === 'custom' ? 'selected' : '' ?>>Özel</option>
                </select>
            </label>
            <label><input type="checkbox" name="active" value="1" <?= !isset($editing['active']) || !empty($editing['active']) ? 'checked' : '' ?>> Kullanıcı aktif</label>
            <label><input type="checkbox" name="can_listen_recordings" value="1" <?= !empty($editing['can_listen_recordings']) ? 'checked' : '' ?>> Ses kayıtlarını dinleyebilir</label>
            <fieldset class="fieldset span-2">
                <legend>Görebileceği aboneler</legend>
                <div class="checks">
                    <label><input type="radio" name="extension_scope" value="all" <?= $extensionScope === 'all' ? 'checked' : '' ?>> Tüm aboneler</label>
                    <label><input type="radio" name="extension_scope" value="selected" <?= $extensionScope === 'selected' ? 'checked' : '' ?>> Yalnızca seçtiklerim</label>
                </div>
                <div class="checks">
                    <?php foreach ($departmentExtensions as $extension): ?>
                        <?php $extensionId = (string) ($extension['id'] ?? ''); ?>
                        <label><input type="checkbox" name="extension_ids[]" value="<?= e($extensionId) ?>"
                            <?= in_array($extensionId, $selectedExtensionIds, true) ? 'checked' : '' ?>>
                            <?= e((string) ($extension['exten'] ?? '')) ?> · <?= e((string) ($extension['name'] ?? 'Adsız')) ?></label>
                    <?php endforeach; ?>
                    <?php if (!$departmentExtensions): ?><span class="muted">Bu firmada abone yok.</span><?php endif; ?>
                </div>
            </fieldset>
            <fieldset class="fieldset span-2">
                <legend>Görebileceği menüler</legend>
                <p class="muted tiny">Başlığı seçerseniz o bölümün tamamı açılır. Alt menüleri daha sonra tek tek çıkarabilir veya ekleyebilirsiniz.</p>
                <div class="permission-tree">
                    <?php foreach ($pageGroups as $groupCode => $group): ?>
                        <?php $groupPages = array_keys((array) $group['pages']); ?>
                        <section class="permission-branch" data-permission-branch>
                            <label class="permission-branch-title">
                                <input type="checkbox" data-permission-group="<?= e($groupCode) ?>">
                                <strong><?= e((string) $group['label']) ?></strong>
                                <small><?= count($groupPages) ?> alt menü</small>
                            </label>
                            <div class="checks permission-branch-children">
                                <?php foreach ($group['pages'] as $pageCode => $label): ?>
                                    <label><input type="checkbox" name="pages[]" value="<?= e($pageCode) ?>"
                                        data-permission-child="<?= e($groupCode) ?>"
                                        <?= in_array($pageCode, $selectedPages, true) ? 'checked' : '' ?>>
                                        <?= e($label) ?></label>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <div class="modal-actions span-2">
                <?php if ($editing): ?><a class="btn" href="index.php?p=users&amp;dept=<?= e($deptId) ?>">Vazgeç</a><?php endif; ?>
                <button class="btn primary" type="submit">Kaydet</button>
            </div>
        </form>
    </article>

    <article class="card flush">
        <table>
            <thead><tr><th>Kullanıcı</th><th>Rol</th><th>Menü</th><th>Abone</th><th>Kayıt</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><strong><?= e((string) $row['username']) ?></strong><small><?= !empty($row['active']) ? 'Aktif' : 'Pasif' ?></small></td>
                    <td><?= e((string) $row['role_code']) ?></td>
                    <td><?= count((array) $row['pages']) ?></td>
                    <td><?= ($row['extension_scope'] ?? 'all') === 'all' ? 'Tümü' : count((array) $row['extension_ids']) . ' seçili' ?></td>
                    <td><?= !empty($row['can_listen_recordings']) ? 'Dinleyebilir' : 'Kapalı' ?></td>
                    <td class="right">
                        <a class="btn sm" href="index.php?p=users&amp;dept=<?= e($deptId) ?>&amp;edit=<?= (int) $row['user_id'] ?>">Düzenle</a>
                        <form method="post" class="inline" onsubmit="return confirm('Kullanıcı silinsin mi?')">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="dept_id" value="<?= e($deptId) ?>">
                            <input type="hidden" name="user_operation" value="delete">
                            <input type="hidden" name="user_id" value="<?= (int) $row['user_id'] ?>">
                            <button class="btn sm danger" type="submit">Sil</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="6" class="muted">Henüz kullanıcı yok.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </article>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const role = document.getElementById('panelUserRole');
    const form = document.getElementById('panelUserForm');
    const presets = {
        report_user: <?= json_encode(panel_user_role_pages('report_user')) ?>,
        limited_admin: <?= json_encode(panel_user_role_pages('limited_admin')) ?>,
    };
    const syncPermissionGroups = () => {
        form.querySelectorAll('[data-permission-group]').forEach((parent) => {
            const children = [...form.querySelectorAll(`[data-permission-child="${parent.dataset.permissionGroup}"]`)];
            const selected = children.filter((child) => child.checked).length;
            parent.checked = children.length > 0 && selected === children.length;
            parent.indeterminate = selected > 0 && selected < children.length;
        });
    };
    form.querySelectorAll('[data-permission-group]').forEach((parent) => {
        parent.addEventListener('change', () => {
            form.querySelectorAll(`[data-permission-child="${parent.dataset.permissionGroup}"]`)
                .forEach((child) => { child.checked = parent.checked; });
            parent.indeterminate = false;
        });
    });
    form.querySelectorAll('[data-permission-child]').forEach((child) => {
        child.addEventListener('change', syncPermissionGroups);
    });
    role?.addEventListener('change', () => {
        if (!presets[role.value]) return;
        form.querySelectorAll('input[name="pages[]"]').forEach((box) => {
            box.checked = presets[role.value].includes(box.value);
        });
        syncPermissionGroups();
    });
    syncPermissionGroups();
});
</script>
