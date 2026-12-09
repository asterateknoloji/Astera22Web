<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/network.php';
require_once dirname(__DIR__) . '/includes/security_firewall.php';

function firewall_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

firewall_assert(
    security_firewall_normalize_networks([
        '10.200.164.71/24',
        '10.200.164.0/24',
        '45.10.252.253',
    ]) === ['10.200.164.0/24', '45.10.252.253/32'],
    'CIDR normalizasyonu veya tekrar temizleme hatalı'
);
firewall_assert(
    security_firewall_network_contains('10.200.164.0/24', '10.200.164.71/32'),
    'Yönetim ağı içindeki kaynak IP kabul edilmedi'
);
firewall_assert(
    !security_firewall_network_contains('10.200.164.46/32', '10.200.164.0/24'),
    'Tek yönetim IP adresi yeni yönetim ağını kapsıyor sayıldı'
);
firewall_assert(
    security_firewall_normalize_networks(['10.200.175.254/20']) === ['10.200.160.0/20'],
    '/20 gerçek ağ hesabı hatalı'
);
firewall_assert(
    network_ipv4_network_cidr('10.200.175.254/27') === '10.200.175.224/27',
    '/27 gerçek ağ hesabı hatalı'
);
firewall_assert(
    security_firewall_with_defaults([]) === ['78.186.134.9/32', '78.189.185.82/32'],
    'Sabit güvenilir IP adresleri merkezi varsayılana eklenmedi'
);
firewall_assert(
    security_firewall_policy_is_applied([
        'confirmed' => true,
        'applied_at' => '2026-11-20T09:00:00+03:00',
        'confirmed_at' => '2026-11-20T09:01:00+03:00',
        'updated_at' => '2026-11-20T09:01:00+03:00',
    ]),
    'Onaylanan firewall uygulanmış sayılmadı'
);
firewall_assert(
    !security_firewall_policy_is_applied([
        'confirmed' => true,
        'applied_at' => '2026-11-20T09:00:00+03:00',
        'confirmed_at' => '2026-11-20T09:01:00+03:00',
        'updated_at' => '2026-11-20T09:02:00+03:00',
    ]),
    'Yeni kayıt, eski uygulama ile uygulanmış sayıldı'
);

try {
    security_firewall_normalize_networks(['0.0.0.0/0']);
    throw new RuntimeException('0.0.0.0/0 kabul edildi');
} catch (InvalidArgumentException) {
}

$migration = (string) file_get_contents(
    dirname(__DIR__) . '/migrations/073_firewall_access_networks.sql'
);
foreach ([
    'CREATE TABLE IF NOT EXISTS firewall_policy',
    'CREATE TABLE IF NOT EXISTS firewall_access_networks',
    "access_type IN ('management', 'sip', 'rtp')",
    'UNIQUE (access_type, network)',
    "VALUES ('073_firewall_access_networks')",
] as $expected) {
    firewall_assert(str_contains($migration, $expected), 'Migration eksik: ' . $expected);
}
$defaultMigration = (string) file_get_contents(
    dirname(__DIR__) . '/migrations/074_firewall_default_trusted_networks.sql'
);
foreach (array_merge(security_firewall_default_trusted_networks(), [
    "VALUES ('074_firewall_default_trusted_networks')",
]) as $expected) {
    firewall_assert(
        str_contains($defaultMigration, $expected),
        'Sabit güvenilir ağ migration eksik: ' . $expected
    );
}

$api = (string) file_get_contents(dirname(__DIR__) . '/api.php');
$savePosition = strpos($api, "case 'security_firewall_save':");
$applyPosition = strpos($api, "case 'security_firewall_apply':");
firewall_assert(
    $savePosition !== false && $applyPosition !== false && $savePosition < $applyPosition,
    'Kaydet ve uygula işlemleri ayrılmamış'
);
firewall_assert(
    str_contains($api, "ufw --dry-run --force enable"),
    'UFW dry-run doğrulaması eksik'
);
firewall_assert(
    str_contains($api, "iptables-restore --test"),
    'iptables test doğrulaması eksik'
);
firewall_assert(
    str_contains($api, 'security_firewall_assert_network_change'),
    'Ağ değişikliği öncesi allowlist doğrulaması eksik'
);
firewall_assert(
    str_contains($api, 'security_firewall_add_management_network'),
    'Statik subnet otomatik yönetim kaydı eksik'
);
firewall_assert(
    str_contains($api, "case 'security_firewall_test':"),
    'UFW bağlantı testi adımı eksik'
);
firewall_assert(
    str_contains($api, "case 'security_firewall_disable':")
        && str_contains($api, "'ufw --force disable'")
        && str_contains($api, 'security_firewall_mark_disabled'),
    'UFW devre dışı bırakma işlemi eksik'
);
firewall_assert(
    str_contains($api, "escapeshellarg(implode(' ', \$management))"),
    'Fail2ban ignoreip yönetim ağlarından üretilmiyor'
);

$securityPage = (string) file_get_contents(dirname(__DIR__) . '/pages/security.php');
firewall_assert(
    str_contains($securityPage, 'method="post" action="index.php?p=security"'),
    'Firewall form POST fallback tanımı eksik'
);
firewall_assert(
    str_contains($securityPage, 'type="button" id="securityApply"'),
    'UFW Uygula düğmesi varsayılan submit davranışında'
);
firewall_assert(
    str_contains($securityPage, 'id="securityUfwToggle"')
        && str_contains($securityPage, 'data-enabled='),
    'UFW aç/kapat düğmesi eksik'
);
foreach (security_firewall_default_trusted_networks() as $network) {
    firewall_assert(
        str_contains($securityPage, '$defaultTrustedNetworks'),
        'Sabit güvenilir IP gösterimi eksik: ' . $network
    );
}

$javascript = (string) file_get_contents(dirname(__DIR__) . '/assets/js/app.js');
firewall_assert(
    str_contains($javascript, 'applyButton.onclick = () => form.requestSubmit()'),
    'UFW Uygula JavaScript handler eksik'
);
firewall_assert(
    str_contains($javascript, "this.post('security_firewall_test')"),
    'Bağlantı testi JavaScript handler eksik'
);
firewall_assert(
    str_contains($javascript, "this.post('security_firewall_disable')")
        && str_contains($javascript, 'setUfwState(false)'),
    'UFW kapatma JavaScript handler eksik'
);
firewall_assert(
    str_contains($javascript, 'await saveDraft()')
        && str_contains($javascript, "this.post('network_setting_apply', data())"),
    'Network Kaydet ve Uygula birleşik akışı eksik'
);

$networkPage = (string) file_get_contents(dirname(__DIR__) . '/pages/network.php');
firewall_assert(
    str_contains($networkPage, 'method="post" action="index.php?p=network"'),
    'Network form güvenli POST fallback tanımı eksik'
);

$firewallHelper = (string) file_get_contents(dirname(__DIR__) . '/includes/security_firewall.php');
firewall_assert(
    str_contains($firewallHelper, 'ON CONFLICT (access_type,network) DO NOTHING')
        && str_contains($firewallHelper, 'if ($statement->fetchColumn() !== false)'),
    'No-op yönetim ağı kaydı firewall policy durumunu gereksiz değiştirebilir'
);
firewall_assert(
    str_contains($firewallHelper, 'function security_firewall_mark_disabled')
        && str_contains($firewallHelper, 'applied_at=NULL'),
    'UFW kapalı durumu policy kaydında uygulanmış görünmemelidir'
);

$fail2ban = (string) file_get_contents(dirname(__DIR__) . '/bin/fail2ban_root.sh');
foreach ([
    'sync-management', 'SSH_JAIL=', '[sshd]', 'ignoreip = $networks',
    '22,45555,45556', 'fail2ban-client -t',
    'touch /var/log/asterisk/security.log',
] as $expected) {
    firewall_assert(str_contains($fail2ban, $expected), 'Fail2ban üretimi eksik: ' . $expected);
}

echo "security_firewall_test: ok\n";
