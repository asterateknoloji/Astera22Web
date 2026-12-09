<?php
declare(strict_types=1);

function ntp_default_servers(): array
{
    return ['tr.pool.ntp.org', 'pool.ntp.org', 'time.cloudflare.com'];
}

/** @return list<string> */
function ntp_list_timezones(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }
    $result = pbx_ssh('timedatectl list-timezones 2>/dev/null || true');
    $lines = [];
    if (!empty($result['ok'])) {
        foreach (preg_split('/\R/', (string) ($result['output'] ?? '')) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line !== '' && preg_match('/^[A-Za-z0-9_+\/-]+$/', $line) === 1) {
                $lines[] = $line;
            }
        }
    }
    if (!$lines) {
        $lines = [
            'Europe/Istanbul', 'UTC', 'Europe/London', 'Europe/Berlin', 'Europe/Athens',
            'Europe/Moscow', 'Asia/Dubai', 'Asia/Baku', 'Asia/Riyadh',
        ];
    }
    sort($lines, SORT_STRING);
    $cache = $lines;
    return $cache;
}

/** @return array<string, list<string>> */
function ntp_timezone_groups(): array
{
    $groups = [];
    foreach (ntp_list_timezones() as $zone) {
        $parts = explode('/', $zone, 2);
        $region = $parts[0] ?? 'Other';
        $groups[$region][] = $zone;
    }
    ksort($groups, SORT_STRING);
    return $groups;
}

function ntp_timezone_utc_offset(string $zone): string
{
    static $cache = [];
    if (array_key_exists($zone, $cache)) {
        return $cache[$zone];
    }
    try {
        $timezone = new DateTimeZone($zone);
        $offsetSeconds = $timezone->getOffset(new DateTimeImmutable('now', $timezone));
        $sign = $offsetSeconds >= 0 ? '+' : '-';
        $absolute = abs($offsetSeconds);
        $hours = intdiv($absolute, 3600);
        $minutes = intdiv($absolute % 3600, 60);
        $cache[$zone] = $minutes === 0
            ? sprintf('%s%d', $sign, $hours)
            : sprintf('%s%d:%02d', $sign, $hours, $minutes);
        return $cache[$zone];
    } catch (Throwable) {
        $cache[$zone] = '';
        return '';
    }
}

function ntp_timezone_option_label(string $zone): string
{
    $offset = ntp_timezone_utc_offset($zone);
    if ($offset === '') {
        return $zone;
    }
    return $zone . ' (UTC' . $offset . ')';
}

function ntp_normalize_timezone(string $timezone): string
{
    $timezone = trim($timezone);
    if (!in_array($timezone, ntp_list_timezones(), true)) {
        throw new RuntimeException('Geçersiz saat dilimi');
    }
    return $timezone;
}

function ntp_postgres_timezone(): string
{
    try {
        $pdo = callcenter_pdo();
        if ($pdo) {
            $value = $pdo->query('SHOW timezone')->fetchColumn();
            return is_string($value) ? trim($value) : '';
        }
    } catch (Throwable) {
        // SSH yedegi asagida
    }
    $result = pbx_ssh("sudo -u postgres psql -d postgres -Atqc 'SHOW timezone' 2>/dev/null || true");
    if (!empty($result['ok'])) {
        return trim((string) ($result['output'] ?? ''));
    }
    return '';
}

function ntp_postgres_timezone_needs_setup(string $timezone): bool
{
    $timezone = trim($timezone);
    return $timezone === ''
        || in_array($timezone, ['UTC', 'GMT', 'Etc/UTC', 'Etc/GMT'], true);
}

function ntp_apply_postgresql_timezone(string $timezone): void
{
    $timezone = ntp_normalize_timezone($timezone);
    $sql = 'ALTER SYSTEM SET timezone = ' . pbx_sql_literal($timezone) . ';';
    $cmd = 'sudo -u postgres psql -v ON_ERROR_STOP=1 -d postgres -c ' . escapeshellarg($sql)
        . "\n" . 'systemctl restart postgresql';
    $result = pbx_ssh($cmd);
    if (empty($result['ok'])) {
        throw new RuntimeException('PostgreSQL saat dilimi uygulanamadı: '
            . trim((string) ($result['output'] ?? '')));
    }
    $applied = ntp_postgres_timezone();
    if ($applied !== $timezone) {
        throw new RuntimeException('PostgreSQL saat dilimi doğrulanamadı (beklenen: '
            . $timezone . ', okunan: ' . ($applied !== '' ? $applied : '—') . ')');
    }
}

function ntp_restart_asterisk(): void
{
    $result = pbx_ssh('systemctl restart asterisk');
    if (empty($result['ok'])) {
        throw new RuntimeException('Asterisk yeniden başlatılamadı: '
            . trim((string) ($result['output'] ?? '')));
    }
}

/**
 * @return array{
 *   timezone: string,
 *   applied_postgresql: bool,
 *   applied_asterisk: bool,
 *   status: array
 * }
 */
function ntp_set_timezone(string $timezone, bool $applyPostgresql = false, bool $restartAsterisk = false): array
{
    $timezone = ntp_normalize_timezone($timezone);
    $result = pbx_ssh(
        'timedatectl set-timezone ' . escapeshellarg($timezone) . "\n"
        . 'timedatectl show -p Timezone --value'
    );
    if (empty($result['ok'])) {
        throw new RuntimeException('Saat dilimi uygulanamadı: '
            . trim((string) ($result['output'] ?? '')));
    }
    $appliedPostgresql = false;
    $appliedAsterisk = false;
    if ($applyPostgresql) {
        ntp_apply_postgresql_timezone($timezone);
        $appliedPostgresql = true;
    }
    if ($restartAsterisk) {
        ntp_restart_asterisk();
        $appliedAsterisk = true;
    }
    return [
        'timezone' => trim((string) ($result['output'] ?? $timezone)),
        'applied_postgresql' => $appliedPostgresql,
        'applied_asterisk' => $appliedAsterisk,
        'postgres_timezone' => ntp_postgres_timezone(),
        'status' => ntp_live_status(),
    ];
}

function ntp_normalize_servers(string|array $value): array
{
    $parts = is_array($value)
        ? $value
        : preg_split('/[\s,;]+/', trim($value));
    $servers = [];
    foreach ((array) $parts as $part) {
        $server = strtolower(trim((string) $part));
        if ($server === '') {
            continue;
        }
        $validIp = filter_var($server, FILTER_VALIDATE_IP) !== false;
        $validHost = preg_match(
            '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*'
            . '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',
            $server
        ) === 1;
        if (!$validIp && !$validHost) {
            throw new RuntimeException('Geçersiz NTP sunucusu: ' . $server);
        }
        $servers[$server] = $server;
        if (count($servers) > 8) {
            throw new RuntimeException('En fazla 8 NTP sunucusu tanımlanabilir');
        }
    }
    return array_values($servers);
}

function ntp_settings(): array
{
    $rows = pbx_relational_json_rows(
        "SELECT enabled,array_to_string(ntp_servers, ',') AS ntp_servers,"
        . "updated_at,updated_by FROM system_ntp_settings WHERE setting_id=1 LIMIT 1"
    );
    if (!$rows) {
        return [
            'enabled' => true,
            'ntp_servers' => implode(', ', ntp_default_servers()),
            'updated_at' => '',
            'updated_by' => '',
        ];
    }
    return $rows[0];
}

function ntp_live_status(): array
{
    $script = <<<'SH'
set -u
timezone="$(timedatectl show -p Timezone --value 2>/dev/null || true)"
enabled="$(timedatectl show -p NTP --value 2>/dev/null || true)"
synchronized="$(timedatectl show -p NTPSynchronized --value 2>/dev/null || true)"
service="$(systemctl is-active systemd-timesyncd.service 2>/dev/null || true)"
server="$(timedatectl show-timesync -p ServerName --value 2>/dev/null || true)"
address="$(timedatectl show-timesync -p ServerAddress --value 2>/dev/null || true)"
printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
    "$timezone" "$enabled" "$synchronized" "$service" "$server" "$address" \
    "$(date --iso-8601=seconds)"
SH;
    $result = pbx_ssh($script);
    if (empty($result['ok'])) {
        return [
            'ok' => false,
            'error' => trim((string) ($result['output'] ?? 'NTP durumu okunamadı')),
        ];
    }
    $parts = array_pad(explode("\t", trim((string) ($result['output'] ?? ''))), 7, '');
    return [
        'ok' => true,
        'timezone' => $parts[0],
        'enabled' => strtolower($parts[1]) === 'yes',
        'synchronized' => strtolower($parts[2]) === 'yes',
        'service' => $parts[3],
        'server' => $parts[4],
        'address' => $parts[5],
        'system_time' => $parts[6],
    ];
}

function ntp_save_settings(bool $enabled, array $servers): void
{
    $serverSql = $servers
        ? 'ARRAY[' . implode(',', array_map('pbx_sql_literal', $servers)) . ']::text[]'
        : 'ARRAY[]::text[]';
    $sql = "INSERT INTO system_ntp_settings "
        . "(setting_id,enabled,ntp_servers,updated_at,updated_by) VALUES "
        . "(1," . ($enabled ? 'TRUE' : 'FALSE') . ',' . $serverSql . ',now(),'
        . pbx_sql_literal(store_actor()) . ') '
        . "ON CONFLICT (setting_id) DO UPDATE SET enabled=EXCLUDED.enabled,"
        . "ntp_servers=EXCLUDED.ntp_servers,updated_at=now(),updated_by=EXCLUDED.updated_by";
    $result = pbx_odbc_sql($sql);
    if (empty($result['ok']) || str_contains((string) ($result['output'] ?? ''), '[ISQL]ERROR')) {
        throw new RuntimeException('NTP ayarı veritabanına kaydedilemedi: '
            . trim((string) ($result['output'] ?? '')));
    }
}

function ntp_apply_settings(bool $enabled, string|array $serverInput): array
{
    $servers = ntp_normalize_servers($serverInput);
    if ($enabled && !$servers) {
        $servers = ntp_default_servers();
    }
    $config = "[Time]\nNTP=" . implode(' ', $servers) . "\n"
        . "FallbackNTP=ntp.ubuntu.com time.cloudflare.com\n";
    $encoded = base64_encode($config);
    $commands = [
        'install -d -m 0755 -o root -g root /etc/systemd/timesyncd.conf.d',
        'printf %s ' . escapeshellarg($encoded)
            . ' | base64 -d > /etc/systemd/timesyncd.conf.d/astera.conf',
        'chmod 0644 /etc/systemd/timesyncd.conf.d/astera.conf',
        'timedatectl set-ntp ' . ($enabled ? 'true' : 'false'),
    ];
    if ($enabled) {
        $commands[] = 'systemctl enable --now systemd-timesyncd.service';
        $commands[] = 'systemctl restart systemd-timesyncd.service';
    } else {
        $commands[] = 'systemctl disable --now systemd-timesyncd.service';
    }
    $commands[] = 'timedatectl show -p Timezone -p NTP -p NTPSynchronized';
    $result = pbx_ssh(implode("\n", $commands));
    if (empty($result['ok'])) {
        throw new RuntimeException('NTP ayarı uygulanamadı: '
            . trim((string) ($result['output'] ?? '')));
    }
    ntp_save_settings($enabled, $servers);
    return [
        'servers' => $servers,
        'output' => trim((string) ($result['output'] ?? '')),
        'status' => ntp_live_status(),
    ];
}

function ntp_sync_now(): array
{
    $settings = ntp_settings();
    if (empty($settings['enabled'])) {
        throw new RuntimeException('Önce NTP eşitlemesini etkinleştirin');
    }
    $result = pbx_ssh(
        "timedatectl set-ntp true\n"
        . "systemctl restart systemd-timesyncd.service\n"
        . "sleep 2\n"
        . "timedatectl timesync-status --no-pager"
    );
    if (empty($result['ok'])) {
        throw new RuntimeException('NTP eşitlemesi başlatılamadı: '
            . trim((string) ($result['output'] ?? '')));
    }
    return [
        'output' => trim((string) ($result['output'] ?? '')),
        'status' => ntp_live_status(),
    ];
}

function ntp_normalize_manual_datetime(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        throw new RuntimeException('Tarih ve saat gerekli');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $value) !== 1) {
        throw new RuntimeException('Geçersiz tarih veya saat formatı');
    }
    $normalized = str_replace('T', ' ', $value);
    if (strlen($normalized) === 16) {
        $normalized .= ':00';
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $normalized);
    if (!$dt || $dt->format('Y-m-d H:i:s') !== $normalized) {
        throw new RuntimeException('Geçersiz tarih veya saat');
    }
    return $normalized;
}

function ntp_manual_time_local_value(?string $systemTime): string
{
    $systemTime = trim((string) $systemTime);
    if ($systemTime === '') {
        return '';
    }
    try {
        return (new DateTimeImmutable($systemTime))->format('Y-m-d\TH:i');
    } catch (Throwable) {
        return '';
    }
}

function ntp_set_manual_time(string $datetimeInput): array
{
    $datetime = ntp_normalize_manual_datetime($datetimeInput);
    $commands = [
        'timedatectl set-ntp false',
        'systemctl disable --now systemd-timesyncd.service 2>/dev/null || true',
        'timedatectl set-time ' . escapeshellarg($datetime),
        'date --iso-8601=seconds',
    ];
    $result = pbx_ssh(implode("\n", $commands));
    if (empty($result['ok'])) {
        throw new RuntimeException('Sistem saati ayarlanamadı: '
            . trim((string) ($result['output'] ?? '')));
    }
    $settings = ntp_settings();
    try {
        $servers = ntp_normalize_servers((string) ($settings['ntp_servers'] ?? ''));
    } catch (Throwable) {
        $servers = ntp_default_servers();
    }
    if (!$servers) {
        $servers = ntp_default_servers();
    }
    ntp_save_settings(false, $servers);
    return [
        'datetime' => $datetime,
        'output' => trim((string) ($result['output'] ?? '')),
        'status' => ntp_live_status(),
    ];
}
