<?php
declare(strict_types=1);

function panel_user_page_groups(): array
{
    return [
        'general' => ['label' => 'Genel', 'pages' => [
            'dashboard' => 'Özet',
            'crm' => 'Fihrist Kayıtları',
        ]],
        'subscribers' => ['label' => 'Aboneler', 'pages' => [
            'extensions' => 'Dahili',
            'webrtc' => 'WebPhone',
            'bulk' => 'Toplu ekle',
            'features' => 'Özellik kodları',
            'provisioning' => 'Telefon Autoprovision',
        ]],
        'applications' => ['label' => 'Uygulamalar', 'pages' => [
            'queues' => 'Kuyruklar',
            'ringgroups' => 'Ring grup',
            'ivr' => 'IVR',
            'visual_ivr' => 'Visual IVR Tasarımcısı',
            'time' => 'Zaman koşulu',
            'announcements' => 'Duyurular',
            'conferences' => 'Konferans',
            'parking' => 'Park',
            'flow' => 'Gündüz / gece',
            'disa' => 'DISA',
            'paging' => 'Anons',
            'speed' => 'Hızlı arama',
            'custom' => 'Özel hedef',
            'urltriggers' => 'CRM / URL Tetikleme',
        ]],
        'lines' => ['label' => 'Hatlar', 'pages' => [
            'trunks' => 'Dış hat',
            'pri' => 'PRI / DAHDI',
            'outbound' => 'Giden hat',
            'inbound' => 'Gelen hat',
            'blacklist' => 'Kara liste',
        ]],
        'reports' => ['label' => 'Raporlar', 'pages' => [
            'cdr' => 'Çağrı Listesi',
            'reports' => 'Trunk Raporu',
            'queue_missed_calls' => 'Kuyruk Kaçan Çağrılar',
            'queue_log' => 'Kuyruk Olayları',
            'report_schedules' => 'Rapor E-posta Görevleri',
            'recordings' => 'Ses kayıtları',
        ]],
        'media' => ['label' => 'Medya', 'pages' => [
            'sounds' => 'Sistem sesleri',
        ]],
    ];
}

function panel_user_page_definitions(): array
{
    $definitions = [];
    foreach (panel_user_page_groups() as $group) {
        $definitions += (array) ($group['pages'] ?? []);
    }
    return $definitions;
}

function panel_user_role_pages(string $role): array
{
    if ($role === 'report_user') {
        return ['dashboard', 'cdr', 'reports', 'queue_missed_calls', 'queue_log'];
    }
    if ($role === 'limited_admin') {
        return array_keys(panel_user_page_definitions());
    }
    return [];
}

function panel_user_pdo(): ?PDO
{
    return pbx_relational_pdo();
}

function panel_user_schema_available(): bool
{
    $pdo = panel_user_pdo();
    if (!$pdo) {
        return false;
    }
    try {
        return (bool) $pdo->query("SELECT to_regclass('public.panel_users') IS NOT NULL")->fetchColumn();
    } catch (Throwable) {
        return false;
    }
}

function panel_user_find_by_username(string $username): ?array
{
    $pdo = panel_user_pdo();
    if (!$pdo || !panel_user_schema_available()) {
        return null;
    }
    $statement = $pdo->prepare(
        'SELECT user_id,dept_id,username,password_hash,role_code,active,can_listen_recordings,extension_scope '
        . 'FROM panel_users WHERE lower(username)=lower(:username) LIMIT 1'
    );
    $statement->execute(['username' => trim($username)]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

function panel_user_find(int $userId): ?array
{
    $pdo = panel_user_pdo();
    if (!$pdo || $userId <= 0 || !panel_user_schema_available()) {
        return null;
    }
    $statement = $pdo->prepare(
        'SELECT user_id,dept_id,username,password_hash,role_code,active,can_listen_recordings,extension_scope '
        . 'FROM panel_users WHERE user_id=:user_id LIMIT 1'
    );
    $statement->execute(['user_id' => $userId]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

function panel_user_permissions(int $userId): array
{
    $pdo = panel_user_pdo();
    if (!$pdo || $userId <= 0) {
        return [];
    }
    $statement = $pdo->prepare(
        'SELECT page_code FROM panel_user_page_permissions WHERE user_id=:user_id ORDER BY page_code'
    );
    $statement->execute(['user_id' => $userId]);
    return array_values(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)));
}

function panel_user_extension_ids(int $userId): array
{
    $pdo = panel_user_pdo();
    if (!$pdo || $userId <= 0) {
        return [];
    }
    $statement = $pdo->prepare(
        'SELECT extension_id FROM panel_user_extension_permissions '
        . 'WHERE user_id=:user_id ORDER BY extension_id'
    );
    $statement->execute(['user_id' => $userId]);
    return array_values(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)));
}

function panel_users_for_department(string $deptId): array
{
    $pdo = panel_user_pdo();
    if (!$pdo || !panel_user_schema_available()) {
        return [];
    }
    $statement = $pdo->prepare(
        'SELECT user_id,dept_id,username,role_code,active,can_listen_recordings,extension_scope,created_at,updated_at '
        . 'FROM panel_users WHERE dept_id=:dept_id ORDER BY lower(username),user_id'
    );
    $statement->execute(['dept_id' => $deptId]);
    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        $row['pages'] = panel_user_permissions((int) $row['user_id']);
        $row['extension_ids'] = panel_user_extension_ids((int) $row['user_id']);
    }
    unset($row);
    return $rows;
}

function panel_user_count(?string $deptId = null): int
{
    $pdo = panel_user_pdo();
    if (!$pdo || !panel_user_schema_available()) {
        return 0;
    }
    if ($deptId === null) {
        return (int) $pdo->query('SELECT count(*) FROM panel_users')->fetchColumn();
    }
    $statement = $pdo->prepare('SELECT count(*) FROM panel_users WHERE dept_id=:dept_id');
    $statement->execute(['dept_id' => $deptId]);
    return (int) $statement->fetchColumn();
}

function panel_user_can_page(string $page): bool
{
    if (empty($_SESSION['panel_user_id'])) {
        return true;
    }
    if ($page === 'visual_ivr_designer') {
        $page = 'visual_ivr';
    }
    return in_array($page, (array) ($_SESSION['panel_user_pages'] ?? []), true);
}

function panel_user_can_listen_recordings(): bool
{
    return empty($_SESSION['panel_user_id']) || !empty($_SESSION['panel_can_listen_recordings']);
}

function panel_user_allowed_extension_ids(): ?array
{
    if (empty($_SESSION['panel_user_id'])
        || (string) ($_SESSION['panel_extension_scope'] ?? 'all') === 'all') {
        return null;
    }
    return array_values(array_map('strval', (array) ($_SESSION['panel_extension_ids'] ?? [])));
}

function panel_user_allowed_extension_numbers(): ?array
{
    $ids = panel_user_allowed_extension_ids();
    if ($ids === null) {
        return null;
    }
    $allowed = array_flip($ids);
    $numbers = [];
    foreach (store_read('extensions') as $extension) {
        if (isset($allowed[(string) ($extension['id'] ?? '')])) {
            $numbers[] = (string) ($extension['exten'] ?? '');
        }
    }
    return array_values(array_unique(array_filter($numbers, static fn(string $number): bool => $number !== '')));
}

function panel_user_can_view_extension(string $extension): bool
{
    $numbers = panel_user_allowed_extension_numbers();
    return $numbers === null || in_array($extension, $numbers, true);
}

function panel_user_action_page(string $action): ?string
{
    $prefixes = [
        'visual_ivr_' => 'visual_ivr',
        'crm_' => 'crm',
        'feature_' => 'features',
        'extension_' => 'extensions',
        'provision_' => 'provisioning',
        'pri_' => 'pri',
        'trunk_' => 'trunks',
        'outbound_' => 'outbound',
        'inbound_' => 'inbound',
        'queue_' => 'queues',
        'ringgroup_' => 'ringgroups',
        'ivr_' => 'ivr',
        'time_' => 'time',
        'announcement_' => 'announcements',
        'conference_' => 'conferences',
        'blacklist_' => 'blacklist',
        'parking_' => 'parking',
        'flow_' => 'flow',
        'disa_' => 'disa',
        'paging_' => 'paging',
        'speed_' => 'speed',
        'custom_' => 'custom',
        'url_trigger_' => 'urltriggers',
        'sound_' => 'sounds',
        'report_schedule_' => 'report_schedules',
    ];
    foreach ($prefixes as $prefix => $page) {
        if (str_starts_with($action, $prefix)) {
            return $page;
        }
    }
    return match ($action) {
        'status' => 'dashboard',
        'recordings' => 'recordings',
        'bulk_extensions' => 'bulk',
        'apply', 'reload' => 'extensions',
        default => null,
    };
}

function panel_user_can_action(string $action): bool
{
    if (empty($_SESSION['panel_user_id'])) {
        return true;
    }
    $page = panel_user_action_page($action);
    return $page !== null && panel_user_can_page($page);
}
