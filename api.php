<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/extension_recording.php';
require_once __DIR__ . '/includes/extension_did.php';
require_once __DIR__ . '/includes/extension_import.php';
require_once __DIR__ . '/includes/callcenter.php';

$action = (string) ($_POST['action'] ?? '');
$webphoneCrmAccess = false;
if (empty($_SESSION['user']) && str_starts_with($action, 'crm_')) {
    $webphoneId = (string) ($_SESSION['webphone_extension_id'] ?? '');
    $softphoneId = (string) ($_SESSION['softphone_crm_extension_id'] ?? '');
    $webphoneExtension = $webphoneId !== ''
        ? find_by('extensions', 'id', $webphoneId)
        : ($softphoneId !== '' ? find_by('extensions', 'id', $softphoneId) : null);
    $softphoneAccess = $webphoneId === ''
        && softphone_crm_extension_allowed($webphoneExtension);
    if (
        $webphoneExtension
        && (!empty($webphoneExtension['webrtc']) || $softphoneAccess)
    ) {
        $_SESSION['user_dept'] = (string) ($webphoneExtension['dept'] ?? '');
        $_SESSION['username'] = ($softphoneAccess ? 'Softphone ' : 'WebPhone ')
            . (string) ($webphoneExtension['exten'] ?? '');
        $webphoneCrmAccess = $_SESSION['user_dept'] !== '';
    }
}
if (!$webphoneCrmAccess) {
    require_login();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'POST gerekli'], 405);
}
if (!csrf_ok()) {
    json_out(['ok' => false, 'error' => 'Güvenlik doğrulaması başarısız'], 403);
}
if (!panel_user_can_action($action)) {
    json_out(['ok' => false, 'error' => 'Bu işlem için menü yetkiniz yok'], 403);
}

function security_networks(string|array $input): array
{
    try {
        return security_firewall_normalize_networks($input);
    } catch (InvalidArgumentException $exception) {
        json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
    }
}

function network_posted_setting(): array
{
    if (!is_super()) {
        json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
    }
    $interface = network_interface_name((string) ($_POST['interface_name'] ?? ''));
    $inventory = network_inventory();
    $live = null;
    foreach ($inventory as $row) {
        if ((string) ($row['interface_name'] ?? '') === $interface) {
            $live = $row;
            break;
        }
    }
    if ($interface === '' || !$live) {
        json_out(['ok' => false, 'error' => 'Ethernet arayüzü bulunamadı'], 422);
    }
    $displayName = trim((string) ($_POST['display_name'] ?? ''));
    if (mb_strlen($displayName) > 80 || preg_match('/[\x00-\x1F\x7F]/u', $displayName) === 1) {
        json_out(['ok' => false, 'error' => 'Ethernet adı en fazla 80 karakter olmalı ve kontrol karakteri içermemelidir'], 422);
    }
    $dept = require_dept_id();
    $method = (string) ($_POST['method'] ?? 'dhcp');
    if (!in_array($method, ['dhcp', 'manual'], true)) {
        json_out(['ok' => false, 'error' => 'Geçersiz IPv4 yöntemi'], 422);
    }
    $cidr = trim((string) ($_POST['ipv4_cidr'] ?? ''));
    $ip = '';
    $prefix = '';
    if ($method === 'manual') {
        [$ip, $prefix] = array_pad(explode('/', $cidr, 2), 2, '');
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || !ctype_digit($prefix) || (int) $prefix < 1 || (int) $prefix > 32) {
            json_out(['ok' => false, 'error' => 'Statik IPv4 adresini 192.168.181.74/24 biçiminde girin'], 422);
        }
        $cidr = $ip . '/' . (int) $prefix;
    } else {
        $cidr = '';
    }
    $gateway = trim((string) ($_POST['gateway'] ?? ''));
    if ($gateway !== '' && filter_var($gateway, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        json_out(['ok' => false, 'error' => 'Geçersiz IPv4 ağ geçidi'], 422);
    }
    if ($method === 'manual' && $gateway !== '') {
        $mask = (0xFFFFFFFF << (32 - (int) $prefix)) & 0xFFFFFFFF;
        if ((ip2long($ip) & $mask) !== (ip2long($gateway) & $mask)) {
            json_out(['ok' => false, 'error' => 'IPv4 adresi ile ağ geçidi aynı ağda olmalıdır'], 422);
        }
    }
    if ($method === 'manual') {
        foreach ($inventory as $otherInterface) {
            if ((string) ($otherInterface['interface_name'] ?? '') === $interface) continue;
            $otherIp = explode('/', (string) ($otherInterface['ipv4_cidr'] ?? ''), 2)[0];
            if ($otherIp !== '' && $otherIp === $ip) {
                json_out([
                    'ok' => false,
                    'error' => 'Bu IPv4 adresi ' . (string) $otherInterface['interface_name']
                        . ' Ethernet kartında zaten kullanılıyor',
                ], 409);
            }
        }
        foreach (network_settings() as $otherSetting) {
            if ((string) ($otherSetting['interface_name'] ?? '') === $interface) continue;
            $otherIp = explode('/', (string) ($otherSetting['ipv4_cidr'] ?? ''), 2)[0];
            if ($otherIp !== '' && $otherIp === $ip) {
                json_out([
                    'ok' => false,
                    'error' => 'Bu IPv4 adresi ' . (string) $otherSetting['interface_name']
                        . ' için kayıtlı durumda',
                ], 409);
            }
        }
    }
    $dns = [];
    foreach (preg_split('/[\s,;]+/', trim((string) ($_POST['dns_servers'] ?? ''))) as $server) {
        if ($server === '') {
            continue;
        }
        if (filter_var($server, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            json_out(['ok' => false, 'error' => 'Geçersiz DNS sunucusu: ' . $server], 422);
        }
        $dns[$server] = true;
    }
    $mtu = (int) ($_POST['mtu'] ?? 1500);
    if ($mtu < 576 || $mtu > 9000) {
        json_out(['ok' => false, 'error' => 'MTU 576 ile 9000 arasında olmalıdır'], 422);
    }
    return [
        'interface_name' => $interface,
        'display_name' => $displayName,
        'dept_id' => $dept,
        'method' => $method,
        'ipv4_cidr' => $cidr,
        'gateway' => $gateway,
        'dns_servers' => implode(',', array_keys($dns)),
        'mtu' => $mtu,
        'connection_uuid' => (string) ($live['connection_uuid'] ?? ''),
        'rollback_unit' => '',
        'backup_connection' => '',
        'confirmed' => true,
        'applied_at' => '',
    ];
}

function network_posted_route(): array
{
    if (!is_super()) {
        json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
    }
    $dept = require_dept_id();
    $interface = network_interface_name((string) ($_POST['interface_name'] ?? ''));
    $liveInterface = null;
    foreach (network_inventory() as $inventoryRow) {
        if ((string) ($inventoryRow['interface_name'] ?? '') === $interface) {
            $liveInterface = $inventoryRow;
            break;
        }
    }
    if ($interface === '' || !$liveInterface) {
        json_out(['ok' => false, 'error' => 'Ethernet arayüzü bulunamadı'], 422);
    }
    $destination = trim((string) ($_POST['destination'] ?? ''));
    [$network, $prefix] = array_pad(explode('/', $destination, 2), 2, '32');
    if (filter_var($network, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
        || !ctype_digit($prefix) || (int) $prefix < 0 || (int) $prefix > 32) {
        json_out([
            'ok' => false,
            'error' => 'Hedefi 10.0.10.10 veya 10.20.0.0/16 biçiminde girin',
        ], 422);
    }
    $destination = $network . '/' . (int) $prefix;
    if ($destination === '0.0.0.0/0') {
        json_out([
            'ok' => false,
            'error' => 'Varsayılan rota Ethernet kartının ağ geçidi alanından yönetilmelidir',
        ], 422);
    }
    $gateway = trim((string) ($_POST['gateway'] ?? ''));
    if (filter_var($gateway, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        json_out(['ok' => false, 'error' => 'Geçerli bir IPv4 ağ geçidi girin'], 422);
    }
    $metric = (int) ($_POST['metric'] ?? 100);
    if ($metric < 0 || $metric > 65535) {
        json_out(['ok' => false, 'error' => 'Metric 0 ile 65535 arasında olmalıdır'], 422);
    }
    $description = trim((string) ($_POST['description'] ?? ''));
    if (mb_strlen($description) > 160) {
        json_out(['ok' => false, 'error' => 'Rota açıklaması en fazla 160 karakter olabilir'], 422);
    }
    $gatewayCheck = pbx_ssh(
        'ip -4 route get ' . escapeshellarg($gateway)
        . ' oif ' . escapeshellarg($interface) . ' >/dev/null'
    );
    $liveCidr = (string) ($liveInterface['ipv4_cidr'] ?? '');
    $liveAddress = explode('/', $liveCidr, 2)[0] ?? '';
    $canApply = $liveCidr !== ''
        && ($gateway === $liveAddress || !empty($gatewayCheck['ok']));
    return [
        'dept_id' => $dept,
        'interface_name' => $interface,
        'destination' => $destination,
        'gateway' => $gateway,
        'metric' => $metric,
        'description' => $description,
        'enabled' => $canApply,
    ];
}

function asterisk_log_files(): array
{
    $result = pbx_ssh(
        "find /var/log/asterisk -maxdepth 1 -type f "
        . "-printf '%f\\t%s\\t%T@\\n' 2>/dev/null | sort"
    );
    $files = [];
    foreach (preg_split('/\r?\n/', trim((string) ($result['output'] ?? ''))) as $line) {
        if ($line === '') {
            continue;
        }
        [$name, $size, $modified] = array_pad(explode("\t", $line, 3), 3, '');
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $name) !== 1) {
            continue;
        }
        $files[$name] = [
            'name' => $name,
            'label' => 'Asterisk · ' . $name,
            'path' => '/var/log/asterisk/' . $name,
            'type' => 'file',
            'size' => max(0, (int) $size),
            'modified' => max(0, (int) (float) $modified),
        ];
    }
    $securityLogs = [
        'security-fail2ban.log' => ['Güvenlik · Fail2Ban', '/var/log/fail2ban.log'],
        'security-auth.log' => ['Güvenlik · SSH / Kimlik doğrulama', '/var/log/auth.log'],
    ];
    foreach ($securityLogs as $name => [$label, $path]) {
        $stat = pbx_ssh(
            'test -f ' . escapeshellarg($path)
            . ' && stat -c ' . escapeshellarg('%s %Y') . ' -- ' . escapeshellarg($path)
        );
        if (empty($stat['ok'])) {
            continue;
        }
        [$size, $modified] = array_pad(
            preg_split('/\s+/', trim((string) ($stat['output'] ?? '')), 2) ?: [],
            2,
            '0'
        );
        $files[$name] = [
            'name' => $name,
            'label' => $label,
            'path' => $path,
            'type' => 'file',
            'size' => max(0, (int) $size),
            'modified' => max(0, (int) $modified),
        ];
    }
    $files['security-fail2ban-journal'] = [
        'name' => 'security-fail2ban-journal',
        'label' => 'Güvenlik · Fail2Ban servis günlüğü',
        'path' => '',
        'type' => 'journal',
        'size' => 0,
        'modified' => time(),
    ];
    return array_values($files);
}

function pri_channel_numbers(string $spec): array
{
    $spec = preg_replace('/\s+/', '', $spec) ?? '';
    if ($spec === '' || preg_match('/^\d+(?:-\d+)?(?:,\d+(?:-\d+)?)*$/D', $spec) !== 1) {
        json_out(['ok' => false, 'error' => 'B-kanalları 1-15,17-31 biçiminde olmalıdır'], 422);
    }
    $channels = [];
    foreach (explode(',', $spec) as $part) {
        [$first, $last] = array_pad(explode('-', $part, 2), 2, $part);
        $first = (int) $first;
        $last = (int) $last;
        if ($first < 1 || $last < $first || $last > 1024 || ($last - $first) > 255) {
            json_out(['ok' => false, 'error' => 'Geçersiz DAHDI kanal aralığı: ' . $part], 422);
        }
        for ($channel = $first; $channel <= $last; $channel++) {
            $channels[$channel] = true;
        }
    }
    return array_keys($channels);
}

function pri_detected_spans(string $output): array
{
    preg_match_all(
        '/^\[(\d+)\]\R(.*?)(?=^\[\d+\]\R|^--- Asterisk DAHDI ---|\z)/ms',
        $output,
        $matches,
        PREG_SET_ORDER
    );
    $spans = [];
    foreach ($matches as $match) {
        $span = ['span' => (int) $match[1]];
        foreach (preg_split('/\R/', trim((string) $match[2])) as $line) {
            if (!str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if (in_array($key, ['basechan', 'totchans', 'syncsrc'], true)) {
                $span[$key] = (int) $value;
            } elseif (in_array($key, ['active', 'alarms', 'description', 'name', 'devicetype', 'type'], true)) {
                $span[$key] = $value;
            }
        }
        $spans[] = $span;
    }
    return $spans;
}

try {
    switch ($action) {
        case 'visual_ivr_catalog':
            $dept = require_dept_id();
            json_out(['ok' => true, 'catalog' => visual_ivr_config_catalog($dept)]);

        case 'visual_ivr_integration_catalog':
            $dept = require_dept_id();
            json_out(['ok' => true, 'integration' => visual_ivr_integration_catalog($dept)]);

        case 'visual_ivr_db_catalog':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece yetkili sistem yöneticisi'], 403);
            }
            $dept = require_dept_id();
            json_out(['ok' => true, 'database' => visual_ivr_db_catalog($dept)]);

        case 'visual_ivr_db_connection_save':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece yetkili sistem yöneticisi'], 403);
            }
            $dept = require_dept_id();
            try {
                $connection = visual_ivr_db_connection_save($dept, $_POST);
            } catch (InvalidArgumentException|JsonException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(['ok' => true, 'connection' => $connection]);

        case 'visual_ivr_db_operation_save':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece yetkili sistem yöneticisi'], 403);
            }
            $dept = require_dept_id();
            try {
                $operation = visual_ivr_db_operation_save($dept, $_POST);
            } catch (InvalidArgumentException|JsonException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(['ok' => true, 'operation' => $operation]);

        case 'visual_ivr_db_connection_test':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece yetkili sistem yöneticisi'], 403);
            }
            $dept = require_dept_id();
            try {
                $result = visual_ivr_db_connection_test(
                    $dept,
                    (int) ($_POST['connection_id'] ?? 0)
                );
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(['ok' => true, 'result' => $result]);

        case 'visual_ivr_db_operation_disable':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece yetkili sistem yöneticisi'], 403);
            }
            $dept = require_dept_id();
            try {
                visual_ivr_db_operation_disable(
                    $dept,
                    (int) ($_POST['operation_id'] ?? 0)
                );
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(['ok' => true]);

        case 'visual_ivr_asr_catalog':
            require_dept_id();
            json_out([
                'ok' => true,
                'asr' => [
                    'configured' => false,
                    'runtime_supported' => false,
                    'grammars' => [],
                    'message' => 'ASR çalışma zamanı bu kurulumda yapılandırılmadı.',
                ],
            ]);

        case 'visual_ivr_projects':
            $dept = require_dept_id();
            json_out([
                'ok' => true,
                'projects' => visual_ivr_projects($dept),
                'inventory' => visual_ivr_inventory($dept),
            ]);

        case 'visual_ivr_project_create':
            $dept = require_dept_id();
            try {
                $project = visual_ivr_project_create($dept, (string) ($_POST['name'] ?? ''));
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(['ok' => true, 'project' => $project]);

        case 'visual_ivr_validate':
            $dept = require_dept_id();
            $validation = visual_ivr_validate_document(
                visual_ivr_decode_document((string) ($_POST['document'] ?? $_POST['graph'] ?? '')),
                visual_ivr_inventory($dept)
            );
            json_out(['ok' => true, 'validation' => $validation]);

        case 'visual_ivr_preview':
            $dept = require_dept_id();
            $document = visual_ivr_decode_document((string) ($_POST['document'] ?? $_POST['graph'] ?? ''));
            $validation = visual_ivr_validate_document($document, visual_ivr_inventory($dept));
            if (!$validation['ok']) {
                json_out(['ok' => false, 'error' => implode("\n", $validation['errors'])], 422);
            }
            $target = (string) ($_POST['target'] ?? '');
            $asterisk = $target !== ''
                ? ($target === 'asterisk13' ? 13 : ($target === 'asterisk22' ? 22 : 0))
                : (int) ($_POST['asterisk_version'] ?? 22);
            json_out([
                'ok' => true,
                'preview' => visual_ivr_compile_document(
                    $validation['document'],
                    $dept,
                    (int) ($_POST['project_id'] ?? 0),
                    max(1, (int) ($_POST['version_number'] ?? 1)),
                    $asterisk
                ),
            ]);

        case 'visual_ivr_publish':
            $dept = require_dept_id();
            if (!visual_ivr_publish_authorized($dept)) {
                json_out(['ok' => false, 'error' => 'Visual IVR yayınlama yetkisi gerekli'], 403);
            }
            try {
                $publish = visual_ivr_publish_version(
                    $dept,
                    (int) ($_POST['project_id'] ?? 0),
                    (int) ($_POST['version_id'] ?? 0),
                    (int) ($_POST['asterisk_version'] ?? 22),
                    (string) ($_POST['target_server'] ?? 'local')
                );
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out([
                'ok' => true,
                'publish' => $publish,
                'message' => 'Test artifact ve departman IVR rotaları atomik olarak üretildi; Asterisk reload yapılmadı.',
            ]);

        case 'visual_ivr_publish_rollback':
            $dept = require_dept_id();
            if (!visual_ivr_publish_authorized($dept)) {
                json_out(['ok' => false, 'error' => 'Visual IVR yayınlama yetkisi gerekli'], 403);
            }
            try {
                $rollback = visual_ivr_rollback_publish(
                    $dept,
                    (int) ($_POST['publish_id'] ?? 0),
                    (string) ($_POST['target_server'] ?? 'local')
                );
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out([
                'ok' => true,
                'rollback' => $rollback,
                'message' => 'Visual IVR departman route stub kayıtları kaldırıldı; Asterisk reload yapılmadı.',
            ]);

        case 'visual_ivr_project_update':
            $dept = require_dept_id();
            try {
                $project = visual_ivr_project_update(
                    $dept,
                    (int) ($_POST['project_id'] ?? 0),
                    (string) ($_POST['name'] ?? '')
                );
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(['ok' => true, 'project' => $project]);

        case 'visual_ivr_project_archive':
            $dept = require_dept_id();
            visual_ivr_project_archive($dept, (int) ($_POST['project_id'] ?? 0));
            json_out(['ok' => true]);

        case 'visual_ivr_version_load':
            $dept = require_dept_id();
            $versionId = (int) ($_POST['version_id'] ?? 0);
            json_out([
                'ok' => true,
                'result' => visual_ivr_load_document(
                    $dept,
                    (int) ($_POST['project_id'] ?? 0),
                    $versionId > 0 ? $versionId : null
                ),
                'inventory' => visual_ivr_inventory($dept),
            ]);

        case 'visual_ivr_version_save':
            $dept = require_dept_id();
            try {
                $document = visual_ivr_decode_document(
                    (string) ($_POST['document'] ?? $_POST['graph'] ?? '')
                );
                $version = visual_ivr_save_document(
                    $dept,
                    (int) ($_POST['project_id'] ?? 0),
                    $document,
                    (string) ($_POST['title'] ?? '')
                );
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(['ok' => true, 'version' => $version]);

        case 'license_import':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $envelope = trim((string) ($_POST['license_envelope'] ?? ''));
            if ($envelope === '' || strlen($envelope) > 1048576) {
                json_out(['ok' => false, 'error' => 'Lisans zarfı boş veya çok büyük'], 422);
            }
            try {
                $status = license_import_envelope($envelope);
            } catch (JsonException|InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out([
                'ok' => true,
                'message' => 'İmzalı lisans doğrulandı ve etkinleştirildi',
                'status' => $status,
            ]);

        case 'license_issuer_customer_save':
            if (!is_super() || !license_issuer_enabled()) {
                json_out(['ok' => false, 'error' => 'Vendor lisans yöneticisi etkin değil'], 403);
            }
            try {
                $customerId = license_issuer_save_customer($_POST);
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(['ok' => true, 'customer_id' => $customerId, 'message' => 'Müşteri kaydedildi']);

        case 'license_issuer_issue':
        case 'license_issuer_renew':
            if (!is_super() || !license_issuer_enabled()) {
                json_out(['ok' => false, 'error' => 'Vendor lisans yöneticisi etkin değil'], 403);
            }
            try {
                $previousId = (int) ($_POST['previous_document_id'] ?? 0);
                $result = $action === 'license_issuer_renew'
                    ? license_issuer_renew($previousId, $_POST)
                    : license_issuer_issue($_POST);
            } catch (InvalidArgumentException|JsonException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(array_merge(['ok' => true, 'message' => 'İmzalı lisans üretildi'], $result));

        case 'license_issuer_revoke':
            if (!is_super() || !license_issuer_enabled()) {
                json_out(['ok' => false, 'error' => 'Vendor lisans yöneticisi etkin değil'], 403);
            }
            try {
                license_issuer_revoke(
                    (int) ($_POST['document_id'] ?? 0),
                    (string) ($_POST['reason'] ?? '')
                );
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(['ok' => true, 'message' => 'Lisans iptal edildi']);

        case 'ami_user_save':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            try {
                ami_save_user($_POST);
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(['ok' => true, 'message' => 'AMI kullanıcısı kaydedildi ve Asterisk’e uygulandı']);

        case 'ami_user_delete':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            try {
                ami_delete_user(trim((string) ($_POST['manager_name'] ?? '')));
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out(['ok' => true, 'message' => 'AMI kullanıcısı silindi']);

        case 'integration_fidelio_save':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            require_once __DIR__ . '/includes/integrations.php';
            $dept = require_dept_id();
            $name = trim((string) ($_POST['name'] ?? 'Fidelio PMS'));
            $mode = (string) ($_POST['connection_mode'] ?? 'client');
            $host = trim((string) ($_POST['remote_host'] ?? ''));
            $bindAddress = trim((string) ($_POST['bind_address'] ?? '0.0.0.0'));
            $port = (int) ($_POST['port'] ?? 5001);
            $reconnect = (int) ($_POST['reconnect_seconds'] ?? 10);
            $timeout = (int) ($_POST['connect_timeout_seconds'] ?? 10);
            $terminator = (string) ($_POST['message_terminator'] ?? 'CRLF');
            $charset = (string) ($_POST['charset'] ?? 'UTF-8');
            if ($name === '' || strlen($name) > 160) {
                json_out(['ok' => false, 'error' => 'Entegrasyon adı zorunludur'], 422);
            }
            if (!in_array($mode, ['client', 'server'], true)) {
                json_out(['ok' => false, 'error' => 'Bağlantı modu geçersiz'], 422);
            }
            if ($mode === 'client' && ($host === '' || strlen($host) > 255 || preg_match('/^[A-Za-z0-9._:-]+$/', $host) !== 1)) {
                json_out(['ok' => false, 'error' => 'Geçerli Fidelio sunucu adresi girin'], 422);
            }
            if (filter_var($bindAddress, FILTER_VALIDATE_IP) === false) {
                json_out(['ok' => false, 'error' => 'Dinleme IP adresi geçersiz'], 422);
            }
            if ($port < 1 || $port > 65535) {
                json_out(['ok' => false, 'error' => 'Port 1-65535 arasında olmalıdır'], 422);
            }
            if (!in_array($terminator, ['CRLF', 'LF', 'ETX'], true)
                || !in_array($charset, ['UTF-8', 'ISO-8859-9', 'WINDOWS-1254'], true)) {
                json_out(['ok' => false, 'error' => 'FIAS metin ayarı geçersiz'], 422);
            }
            $existing = integration_fidelio_connector($dept);
            $pdo = callcenter_pdo();
            if (!$pdo) {
                json_out(['ok' => false, 'error' => 'Veritabanı bağlantısı gerekli'], 503);
            }
            $pdo->beginTransaction();
            try {
                if ($existing) {
                    $connectorId = (int) $existing['connector_id'];
                    callcenter_execute(
                        'UPDATE integration_connectors SET name=:name,enabled=:enabled,connection_mode=:mode,'
                        . 'bind_address=:bind,remote_host=:host,port=:port,reconnect_seconds=:reconnect,'
                        . 'connect_timeout_seconds=:timeout,connection_status=:status,last_error=:error,updated_at=now() '
                        . 'WHERE connector_id=:connector AND dept_id=:dept',
                        [
                            'name' => $name, 'enabled' => isset($_POST['enabled']), 'mode' => $mode,
                            'bind' => $bindAddress, 'host' => $host, 'port' => $port,
                            'reconnect' => max(1, min(3600, $reconnect)),
                            'timeout' => max(1, min(120, $timeout)),
                            'status' => isset($_POST['enabled']) ? 'waiting' : 'disabled',
                            'error' => '', 'connector' => $connectorId, 'dept' => $dept,
                        ]
                    );
                } else {
                    $connector = callcenter_rows(
                        'INSERT INTO integration_connectors '
                        . '(dept_id,integration_type,provider,name,enabled,connection_mode,bind_address,remote_host,'
                        . 'port,reconnect_seconds,connect_timeout_seconds,connection_status) '
                        . 'VALUES (:dept,:type,:provider,:name,:enabled,:mode,:bind,:host,:port,:reconnect,:timeout,:status) '
                        . 'RETURNING connector_id',
                        [
                            'dept' => $dept, 'type' => 'pms', 'provider' => 'fidelio_fias', 'name' => $name,
                            'enabled' => isset($_POST['enabled']), 'mode' => $mode, 'bind' => $bindAddress,
                            'host' => $host, 'port' => $port, 'reconnect' => max(1, min(3600, $reconnect)),
                            'timeout' => max(1, min(120, $timeout)),
                            'status' => isset($_POST['enabled']) ? 'waiting' : 'disabled',
                        ]
                    )[0] ?? [];
                    $connectorId = (int) ($connector['connector_id'] ?? 0);
                }
                callcenter_execute(
                    'INSERT INTO pms_fidelio_settings '
                    . '(connector_id,fias_version,hotel_code,charset,message_terminator,keepalive_seconds,auto_create_room_mapping) '
                    . 'VALUES (:connector,:version,:hotel,:charset,:terminator,:keepalive,:auto) '
                    . 'ON CONFLICT (connector_id) DO UPDATE SET fias_version=EXCLUDED.fias_version,'
                    . 'hotel_code=EXCLUDED.hotel_code,charset=EXCLUDED.charset,message_terminator=EXCLUDED.message_terminator,'
                    . 'keepalive_seconds=EXCLUDED.keepalive_seconds,auto_create_room_mapping=EXCLUDED.auto_create_room_mapping,'
                    . 'updated_at=now()',
                    [
                        'connector' => $connectorId,
                        'version' => mb_substr(trim((string) ($_POST['fias_version'] ?? '2.20')), 0, 20),
                        'hotel' => mb_substr(trim((string) ($_POST['hotel_code'] ?? '')), 0, 80),
                        'charset' => $charset, 'terminator' => $terminator,
                        'keepalive' => max(10, min(3600, (int) ($_POST['keepalive_seconds'] ?? 60))),
                        'auto' => isset($_POST['auto_create_room_mapping']),
                    ]
                );
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $exception;
            }
            json_out(['ok' => true, 'connector_id' => $connectorId]);

        case 'integration_fidelio_test':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            require_once __DIR__ . '/includes/integrations.php';
            $dept = require_dept_id();
            $connector = integration_fidelio_connector($dept);
            if (!$connector) {
                json_out(['ok' => false, 'error' => 'Önce Fidelio ayarlarını kaydedin'], 404);
            }
            if ((string) $connector['connection_mode'] === 'server') {
                json_out([
                    'ok' => true,
                    'message' => 'Sunucu modu ' . $connector['bind_address'] . ':' . $connector['port']
                        . ' adresinde Fidelio bağlantısını bekler.',
                    'status' => $connector['connection_status'],
                ]);
            }
            $socket = @stream_socket_client(
                'tcp://' . $connector['remote_host'] . ':' . $connector['port'],
                $errno,
                $error,
                (int) $connector['connect_timeout_seconds']
            );
            if (!$socket) {
                json_out(['ok' => false, 'error' => "Bağlantı kurulamadı: {$error} ({$errno})"], 422);
            }
            fclose($socket);
            json_out(['ok' => true, 'message' => 'TCP bağlantısı başarılı.']);

        case 'integration_fidelio_mapping_save':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            require_once __DIR__ . '/includes/integrations.php';
            $dept = require_dept_id();
            $connector = integration_fidelio_connector($dept);
            if (!$connector) {
                json_out(['ok' => false, 'error' => 'Önce Fidelio ayarlarını kaydedin'], 404);
            }
            $room = trim((string) ($_POST['room_number'] ?? ''));
            $extension = preg_replace('/\D/', '', (string) ($_POST['extension_number'] ?? '')) ?? '';
            if ($room === '' || strlen($room) > 40 || $extension === '' || strlen($extension) > 40) {
                json_out(['ok' => false, 'error' => 'Oda ve dahili numarası zorunludur'], 422);
            }
            $extensionRow = find_by('extensions', 'id', ext_id($dept, $extension));
            if (!$extensionRow) {
                json_out(['ok' => false, 'error' => 'Seçilen dahili bu firmada bulunamadı'], 422);
            }
            callcenter_execute(
                'INSERT INTO pms_room_mappings (dept_id,connector_id,room_number,extension_number,active) '
                . 'VALUES (:dept,:connector,:room,:extension,TRUE) '
                . 'ON CONFLICT (connector_id,room_number) DO UPDATE SET '
                . 'extension_number=EXCLUDED.extension_number,active=TRUE,updated_at=now()',
                [
                    'dept' => $dept, 'connector' => (int) $connector['connector_id'],
                    'room' => $room, 'extension' => $extension,
                ]
            );
            json_out(['ok' => true]);

        case 'integration_fidelio_mapping_delete':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            require_once __DIR__ . '/includes/integrations.php';
            $dept = require_dept_id();
            callcenter_execute(
                'DELETE FROM pms_room_mappings WHERE mapping_id=:mapping AND dept_id=:dept',
                ['mapping' => (int) ($_POST['mapping_id'] ?? 0), 'dept' => $dept]
            );
            json_out(['ok' => true]);

        case 'integration_syslog_save':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            require_once __DIR__ . '/includes/syslog_integration.php';
            $dept = require_dept_id();
            $name = trim((string) ($_POST['name'] ?? 'Remote Syslog'));
            $host = trim((string) ($_POST['remote_host'] ?? ''));
            $transport = (string) ($_POST['transport'] ?? 'udp');
            $port = (int) ($_POST['port'] ?? ($transport === 'tls' ? 6514 : 514));
            $facility = (int) ($_POST['facility'] ?? 16);
            $appName = trim((string) ($_POST['app_name'] ?? 'astera-pbx'));
            $enabled = isset($_POST['enabled']);
            $exportSystem = isset($_POST['export_system_alarms']);
            $exportPbx = isset($_POST['export_pbx_alarms']);
            $exportAudit = isset($_POST['export_audit_logs']);
            if ($name === '' || strlen($name) > 160) {
                json_out(['ok' => false, 'error' => 'Syslog bağlantı adı zorunludur'], 422);
            }
            if (($enabled || $host !== '')
                && ($host === '' || strlen($host) > 255 || preg_match('/^[A-Za-z0-9._:-]+$/', $host) !== 1)) {
                json_out(['ok' => false, 'error' => 'Geçerli Syslog sunucu adresi girin'], 422);
            }
            if (!in_array($transport, ['udp', 'tcp', 'tls'], true) || $port < 1 || $port > 65535) {
                json_out(['ok' => false, 'error' => 'Syslog protokolü veya portu geçersiz'], 422);
            }
            if ($facility < 0 || $facility > 23 || preg_match('/^[A-Za-z0-9_.-]{1,48}$/', $appName) !== 1) {
                json_out(['ok' => false, 'error' => 'Facility veya uygulama adı geçersiz'], 422);
            }
            if ($enabled && !$exportSystem && !$exportPbx && !$exportAudit) {
                json_out(['ok' => false, 'error' => 'En az bir aktarılacak veri türü seçin'], 422);
            }
            $existing = integration_syslog_connector($dept);
            $pdo = callcenter_pdo();
            if (!$pdo) {
                json_out(['ok' => false, 'error' => 'Veritabanı bağlantısı gerekli'], 503);
            }
            $pdo->beginTransaction();
            try {
                if ($existing) {
                    $connectorId = (int) $existing['connector_id'];
                    callcenter_execute(
                        'UPDATE integration_connectors SET name=:name,enabled=:enabled,remote_host=:host,'
                        . 'port=:port,connect_timeout_seconds=:timeout,connection_status=:status,last_error=:error,updated_at=now() '
                        . 'WHERE connector_id=:connector AND dept_id=:dept',
                        [
                            'name' => $name, 'enabled' => $enabled, 'host' => $host, 'port' => $port,
                            'timeout' => max(1, min(120, (int) ($_POST['connect_timeout_seconds'] ?? 10))),
                            'status' => $enabled ? 'waiting' : 'disabled', 'error' => '',
                            'connector' => $connectorId, 'dept' => $dept,
                        ]
                    );
                } else {
                    $row = callcenter_rows(
                        'INSERT INTO integration_connectors '
                        . '(dept_id,integration_type,provider,name,enabled,connection_mode,remote_host,port,'
                        . 'connect_timeout_seconds,connection_status) '
                        . 'VALUES (:dept,:type,:provider,:name,:enabled,:mode,:host,:port,:timeout,:status) '
                        . 'RETURNING connector_id',
                        [
                            'dept' => $dept, 'type' => 'logging', 'provider' => 'remote_syslog',
                            'name' => $name, 'enabled' => $enabled, 'mode' => 'client',
                            'host' => $host, 'port' => $port,
                            'timeout' => max(1, min(120, (int) ($_POST['connect_timeout_seconds'] ?? 10))),
                            'status' => $enabled ? 'waiting' : 'disabled',
                        ]
                    )[0] ?? [];
                    $connectorId = (int) ($row['connector_id'] ?? 0);
                }
                callcenter_execute(
                    'INSERT INTO integration_syslog_settings '
                    . '(connector_id,transport,facility,app_name,export_system_alarms,export_pbx_alarms,export_audit_logs) '
                    . 'VALUES (:connector,:transport,:facility,:app,:system,:pbx,:audit) '
                    . 'ON CONFLICT (connector_id) DO UPDATE SET transport=EXCLUDED.transport,facility=EXCLUDED.facility,'
                    . 'app_name=EXCLUDED.app_name,export_system_alarms=EXCLUDED.export_system_alarms,'
                    . 'export_pbx_alarms=EXCLUDED.export_pbx_alarms,export_audit_logs=EXCLUDED.export_audit_logs,updated_at=now()',
                    [
                        'connector' => $connectorId, 'transport' => $transport, 'facility' => $facility,
                        'app' => $appName, 'system' => $exportSystem, 'pbx' => $exportPbx, 'audit' => $exportAudit,
                    ]
                );
                $becameEnabled = $enabled && (!$existing || !integration_syslog_bool($existing['enabled'] ?? false));
                if ($becameEnabled) {
                    $alarmMax = (int) (callcenter_rows(
                        'SELECT COALESCE(MAX(event_id),0) AS id FROM callcenter_alarm_events WHERE dept_id=:dept',
                        ['dept' => $dept]
                    )[0]['id'] ?? 0);
                    $auditMax = (int) (callcenter_rows(
                        'SELECT COALESCE(MAX(audit_id),0) AS id FROM callcenter_audit_logs WHERE dept_id=:dept',
                        ['dept' => $dept]
                    )[0]['id'] ?? 0);
                    foreach (['alarm_events' => $alarmMax, 'audit_logs' => $auditMax] as $source => $lastId) {
                        callcenter_execute(
                            'INSERT INTO integration_syslog_cursors (connector_id,source_name,last_id) '
                            . 'VALUES (:connector,:source,:last) ON CONFLICT (connector_id,source_name) '
                            . 'DO UPDATE SET last_id=EXCLUDED.last_id,updated_at=now()',
                            ['connector' => $connectorId, 'source' => $source, 'last' => $lastId]
                        );
                    }
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $exception;
            }
            json_out(['ok' => true, 'connector_id' => $connectorId]);

        case 'integration_syslog_test':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            require_once __DIR__ . '/includes/syslog_integration.php';
            $dept = require_dept_id();
            $connector = integration_syslog_connector($dept);
            if (!$connector) {
                json_out(['ok' => false, 'error' => 'Önce Syslog ayarlarını kaydedin'], 404);
            }
            try {
                integration_syslog_send(
                    $connector,
                    'notice',
                    'connection_test',
                    'dept=' . $dept . ' message="Astera PBX uzak Syslog bağlantı testi başarılı"'
                );
                integration_connector_status((int) $connector['connector_id'], 'connected');
            } catch (Throwable $exception) {
                integration_connector_status((int) $connector['connector_id'], 'error', $exception->getMessage());
                throw $exception;
            }
            json_out(['ok' => true, 'message' => 'Test Syslog mesajı gönderildi.']);

        case 'backup_settings_save':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            require_once __DIR__ . '/includes/backups.php';
            $settings = backup_settings();
            $companyName = trim((string) ($_POST['company_name'] ?? ''));
            if ($companyName === '' || mb_strlen($companyName) > 120) {
                json_out(['ok' => false, 'error' => 'Firma adı zorunludur ve en fazla 120 karakter olabilir'], 422);
            }
            $retention = max(1, min(100, (int) ($_POST['retention_count'] ?? 10)));
            $scheduleEnabled = backup_bool($_POST['schedule_enabled'] ?? '');
            $scheduleFrequency = (string) ($_POST['schedule_frequency'] ?? 'monthly');
            $scheduleTime = trim((string) ($_POST['schedule_time'] ?? '02:00'));
            $scheduleWeekday = (int) ($_POST['schedule_weekday'] ?? 1);
            $scheduleDay = (int) ($_POST['schedule_day'] ?? 1);
            $scheduleMonth = (int) ($_POST['schedule_month'] ?? 1);
            $scheduleDate = trim((string) ($_POST['schedule_date'] ?? ''));
            if (!in_array($scheduleFrequency, ['once', 'daily', 'weekly', 'monthly', 'yearly'], true)
                || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $scheduleTime) !== 1
                || $scheduleWeekday < 1 || $scheduleWeekday > 7
                || $scheduleDay < 1 || $scheduleDay > 31
                || $scheduleMonth < 1 || $scheduleMonth > 12) {
                json_out(['ok' => false, 'error' => 'Otomatik backup zamanlaması geçersiz'], 422);
            }
            $scheduleOnceAt = null;
            if ($scheduleFrequency === 'once' && ($scheduleEnabled || $scheduleDate !== '')) {
                $scheduleOnceAt = DateTimeImmutable::createFromFormat(
                    '!Y-m-d H:i',
                    $scheduleDate . ' ' . $scheduleTime,
                    new DateTimeZone('Europe/Istanbul')
                );
                $dateErrors = DateTimeImmutable::getLastErrors();
                if (!$scheduleOnceAt
                    || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
                    || $scheduleOnceAt->format('Y-m-d') !== $scheduleDate) {
                    json_out(['ok' => false, 'error' => 'Tek seferlik backup tarihi geçersiz'], 422);
                }
            }
            $scheduleValues = [
                'schedule_enabled' => $scheduleEnabled,
                'schedule_frequency' => $scheduleFrequency,
                'schedule_time' => $scheduleTime,
                'schedule_weekday' => $scheduleWeekday,
                'schedule_day' => $scheduleDay,
                'schedule_month' => $scheduleMonth,
                'schedule_once_at' => $scheduleOnceAt?->format(DATE_ATOM),
            ];
            $scheduleNext = backup_schedule_next_run($scheduleValues, null, true);
            if ($scheduleEnabled && $scheduleNext === null) {
                json_out(['ok' => false, 'error' => 'Seçilen otomatik backup zamanı geçmiş veya geçersiz'], 422);
            }
            $remoteEnabled = backup_bool($_POST['remote_enabled'] ?? '');
            $remoteHost = trim((string) ($_POST['remote_host'] ?? ''));
            $remotePort = (int) ($_POST['remote_port'] ?? 22);
            $remoteUsername = trim((string) ($_POST['remote_username'] ?? ''));
            $remotePath = rtrim(trim((string) ($_POST['remote_path'] ?? '')), '/');
            if ($remotePath === '') {
                $remotePath = (string) (backup_default_settings()['remote_path'] ?? '');
            }
            $authMode = (string) ($_POST['remote_auth_mode'] ?? 'password');
            $keyPath = trim((string) ($_POST['remote_key_path'] ?? ''));
            if ($remoteEnabled) {
                if ($remoteHost === '' || preg_match('/^[A-Za-z0-9._:-]+$/', $remoteHost) !== 1
                    || $remoteUsername === '' || preg_match('/^[A-Za-z0-9._-]+$/', $remoteUsername) !== 1) {
                    json_out(['ok' => false, 'error' => 'Uzak sunucu veya kullanıcı adı geçersiz'], 422);
                }
                if ($remotePort < 1 || $remotePort > 65535
                    || $remotePath === ''
                    || preg_match('~^/?[A-Za-z0-9_./-]+$~', $remotePath) !== 1
                    || in_array('..', explode('/', $remotePath), true)) {
                    json_out(['ok' => false, 'error' => 'Uzak port veya dizin geçersiz'], 422);
                }
                if (!in_array($authMode, ['password', 'key'], true)) {
                    json_out(['ok' => false, 'error' => 'Uzak doğrulama yöntemi geçersiz'], 422);
                }
                if ($authMode === 'key' && ($keyPath === '' || !str_starts_with($keyPath, '/etc/astera/'))) {
                    json_out(['ok' => false, 'error' => 'SSH anahtarı /etc/astera altında olmalıdır'], 422);
                }
            }
            $password = (string) ($_POST['remote_password'] ?? '');
            $encryptedPassword = $password !== ''
                ? astera_alarm_encrypt($password)
                : (string) ($settings['remote_password_encrypted'] ?? '');
            callcenter_execute(
                'UPDATE system_backup_settings SET company_name=:company_name,include_recordings=:recordings,retention_count=:retention,'
                . 'remote_enabled=:remote_enabled,remote_host=:host,remote_port=:port,remote_username=:username,'
                . 'remote_path=:remote_path,remote_auth_mode=:auth_mode,remote_password_encrypted=:password,'
                . 'remote_key_path=:key_path,schedule_enabled=:schedule_enabled,schedule_frequency=:schedule_frequency,'
                . 'schedule_time=:schedule_time,schedule_weekday=:schedule_weekday,schedule_day=:schedule_day,'
                . 'schedule_month=:schedule_month,schedule_once_at=:schedule_once_at,schedule_next_run=:schedule_next_run,'
                . 'updated_at=now() WHERE setting_id=1',
                [
                    'company_name' => $companyName,
                    'recordings' => backup_bool($_POST['include_recordings'] ?? ''), 'retention' => $retention,
                    'remote_enabled' => $remoteEnabled, 'host' => $remoteHost,
                    'port' => max(1, min(65535, $remotePort)), 'username' => $remoteUsername,
                    'remote_path' => $remotePath, 'auth_mode' => $authMode,
                    'password' => $encryptedPassword, 'key_path' => $keyPath,
                    'schedule_enabled' => $scheduleEnabled,
                    'schedule_frequency' => $scheduleFrequency,
                    'schedule_time' => $scheduleTime,
                    'schedule_weekday' => $scheduleWeekday,
                    'schedule_day' => $scheduleDay,
                    'schedule_month' => $scheduleMonth,
                    'schedule_once_at' => $scheduleOnceAt?->format(DATE_ATOM),
                    'schedule_next_run' => $scheduleNext?->format(DATE_ATOM),
                ]
            );
            json_out(['ok' => true]);

        case 'backup_remote_test':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            require_once __DIR__ . '/includes/backups.php';
            $settings = backup_settings();
            if (!backup_bool($settings['remote_enabled'] ?? false)) {
                json_out(['ok' => false, 'error' => 'Önce uzak SFTP backup ayarını etkinleştirip kaydedin'], 422);
            }
            json_out([
                'ok' => true,
                'message' => backup_remote_connection_test($settings),
            ]);

        case 'backup_import':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            require_once __DIR__ . '/includes/backups.php';
            try {
                $imported = backup_import_uploaded_archive($_FILES['backup_file'] ?? []);
            } catch (Throwable $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out([
                'ok' => true,
                'duplicate' => (bool) $imported['duplicate'],
                'backup_id' => (string) $imported['backup_id'],
                'filename' => (string) $imported['filename'],
                'checksum' => (string) $imported['checksum'],
                'message' => $imported['duplicate']
                    ? 'Bu backup checksum ile zaten kayıtlı; yeniden kopyalanmadı.'
                    : 'Backup doğrulandı ve listeye kaydedildi. Restore otomatik başlatılmadı.',
            ]);

        case 'backup_create':
        case 'backup_restore':
        case 'backup_delete':
        case 'backup_remote_upload':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            require_once __DIR__ . '/includes/backups.php';
            $jobAction = match ($action) {
                'backup_create' => 'backup',
                'backup_restore' => 'restore',
                'backup_delete' => 'delete',
                default => 'remote_upload',
            };
            $backupId = trim((string) ($_POST['backup_id'] ?? ''));
            $archiveValidation = null;
            if ($jobAction !== 'backup') {
                $archive = callcenter_rows(
                    'SELECT backup_id,local_path,remote_path,sha256_checksum '
                    . 'FROM system_backup_archives WHERE backup_id=:id',
                    ['id' => $backupId]
                )[0] ?? null;
                if (!$archive) {
                    json_out(['ok' => false, 'error' => 'Backup bulunamadı'], 404);
                }
                if ($jobAction === 'restore') {
                    $localPath = (string) ($archive['local_path'] ?? '');
                    $remotePath = (string) ($archive['remote_path'] ?? '');
                    $checksum = (string) ($archive['sha256_checksum'] ?? '');
                    if (preg_match('/^[a-f0-9]{64}$/D', $checksum) !== 1) {
                        json_out(['ok' => false, 'error' => 'Backup checksum kaydı geçersiz'], 422);
                    }
                    if ($localPath === '' || !str_starts_with($localPath, '/var/backups/astera/')
                        || preg_match('#(?:^|/)\.\.(?:/|$)#', $localPath) === 1
                        || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.tar\.gz$/D', basename($localPath)) !== 1
                        || str_contains($localPath, "\0")) {
                        json_out(['ok' => false, 'error' => 'Backup yolu güvenli değil'], 422);
                    }
                    if (!is_file($localPath) && $remotePath === '') {
                        json_out(['ok' => false, 'error' => 'Backup dosyası hiçbir depoda bulunamadı'], 422);
                    }
                    if (is_file($localPath)) {
                        try {
                            $archiveValidation = backup_validate_existing_archive($archive);
                        } catch (RuntimeException $exception) {
                            json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
                        }
                    }
                }
            }
            if ($jobAction === 'restore' && (string) ($_POST['confirmation'] ?? '') !== 'RESTORE') {
                json_out(['ok' => false, 'error' => 'Restore işlemi için RESTORE onayı gerekli'], 422);
            }
            $restoreMode = (string) ($_POST['restore_mode'] ?? 'migration');
            $restoreRecordings = backup_bool($_POST['include_recordings'] ?? '');
            if ($jobAction === 'restore' && !in_array($restoreMode, ['migration', 'exact', 'full'], true)) {
                json_out(['ok' => false, 'error' => 'Restore modu geçersiz'], 422);
            }
            if ($jobAction === 'restore' && $restoreMode === 'exact'
                && (string) ($_POST['exact_confirmation'] ?? '') !== 'EXACT RESTORE') {
                json_out(['ok' => false, 'error' => 'Birebir restore için EXACT RESTORE ek onayı gerekli'], 422);
            }
            if ($jobAction === 'restore' && $restoreMode === 'exact'
                && !backup_bool($_POST['host_exclusions_confirmed'] ?? '')) {
                json_out(['ok' => false, 'error' => 'Host-specific istisnalar için açık onay gerekli'], 422);
            }
            if ($jobAction === 'restore' && $restoreMode === 'full'
                && (string) ($_POST['full_confirmation'] ?? '') !== 'FULL RESTORE') {
                json_out(['ok' => false, 'error' => 'Tam sistem restore için FULL RESTORE ek onayı gerekli'], 422);
            }
            if ($jobAction === 'restore' && $restoreMode === 'full'
                && !backup_bool($_POST['full_system_confirmed'] ?? '')) {
                json_out(['ok' => false, 'error' => 'Full Restore host ve uygulama riski için ikinci onay gerekli'], 422);
            }
            $activeJob = callcenter_rows(
                "SELECT job_id FROM system_backup_jobs WHERE status IN ('queued','running') LIMIT 1"
            )[0] ?? null;
            if ($activeJob) {
                json_out(['ok' => false, 'error' => 'Devam eden başka bir backup/restore işi var'], 409);
            }
            if ($jobAction === 'restore' && backup_bool($_POST['validation_only'] ?? '')) {
                if (!is_array($archiveValidation)) {
                    json_out([
                        'ok' => false,
                        'error' => 'Uzak backup dry-run için önce yerel depoya indirilmelidir.',
                    ], 422);
                }
                json_out([
                    'ok' => true,
                    'validated' => true,
                    'manifest_version' => (int) ($archiveValidation['manifest_version'] ?? 0),
                    'message' => 'Backup Exact Restore için güvenli doğrulamadan geçti; iş oluşturulmadı.',
                ]);
            }
            $job = callcenter_rows(
                'INSERT INTO system_backup_jobs '
                . '(action,backup_id,requested_by,restore_mode,include_recordings) '
                . 'VALUES (:action,:backup,:actor,:restore_mode,:include_recordings) RETURNING job_id',
                [
                    'action' => $jobAction,
                    'backup' => $jobAction === 'backup' ? null : $backupId,
                    'actor' => substr((string) ($_SESSION['user'] ?? 'admin'), 0, 120),
                    'restore_mode' => $jobAction === 'restore' ? $restoreMode : 'migration',
                    'include_recordings' => $jobAction === 'restore' && $restoreRecordings,
                ]
            )[0] ?? [];
            json_out(['ok' => true, 'job_id' => (int) ($job['job_id'] ?? 0)]);

        case 'status':
            $statusDeptId = current_dept_id();
            $pendingCount = store_pending_count();
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $status = pbx_status($statusDeptId);
            $status['pending_count'] = $pendingCount;
            json_out(['ok' => true, 'status' => $status]);

        case 'dept_select':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Firma değiştirilemez']);
            }
            $id = ast_sanitize_id((string) ($_POST['dept'] ?? '*')) ?: '*';
            if ($id !== '*' && !dept_by_id($id)) {
                json_out(['ok' => false, 'error' => 'Firma yok']);
            }
            $_SESSION['dept'] = $id;
            remember_dept_selection($id);
            json_out(['ok' => true]);

        case 'url_trigger_save':
            $dept = require_dept_id();
            $template = trim((string) ($_POST['url_template'] ?? ''));
            if ($template === '' || strlen($template) > 2048 || !url_trigger_valid_template($template)) {
                json_out(['ok' => false, 'error' => 'Geçerli bir HTTP/HTTPS URL şablonu girin'], 422);
            }
            $trigger = (string) ($_POST['trigger'] ?? 'ring');
            if (!in_array($trigger, ['ring', 'answer', 'both'], true)) {
                $trigger = 'ring';
            }
            $mode = (string) ($_POST['mode'] ?? 'both');
            if (!in_array($mode, ['server', 'browser', 'both'], true)) {
                $mode = 'both';
            }
            $numberFormat = (string) ($_POST['number_format'] ?? 'digits');
            if (!in_array($numberFormat, ['raw', 'digits', 'e164_tr'], true)) {
                $numberFormat = 'digits';
            }
            store_upsert('url_triggers', [
                'id' => 'url-' . $dept,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? 'CRM')) ?: 'CRM',
                'url_template' => $template,
                'trigger' => $trigger,
                'mode' => $mode,
                'number_format' => $numberFormat,
                'min_digits' => max(1, min(32, (int) ($_POST['min_digits'] ?? 7))),
                'enabled' => !empty($_POST['enabled']),
                'updated_at' => date(DATE_ATOM),
                'updated_by' => store_actor(),
            ], 'id');
            json_out(['ok' => true]);

        case 'url_trigger_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('url_triggers', 'id', $id);
            if ($row) {
                assert_row_scope($row);
                store_delete('url_triggers', 'id', $id);
            }
            json_out(['ok' => true]);

        case 'url_trigger_test':
            $dept = require_dept_id();
            $template = trim((string) ($_POST['url_template'] ?? ''));
            if (!url_trigger_valid_template($template)) {
                json_out(['ok' => false, 'error' => 'Geçerli bir HTTP/HTTPS URL şablonu girin'], 422);
            }
            $config = [
                'dept' => $dept,
                'url_template' => $template,
                'number_format' => (string) ($_POST['number_format'] ?? 'digits'),
            ];
            $url = url_trigger_build_url(
                $config,
                trim((string) ($_POST['test_number'] ?? '905551112233')),
                '1001',
                'test'
            );
            $result = url_trigger_request($url);
            json_out([
                'ok' => !empty($result['ok']),
                'code' => (int) ($result['code'] ?? 0),
                'url' => $url,
                'error' => $result['error'] ?? null,
            ], !empty($result['ok']) ? 200 : 422);

        case 'crm_customer_save':
            $dept = require_dept_id();
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $existing = $id !== '' ? crm_customer_find_db($id) : null;
            if ($existing) {
                assert_row_scope($existing);
                if ((string) ($existing['dept'] ?? '') !== $dept) {
                    json_out(['ok' => false, 'error' => 'Müşteri başka bir firmaya ait'], 403);
                }
            }
            $company = substr(trim((string) ($_POST['company'] ?? '')), 0, 160);
            $phoneRaw = substr(trim((string) ($_POST['phone'] ?? '')), 0, 32);
            $phoneAltRaw = substr(trim((string) ($_POST['phone_alt'] ?? '')), 0, 32);
            $phone = crm_normalize_phone($phoneRaw);
            $phoneAlt = crm_normalize_phone($phoneAltRaw);
            if ($company === '') {
                json_out(['ok' => false, 'error' => 'Firma / müşteri adı zorunlu'], 422);
            }
            if (strlen($phone) < 7 || strlen($phone) > 15) {
                json_out(['ok' => false, 'error' => 'Geçerli bir telefon numarası girin'], 422);
            }
            if ($phoneAlt !== '' && (strlen($phoneAlt) < 7 || strlen($phoneAlt) > 15)) {
                json_out(['ok' => false, 'error' => 'İkinci telefon numarası geçersiz'], 422);
            }
            foreach (array_filter([$phone, $phoneAlt]) as $candidatePhone) {
                $customer = crm_customer_by_phone_db($dept, $candidatePhone);
                if (!$customer || (string) ($customer['id'] ?? '') === $id) {
                    continue;
                }
                json_out(['ok' => false, 'error' => 'Bu telefon numarası başka bir müşteri kartında kayıtlı'], 422);
            }
            $email = substr(trim((string) ($_POST['email'] ?? '')), 0, 180);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                json_out(['ok' => false, 'error' => 'E-posta adresi geçersiz'], 422);
            }
            if ($id === '') {
                $id = $dept . '-crm-' . bin2hex(random_bytes(6));
            }
            $savedCustomer = [
                'id' => $id,
                'dept' => $dept,
                'company' => $company,
                'contact' => substr(trim((string) ($_POST['contact'] ?? '')), 0, 160),
                'phone' => $phoneRaw,
                'phone_alt' => $phoneAltRaw,
                'email' => $email,
                'address' => substr(trim((string) ($_POST['address'] ?? '')), 0, 500),
                'notes' => substr(trim((string) ($_POST['notes'] ?? '')), 0, 3000),
                'created_at' => (string) ($existing['created_at'] ?? date(DATE_ATOM)),
                'updated_at' => date(DATE_ATOM),
                'updated_by' => store_actor(),
            ];
            crm_customer_save_db($savedCustomer);
            crm_sync_customer_caller_id_cache($existing, $savedCustomer);
            json_out(['ok' => true, 'id' => $id]);

        case 'crm_customer_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $customer = crm_customer_find_db($id);
            if ($customer) {
                assert_row_scope($customer);
                crm_customer_delete_db($id, (string) ($customer['dept'] ?? ''));
                crm_sync_customer_caller_id_cache($customer, null);
            }
            json_out(['ok' => true]);

        case 'crm_call_note_save':
            $customerId = ast_sanitize_id((string) ($_POST['customer_id'] ?? ''));
            $customer = crm_customer_find_db($customerId);
            if (!$customer) {
                json_out(['ok' => false, 'error' => 'Müşteri kartı bulunamadı'], 404);
            }
            assert_row_scope($customer);
            $dept = (string) ($customer['dept'] ?? '');
            $callKey = substr(trim((string) ($_POST['call_key'] ?? '')), 0, 255);
            if ($callKey === '') {
                json_out(['ok' => false, 'error' => 'Görüşme kimliği eksik'], 422);
            }
            $note = substr(trim((string) ($_POST['note'] ?? '')), 0, 3000);
            $noteId = crm_call_note_id($dept, $callKey);
            if ($note === '') {
                crm_call_note_delete_db($noteId, $dept);
                json_out(['ok' => true]);
            }
            crm_call_note_save_db([
                'id' => $noteId,
                'dept' => $dept,
                'customer_id' => $customerId,
                'call_key' => $callKey,
                'note' => $note,
                'updated_at' => date(DATE_ATOM),
                'updated_by' => store_actor(),
            ]);
            json_out(['ok' => true]);

        case 'feature_codes_save':
            $dept = require_dept_id();
            require_once __DIR__ . '/includes/feature_codes.php';
            $decodedSettings = json_decode((string) ($_POST['settings_json'] ?? ''), true);
            if (!is_array($decodedSettings)) {
                json_out(['ok' => false, 'error' => 'Özellik kodu ayarları okunamadı'], 422);
            }
            $definitions = feature_code_definitions();
            $candidate = [];
            foreach ($definitions as $key => $definition) {
                $submitted = $decodedSettings[$key] ?? null;
                if (!is_array($submitted)) {
                    json_out(['ok' => false, 'error' => (string) $definition['label'] . ' ayarı eksik'], 422);
                }
                $codeValue = trim((string) ($submitted['code'] ?? ''));
                if (preg_match('/^[*#0-9]{1,16}$/D', $codeValue) !== 1) {
                    json_out([
                        'ok' => false,
                        'error' => (string) $definition['label'] . ': kod yalnızca 0-9, * ve # içerebilir (en fazla 16 karakter)',
                    ], 422);
                }
                $enabledValue = filter_var($submitted['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $candidate[$key] = [
                    'code' => $codeValue,
                    'enabled' => $enabledValue,
                    'label' => (string) $definition['label'],
                ];
            }
            $conflicts = feature_code_settings_conflicts($dept, $candidate);
            if ($conflicts) {
                json_out([
                    'ok' => false,
                    'error' => 'Kod çakışması: ' . implode(' · ', $conflicts),
                    'conflicts' => $conflicts,
                ], 409);
            }
            $statements = [[
                'DELETE FROM feature_code_settings WHERE dept_id=:dept',
                ['dept' => $dept],
            ]];
            foreach ($candidate as $key => $setting) {
                $statements[] = [
                    'INSERT INTO feature_code_settings (dept_id,feature_key,code,enabled) '
                    . 'VALUES (:dept,:feature_key,:code,:enabled)',
                    [
                        'dept' => $dept,
                        'feature_key' => $key,
                        'code' => $setting['code'],
                        'enabled' => $setting['enabled'],
                    ],
                ];
            }
            callcenter_execute_batch($statements);
            $applyResult = apply_to_pbx(true, ['feature_codes_save']);
            callcenter_audit_write([
                'dept_id' => $dept,
                'username' => substr((string) ($_SESSION['username'] ?? $_SESSION['user'] ?? 'santral-admin'), 0, 160),
            ], 'update', 'ozellik_kodlari', 'Özellik kodları güncellendi ve santrala uygulandı', '', 'pbx');
            json_out(array_merge([
                'ok' => true,
                'message' => 'Özellik kodları kaydedildi ve santrala uygulandı.',
            ], $applyResult));

        case 'feature_takeover_save':
            $dept = require_dept_id();
            require_once __DIR__ . '/includes/feature_codes.php';
            $enabled = in_array(
                strtolower((string) ($_POST['enabled'] ?? '')),
                ['1', 'true', 'yes', 'on'],
                true
            );
            $activationPrefix = trim((string) ($_POST['activation_prefix'] ?? '*88'));
            $cancelCode = trim((string) ($_POST['cancel_code'] ?? '*89'));
            if (preg_match('/^\*[0-9]{2,6}$/D', $activationPrefix) !== 1
                || preg_match('/^\*[0-9]{2,6}$/D', $cancelCode) !== 1) {
                json_out(['ok' => false, 'error' => 'Kodlar * ile başlamalı ve ardından 2-6 rakam gelmelidir'], 422);
            }
            if ($activationPrefix === $cancelCode) {
                json_out(['ok' => false, 'error' => 'Devralma ve iptal kodları aynı olamaz'], 422);
            }
            $conflicts = feature_takeover_conflicts($dept, $activationPrefix, $cancelCode);
            if ($enabled && $conflicts) {
                json_out([
                    'ok' => false,
                    'error' => 'Kod çakışması: ' . implode(' · ', $conflicts),
                    'conflicts' => $conflicts,
                ], 409);
            }
            $currentTakeover = feature_takeover_settings($dept);
            $takeoverChanged = feature_takeover_bool($currentTakeover['enabled'] ?? false) !== $enabled
                || (string) ($currentTakeover['activation_prefix'] ?? '') !== $activationPrefix
                || (string) ($currentTakeover['cancel_code'] ?? '') !== $cancelCode;
            if ($takeoverChanged) {
                callcenter_execute(
                    'INSERT INTO feature_takeover_settings '
                    . '(dept_id,enabled,activation_prefix,cancel_code) '
                    . 'VALUES (:dept,:enabled,:activation,:cancel) '
                    . 'ON CONFLICT (dept_id) DO UPDATE SET enabled=EXCLUDED.enabled,'
                    . 'activation_prefix=EXCLUDED.activation_prefix,cancel_code=EXCLUDED.cancel_code,updated_at=now()',
                    [
                        'dept' => $dept,
                        'enabled' => $enabled,
                        'activation' => $activationPrefix,
                        'cancel' => $cancelCode,
                    ]
                );
                store_request_mark_changed('feature_takeover_settings');
            }
            $applyResult = apply_to_pbx();
            if ($takeoverChanged) {
                pbx_cli('database deltree TAKEOVER ' . dept_code_of($dept));
                callcenter_audit_write([
                    'dept_id' => $dept,
                    'username' => substr((string) ($_SESSION['username'] ?? $_SESSION['user'] ?? 'santral-admin'), 0, 160),
                ], 'update', 'ozellik_kodlari', 'Dahili devralma kodları güncellendi', '', 'pbx');
            }
            json_out(array_merge([
                'ok' => true,
                'message' => $enabled
                    ? 'Dahili devralma etkinleştirildi.'
                    : 'Dahili devralma kapatıldı.',
            ], $applyResult));

        case 'department_save':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi']);
            }
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            if ($id === '*') {
                json_out(['ok' => false, 'error' => 'Geçersiz firma kodu'], 422);
            }
            $existing = $id !== '' ? dept_by_id($id) : null;
            if ($id !== '' && !$existing) {
                json_out(['ok' => false, 'error' => 'Düzenlenecek firma bulunamadı'], 404);
            }
            $isCreating = $existing === null;
            $panelPass = (string) ($_POST['panel_pass'] ?? '');
            if ($panelPass === '' && $existing) {
                $panelPass = (string) ($existing['panel_pass'] ?? '');
            }
            $panelUser = trim((string) ($_POST['panel_user'] ?? ''));
            $submittedPanelPass = (string) ($_POST['panel_pass'] ?? '');
            if ($submittedPanelPass !== '' && strlen($submittedPanelPass) < 8) {
                json_out(['ok' => false, 'error' => 'Firma paneli parolası en az 8 karakter olmalıdır'], 422);
            }
            if ($panelUser !== '' && $panelPass === '') {
                json_out(['ok' => false, 'error' => 'Firma paneli kullanıcısı için parola zorunludur'], 422);
            }
            $supervisorPassword = (string) ($_POST['supervisor_password'] ?? '');
            if ($supervisorPassword !== '' && (
                strlen($supervisorPassword) < 8 || strlen($supervisorPassword) > 256
            )) {
                json_out([
                    'ok' => false,
                    'error' => 'Supervisor parolası 8-256 karakter arasında olmalıdır',
                ], 422);
            }
            $extensionLimit = max(0, min(100000, (int) ($_POST['extension_limit'] ?? 0)));
            $subscriberLicenseLimit = license_limit('subscribers.extensions', null);
            if ($subscriberLicenseLimit !== null) {
                $extensionLimit = $extensionLimit > 0
                    ? min($extensionLimit, $subscriberLicenseLimit)
                    : $subscriberLicenseLimit;
            }
            $extensionCount = $isCreating ? 0 : department_extension_count($id);
            if ($extensionLimit > 0 && $extensionLimit < $extensionCount) {
                json_out([
                    'ok' => false,
                    'error' => "Abone limiti mevcut {$extensionCount} aboneden düşük olamaz.",
                ], 422);
            }
            $department = [
                'name' => trim((string) ($_POST['name'] ?? $id)),
                'record' => !empty($_POST['record']),
                'cid' => trim((string) ($_POST['cid'] ?? '')),
                'panel_user' => $panelUser,
                'panel_pass' => $panelPass,
                'extension_limit' => $extensionLimit,
            ];
            if ($isCreating) {
                $department = department_create_with_auto_code($department);
                $id = (string) $department['id'];
                department_provision_custom_extension_file($id);
            } else {
                $department['id'] = $id;
                $department['code'] = (string) ($existing['code'] ?? $id);
                store_upsert('departments', $department, 'id');
            }
            crm_ensure_tenant($id);
            if ($supervisorPassword !== '') {
                require_once __DIR__ . '/includes/callcenter.php';
                $supervisorHash = password_hash($supervisorPassword, PASSWORD_DEFAULT);
                if (!is_string($supervisorHash)) {
                    throw new RuntimeException('Supervisor parolası güvenli biçimde hazırlanamadı');
                }
                callcenter_execute(
                    "INSERT INTO callcenter_supervisor_users "
                    . "(dept_id,username,display_name,password_hash,role,active,"
                    . "can_choose_tenant,must_change_password) "
                    . "VALUES (:dept,'admin','Firma Yöneticisi',:hash,'admin',TRUE,FALSE,FALSE) "
                    . "ON CONFLICT (dept_id,username) DO UPDATE SET "
                    . "password_hash=EXCLUDED.password_hash,active=TRUE,"
                    . "must_change_password=FALSE,updated_at=now()",
                    ['dept' => $id, 'hash' => $supervisorHash]
                );
                callcenter_audit_write(
                    [
                        'dept_id' => $id,
                        'username' => (string) ($_SESSION['user'] ?? 'santral-admin'),
                    ],
                    'update',
                    'supervisor_password',
                    'Supervisor yönetici parolası santral panelinden değiştirildi',
                    '',
                    'auth',
                    '/index.php?p=departments'
                );
            }
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'department_delete':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi']);
            }
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            if ($id === 'genel') {
                json_out(['ok' => false, 'error' => 'Varsayılan firma silinemez']);
            }
            foreach (store_read('extensions') as $row) {
                if ((string) ($row['dept'] ?? '') === $id) {
                    json_out(['ok' => false, 'error' => 'Önce bu firmanın abonelerini silin']);
                }
            }
            store_delete('departments', 'id', $id);
            crm_tenant_delete_db($id);
            foreach (tenant_store_names() as $name) {
                $rows = array_values(array_filter(store_read($name), static fn($r) => (string) ($r['dept'] ?? '') !== $id));
                store_write($name, $rows);
            }
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'extension_export':
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            $exportRows = scoped('extensions');
            $exportInboundRows = scoped('inbound');
            foreach ($exportRows as &$exportRow) {
                unset($exportRow['vm_pin']);
                $exportRow['did'] = extension_managed_did(
                    $exportInboundRows,
                    (string) ($exportRow['dept'] ?? ''),
                    (string) ($exportRow['exten'] ?? '')
                );
                $fallbackType = dest_allowed((string) ($exportRow['fallback_type'] ?? 'hangup'));
                $exportRow['fallback_type'] = $fallbackType;
                $exportRow['fallback_export_dest'] = dest_export_value(
                    (string) ($exportRow['dept'] ?? ''),
                    $fallbackType,
                    (string) ($exportRow['fallback_dest'] ?? '')
                );
                if (strtolower((string) ($exportRow['technology'] ?? 'pjsip')) !== 'pjsip') {
                    $exportRow['password'] = '';
                }
                $exportRow['outbound_enabled'] = extension_effective_outbound_enabled($exportRow);
                $exportRow['pickup_groups'] = extension_pickup_groups($exportRow['pickup_groups'] ?? [1]);
            }
            unset($exportRow);
            json_out(['ok' => true, 'extensions' => $exportRows]);

        case 'extension_secret':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('extensions', 'id', $id);
            if (!$row) {
                json_out(['ok' => false, 'error' => 'Abone bulunamadı'], 404);
            }
            assert_row_scope($row);
            if (strtolower((string) ($row['technology'] ?? 'pjsip')) !== 'pjsip') {
                json_out(['ok' => false, 'error' => 'Bu abone türünde SIP şifresi bulunmaz'], 422);
            }
            $password = (string) ($row['password'] ?? '');
            if ($password === '') {
                json_out(['ok' => false, 'error' => 'Bu abone için SIP şifresi bulunamadı'], 404);
            }
            json_out(['ok' => true, 'password' => $password]);

        case 'extension_save':
            $dept = require_dept_id();
            $exten = preg_replace('/\D/', '', (string) ($_POST['exten'] ?? '')) ?? '';
            if (strlen($exten) < 2 || strlen($exten) > 8) {
                json_out(['ok' => false, 'error' => 'Dahili 2-8 haneli olmalı']);
            }
            $id = ext_id($dept, $exten);
            $old = find_by('extensions', 'id', $id);
            $technology = strtolower((string) ($_POST['technology'] ?? ($old['technology'] ?? 'pjsip')));
            if (!in_array($technology, ['pjsip', 'dahdi', 'custom'], true)) {
                json_out(['ok' => false, 'error' => 'Geçersiz abone bağlantı türü'], 422);
            }
            $isPjsip = $technology === 'pjsip';
            $isDahdi = $technology === 'dahdi';
            $password = trim((string) ($_POST['password'] ?? ''));
            if ($password === '' && $old) {
                $password = (string) ($old['password'] ?? '');
            }
            if ($isPjsip && strlen($password) < 8) {
                json_out(['ok' => false, 'error' => 'Abone parolası en az 8 karakter olmalıdır'], 422);
            }
            if (!$isPjsip) {
                $password = '';
            }
            if (!$old) {
                assert_extension_capacity($dept);
            }
            $sip = '';
            $auth = '';
            if ($isPjsip) {
                $wantSip = ast_sanitize_id((string) ($_POST['sipuser'] ?? ''));
                if ($wantSip === '') {
                    $wantSip = (string) ($old['sipuser'] ?? $exten);
                }
                $sip = pick_sip_user($dept, $exten, $wantSip);
                $other = find_sip_user($sip);
                if ($other && ((string) ($other['id'] ?? '') !== $id) && sip_user($other) === $sip) {
                    json_out(['ok' => false, 'error' => 'Bu SIP kullanıcı adı başka abonede kayıtlı: ' . $sip]);
                }
                $auth = ast_sanitize_id((string) ($_POST['authuser'] ?? ''));
                if ($auth === '') {
                    $auth = ast_sanitize_id((string) ($old['authuser'] ?? $sip));
                }
                if ($auth === '') {
                    $auth = $sip;
                }
            }
            $codecs = $_POST['codecs'] ?? ['alaw', 'ulaw'];
            if (!is_array($codecs)) {
                $codecs = [$codecs];
            }
            $recordFormat = strtolower((string) ($_POST['record_format'] ?? 'wav'));
            if (!in_array($recordFormat, ['wav', 'gsm', 'ulaw'], true)) {
                $recordFormat = 'wav';
            }
            $deptRow = dept_by_id($dept) ?? [];
            $recordingPolicies = extension_recording_policies_from_post(
                $_POST,
                is_array($old) ? $old : null,
                $deptRow
            );
            $recordEnabled = extension_recording_legacy_record(
                $recordingPolicies,
                is_array($old) ? $old : null,
                $deptRow
            );
            $defaultFallback = extension_default_fallback($dept);
            $fallbackType = dest_allowed((string) ($_POST['fallback_type'] ?? $defaultFallback['type']));
            $fallbackDest = ast_sanitize_id((string) ($_POST['fallback_dest'] ?? $defaultFallback['dest']));
            if ($fallbackType !== 'hangup' && $fallbackDest === '') {
                json_out(['ok' => false, 'error' => 'Cevaplanmama/meşgul yönlendirme hedefi zorunlu']);
            }
            if ($fallbackType !== 'hangup' && !dest_belongs_to_dept($dept, $fallbackType, $fallbackDest)) {
                json_out(['ok' => false, 'error' => 'Yönlendirme hedefi bu firmaya ait değil']);
            }
            $crmTrigger = (string) ($_POST['crm_trigger'] ?? ($old['crm_trigger'] ?? 'disabled'));
            if (!in_array($crmTrigger, ['inherit', 'enabled', 'disabled'], true)) {
                $crmTrigger = 'disabled';
            }
            $dahdiGroup = null;
            $dahdiDial = '';
            $customDial = '';
            if ($isDahdi) {
                $rawDahdiDial = trim((string) ($_POST['dahdi_dial'] ?? ''));
                $compoundDahdi = [];
                $hasCompoundDahdi = preg_match(
                    '~^(?:DAHDI/)?g([0-9]{1,2})/([0-9]{1,20})$~iD',
                    $rawDahdiDial,
                    $compoundDahdi
                ) === 1;
                $submittedGroup = filter_var(
                    $hasCompoundDahdi ? $compoundDahdi[1] : ($_POST['dahdi_group'] ?? null),
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 0, 'max_range' => 63]]
                );
                if ($submittedGroup === false) {
                    json_out(['ok' => false, 'error' => 'DAHDI grubu 0-63 arasında olmalıdır'], 422);
                }
                $dahdiGroup = (int) $submittedGroup;
                $dahdiDial = $hasCompoundDahdi ? $compoundDahdi[2] : $rawDahdiDial;
                if ($dahdiDial === '') {
                    $dahdiDial = $exten;
                }
                if (preg_match('/^[0-9]{1,20}$/D', $dahdiDial) !== 1) {
                    json_out([
                        'ok' => false,
                        'error' => 'DAHDI hedefi numara veya g3/201 biçiminde olmalıdır',
                    ], 422);
                }
                $phoneModes = ['dahdi'];
            } elseif ($technology === 'custom') {
                $customDial = trim((string) ($_POST['custom_dial'] ?? ''));
                if (
                    strlen($customDial) > 160
                    || preg_match('~^[A-Za-z][A-Za-z0-9_]*/[A-Za-z0-9_+*#@.:\-/]+$~D', $customDial) !== 1
                ) {
                    json_out([
                        'ok' => false,
                        'error' => 'Özel kanal geçersiz. Örnek: local/110@from-alcatel',
                    ], 422);
                }
                $phoneModes = ['custom'];
            } else {
                $phoneModes = $_POST['phone_modes'] ?? [];
                if (!is_array($phoneModes)) {
                    $phoneModes = [$phoneModes];
                }
                $phoneModes = array_values(array_unique(array_intersect(
                    ['webrtc', 'softphone', 'desk_phone'],
                    array_map('strval', $phoneModes)
                )));
                if (count($phoneModes) !== 1) {
                    json_out(['ok' => false, 'error' => 'Abone için bir telefon türü seçin']);
                }
            }
            $webrtcEnabled = $isPjsip && $phoneModes[0] === 'webrtc';
            $deptOutboundRouteIds = [];
            foreach (store_read('outbound') as $route) {
                if ((string) ($route['dept'] ?? '') === $dept) {
                    $routeId = ast_sanitize_id((string) ($route['id'] ?? ''));
                    if ($routeId !== '') {
                        $deptOutboundRouteIds[$routeId] = true;
                    }
                }
            }
            if (!empty($_POST['outbound_routes_present'])) {
                $submittedOutboundRoutes = $_POST['outbound_routes'] ?? [];
                if (!is_array($submittedOutboundRoutes)) {
                    $submittedOutboundRoutes = [$submittedOutboundRoutes];
                }
                $allowedOutboundRoutes = array_values(array_unique(array_filter(array_map(
                    static fn($routeId): string => ast_sanitize_id((string) $routeId),
                    $submittedOutboundRoutes
                ))));
                foreach ($allowedOutboundRoutes as $routeId) {
                    if (!isset($deptOutboundRouteIds[$routeId])) {
                        json_out(['ok' => false, 'error' => 'Seçilen giden arama çıkışı bu firmaya ait değil'], 422);
                    }
                }
            } elseif (is_array($old['outbound_routes'] ?? null)) {
                $allowedOutboundRoutes = array_values(array_filter(
                    array_map(
                        static fn($routeId): string => ast_sanitize_id((string) $routeId),
                        $old['outbound_routes']
                    ),
                    static fn(string $routeId): bool => isset($deptOutboundRouteIds[$routeId])
                ));
            } else {
                $legacyOutboundEnabled = !is_array($old)
                    || !array_key_exists('outbound_enabled', $old)
                    || !empty($old['outbound_enabled']);
                $allowedOutboundRoutes = $legacyOutboundEnabled
                    ? array_keys($deptOutboundRouteIds)
                    : [];
            }
            $outboundEnabled = $allowedOutboundRoutes !== [];
            $vmPin = trim((string) ($_POST['vm_pin'] ?? ''));
            if ($vmPin === '') {
                $vmPin = (string) random_int(100000, 999999);
            } elseif (preg_match('/^\d{4,10}$/D', $vmPin) !== 1) {
                json_out(['ok' => false, 'error' => 'PIN yalnızca 4-10 rakamdan oluşmalıdır'], 422);
            }
            try {
                $pickupGroups = extension_pickup_groups(
                    $_POST['pickup_groups'] ?? ($old['pickup_groups'] ?? [1]),
                    true
                );
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            $privacyFlag = static function (string $field, bool $fallback): bool {
                if (!array_key_exists($field, $_POST)) {
                    return $fallback;
                }
                if (is_array($_POST[$field])) {
                    json_out(['ok' => false, 'error' => 'Geçersiz gizlilik ayarı'], 422);
                }
                $value = strtolower(trim((string) $_POST[$field]));
                if (!in_array($value, ['', '0', '1', 'false', 'true'], true)) {
                    json_out(['ok' => false, 'error' => 'Geçersiz gizlilik ayarı'], 422);
                }
                return in_array($value, ['1', 'true'], true);
            };
            $maskIncomingNumber = $privacyFlag(
                'mask_incoming_number',
                !empty($old['mask_incoming_number'])
            );
            $maskOutgoingNumber = $privacyFlag(
                'mask_outgoing_number',
                !empty($old['mask_outgoing_number'])
            );
            $showShortNumbers = $privacyFlag(
                'show_short_numbers',
                !is_array($old)
                    || !array_key_exists('show_short_numbers', $old)
                    || !empty($old['show_short_numbers'])
            );
            $extensionName = trim((string) ($_POST['name'] ?? $exten));
            $updatedInboundRows = null;
            if (array_key_exists('did', $_POST)) {
                try {
                    $updatedInboundRows = extension_sync_managed_did_rows(
                        store_read('inbound'),
                        $dept,
                        $exten,
                        (string) $_POST['did'],
                        $extensionName
                    );
                } catch (InvalidArgumentException $exception) {
                    json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
                }
            }
            store_upsert('extensions', [
                'id' => $id,
                'dept' => $dept,
                'exten' => $exten,
                'technology' => $technology,
                'sipuser' => $sip,
                'authuser' => $auth,
                'dahdi_group' => $dahdiGroup,
                'dahdi_dial' => $dahdiDial,
                'custom_dial' => $customDial,
                'name' => $extensionName,
                'password' => $password,
                'max_contacts' => max(1, (int) ($_POST['max_contacts'] ?? 1)),
                'codecs' => array_values($codecs),
                'callerid' => trim((string) ($_POST['name'] ?? $exten)),
                'vm_enabled' => !empty($_POST['vm_enabled']),
                'vm_pin' => $vmPin,
                'vm_email' => trim((string) ($_POST['vm_email'] ?? '')),
                'cid_num' => trim((string) ($_POST['cid_num'] ?? '')),
                'record' => $recordEnabled,
                'record_format' => $recordFormat,
                'record_inbound_external' => $recordingPolicies['record_inbound_external'],
                'record_outbound_external' => $recordingPolicies['record_outbound_external'],
                'record_inbound_internal' => $recordingPolicies['record_inbound_internal'],
                'record_outbound_internal' => $recordingPolicies['record_outbound_internal'],
                'record_on_demand' => $recordingPolicies['record_on_demand'],
                'record_priority' => $recordingPolicies['record_priority'],
                'ringtime' => max(8, (int) ($_POST['ringtime'] ?? 30)),
                'followme' => trim((string) ($_POST['followme'] ?? '')),
                'fallback_type' => $fallbackType,
                'fallback_dest' => $fallbackDest,
                'dtmf' => in_array((string) ($_POST['dtmf'] ?? 'rfc4733'), ['rfc4733', 'inband', 'info'], true) ? (string) $_POST['dtmf'] : 'rfc4733',
                'language' => ast_sanitize_id((string) ($_POST['language'] ?? 'tr')) ?: 'tr',
                'transport' => ($_POST['transport'] ?? 'udp') === 'tcp' ? 'tcp' : 'udp',
                'qualify' => max(0, (int) ($_POST['qualify'] ?? 60)),
                'webrtc' => $webrtcEnabled,
                'phone_modes' => $phoneModes,
                'crm_trigger' => $crmTrigger,
                'outbound_enabled' => $outboundEnabled,
                'outbound_routes' => $allowedOutboundRoutes,
                'pickup_groups' => $pickupGroups,
                'mask_incoming_number' => $maskIncomingNumber,
                'mask_outgoing_number' => $maskOutgoingNumber,
                'show_short_numbers' => $showShortNumbers,
            ], 'id');
            if ($updatedInboundRows !== null) {
                store_write('inbound', $updatedInboundRows);
            }
            $applyResult = apply_to_pbx();
            if (!$old) {
                require_once __DIR__ . '/includes/alarms.php';
                astera_alarm_emit_event(
                    $dept,
                    'extension_added',
                    'Yeni abone eklendi: ' . $exten,
                    'Ad: ' . ($extensionName !== '' ? $extensionName : $exten)
                        . "\nBağlantı türü: " . strtoupper($technology)
                );
            }
            json_out(array_merge(['ok' => true, 'sipuser' => $sip], $applyResult));

        case 'extension_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('extensions', 'id', $id);
            if (!$row) {
                json_out(['ok' => false, 'error' => 'Abone yok']);
            }
            assert_row_scope($row);
            store_delete('extensions', 'id', $id);
            store_write('inbound', extension_sync_managed_did_rows(
                store_read('inbound'),
                (string) ($row['dept'] ?? ''),
                (string) ($row['exten'] ?? ''),
                ''
            ));
            $_POST['dept'] = (string) ($row['dept'] ?? '');
            $_POST['exten'] = (string) ($row['exten'] ?? '');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'extension_bulk_delete':
            $ids = $_POST['ids'] ?? [];
            if (!is_array($ids)) {
                $ids = [$ids];
            }
            $ids = array_values(array_unique(array_filter(array_map(
                static fn($id) => ast_sanitize_id((string) $id),
                $ids
            ))));
            if (!$ids) {
                json_out(['ok' => false, 'error' => 'Silinecek abone seçilmedi']);
            }
            if (count($ids) > 5000) {
                json_out(['ok' => false, 'error' => 'Tek işlemde en fazla 5000 abone silinebilir']);
            }
            $idIndex = array_fill_keys($ids, true);
            $rows = store_read('extensions');
            $deleted = 0;
            foreach ($rows as $row) {
                if (!isset($idIndex[(string) ($row['id'] ?? '')])) {
                    continue;
                }
                assert_row_scope($row);
                $deleted++;
            }
            if ($deleted === 0) {
                json_out(['ok' => false, 'error' => 'Seçilen aboneler bulunamadı']);
            }
            $rows = array_values(array_filter(
                $rows,
                static fn($row) => !isset($idIndex[(string) ($row['id'] ?? '')])
            ));
            store_write('extensions', $rows);
            $inboundRows = array_values(array_filter(
                store_read('inbound'),
                static fn(array $route): bool => (string) ($route['managed_by'] ?? '') !== 'extension_did'
                    || !isset($idIndex[(string) ($route['managed_extension_id'] ?? '')])
            ));
            store_write('inbound', $inboundRows);
            json_out(array_merge(['ok' => true, 'deleted' => $deleted], apply_to_pbx()));

        case 'extension_bulk_update_features':
            $targetIds = $_POST['target_ids'] ?? [];
            $features = $_POST['features'] ?? [];
            $targetIds = is_array($targetIds) ? $targetIds : [$targetIds];
            $features = is_array($features) ? $features : [$features];
            $targetIds = array_values(array_unique(array_filter(array_map(
                static fn($value): string => ast_sanitize_id((string) $value),
                $targetIds
            ))));
            $features = array_values(array_unique(array_intersect(
                ['outbound', 'recording', 'voicemail', 'routing', 'phone', 'sip', 'crm'],
                array_map('strval', $features)
            )));
            if (!$targetIds) {
                json_out(['ok' => false, 'error' => 'Düzenlenecek en az bir abone seçin'], 422);
            }
            if (!$features) {
                json_out(['ok' => false, 'error' => 'Uygulanacak en az bir özellik seçin'], 422);
            }
            if (count($targetIds) > 5000) {
                json_out(['ok' => false, 'error' => 'Tek işlemde en fazla 5000 abone düzenlenebilir'], 422);
            }
            $targetIndex = array_fill_keys($targetIds, true);
            $rows = store_read('extensions');
            $targetDept = null;
            $matched = 0;
            foreach ($rows as $row) {
                if (!isset($targetIndex[(string) ($row['id'] ?? '')])) {
                    continue;
                }
                assert_row_scope($row);
                $rowDept = (string) ($row['dept'] ?? '');
                if ($targetDept !== null && $rowDept !== $targetDept) {
                    json_out(['ok' => false, 'error' => 'Toplu düzenleme yalnızca aynı firmadaki abonelere uygulanabilir'], 422);
                }
                $targetDept = $rowDept;
                $matched++;
            }
            if ($matched !== count($targetIds) || $targetDept === null) {
                json_out(['ok' => false, 'error' => 'Seçilen abonelerden biri bulunamadı'], 404);
            }

            $updates = [];
            if (in_array('outbound', $features, true)) {
                $routeIds = $_POST['outbound_routes'] ?? [];
                $routeIds = is_array($routeIds) ? $routeIds : [$routeIds];
                $routeIds = array_values(array_unique(array_filter(array_map(
                    static fn($value): string => ast_sanitize_id((string) $value),
                    $routeIds
                ))));
                $allowedRouteIds = [];
                foreach (store_read('outbound') as $route) {
                    if ((string) ($route['dept'] ?? '') === $targetDept) {
                        $allowedRouteIds[(string) ($route['id'] ?? '')] = true;
                    }
                }
                foreach ($routeIds as $routeId) {
                    if (!isset($allowedRouteIds[$routeId])) {
                        json_out(['ok' => false, 'error' => 'Seçilen giden arama çıkışı firmaya ait değil'], 422);
                    }
                }
                $updates['outbound_routes'] = $routeIds;
                $updates['outbound_enabled'] = $routeIds !== [];
            }
            if (in_array('recording', $features, true)) {
                $recordFormat = strtolower((string) ($_POST['record_format'] ?? 'wav'));
                $deptRow = dept_by_id($targetDept) ?? [];
                $recordingPolicies = extension_recording_policies_from_post($_POST, null, $deptRow);
                $updates['record'] = extension_recording_legacy_record($recordingPolicies, null, $deptRow);
                $updates['record_format'] = in_array($recordFormat, ['wav', 'gsm', 'ulaw'], true)
                    ? $recordFormat
                    : 'wav';
                foreach (extension_recording_policy_fields() as $field) {
                    $updates[$field] = $recordingPolicies[$field];
                }
                $updates['record_on_demand'] = $recordingPolicies['record_on_demand'];
                $updates['record_priority'] = $recordingPolicies['record_priority'];
            }
            if (in_array('voicemail', $features, true)) {
                $updates['vm_enabled'] = !empty($_POST['vm_enabled']);
            }
            if (in_array('routing', $features, true)) {
                $fallbackType = dest_allowed((string) ($_POST['fallback_type'] ?? 'hangup'));
                $fallbackDest = ast_sanitize_id((string) ($_POST['fallback_dest'] ?? ''));
                if ($fallbackType !== 'hangup'
                    && ($fallbackDest === '' || !dest_belongs_to_dept($targetDept, $fallbackType, $fallbackDest))) {
                    json_out(['ok' => false, 'error' => 'Yönlendirme hedefi seçili firmaya ait değil'], 422);
                }
                $updates['ringtime'] = max(8, (int) ($_POST['ringtime'] ?? 30));
                $updates['followme'] = trim((string) ($_POST['followme'] ?? ''));
                $updates['fallback_type'] = $fallbackType;
                $updates['fallback_dest'] = $fallbackDest;
            }
            if (in_array('phone', $features, true)) {
                $phoneMode = (string) ($_POST['phone_mode'] ?? 'softphone');
                if (!in_array($phoneMode, ['webrtc', 'softphone', 'desk_phone'], true)) {
                    json_out(['ok' => false, 'error' => 'Geçersiz telefon türü'], 422);
                }
                $updates['phone_modes'] = [$phoneMode];
                $updates['webrtc'] = $phoneMode === 'webrtc';
                $updates['max_contacts'] = max(1, (int) ($_POST['max_contacts'] ?? 1));
            }
            if (in_array('sip', $features, true)) {
                $codecs = $_POST['codecs'] ?? [];
                $codecs = is_array($codecs) ? $codecs : [$codecs];
                $codecs = array_values(array_unique(array_intersect(
                    ['alaw', 'ulaw', 'g722', 'gsm', 'g726', 'g729', 'opus'],
                    array_map('strval', $codecs)
                )));
                if (!$codecs) {
                    json_out(['ok' => false, 'error' => 'En az bir ses kodeki seçin'], 422);
                }
                $dtmf = (string) ($_POST['dtmf'] ?? 'rfc4733');
                $updates['codecs'] = $codecs;
                $updates['dtmf'] = in_array($dtmf, ['rfc4733', 'inband', 'info'], true) ? $dtmf : 'rfc4733';
                $updates['language'] = ast_sanitize_id((string) ($_POST['language'] ?? 'tr')) ?: 'tr';
                $updates['transport'] = ($_POST['transport'] ?? 'udp') === 'tcp' ? 'tcp' : 'udp';
                $updates['qualify'] = max(0, (int) ($_POST['qualify'] ?? 0));
            }
            if (in_array('crm', $features, true)) {
                $crmTrigger = (string) ($_POST['crm_trigger'] ?? 'disabled');
                $updates['crm_trigger'] = in_array($crmTrigger, ['inherit', 'enabled', 'disabled'], true)
                    ? $crmTrigger
                    : 'disabled';
            }

            foreach ($rows as &$row) {
                if (isset($targetIndex[(string) ($row['id'] ?? '')])) {
                    $row = array_merge($row, $updates);
                }
            }
            unset($row);
            store_write('extensions', $rows);
            json_out(array_merge(['ok' => true, 'updated' => $matched], apply_to_pbx()));

        case 'extension_copy_features':
            $sourceId = ast_sanitize_id((string) ($_POST['source_id'] ?? ''));
            $source = find_by('extensions', 'id', $sourceId);
            if (!$source) {
                json_out(['ok' => false, 'error' => 'Kaynak abone bulunamadı'], 404);
            }
            assert_row_scope($source);
            $targetIds = $_POST['target_ids'] ?? [];
            $features = $_POST['features'] ?? [];
            $targetIds = is_array($targetIds) ? $targetIds : [$targetIds];
            $features = is_array($features) ? $features : [$features];
            $targetIds = array_values(array_unique(array_filter(array_map(
                static fn($value): string => ast_sanitize_id((string) $value),
                $targetIds
            ))));
            $featureFields = [
                'outbound' => ['outbound_enabled', 'outbound_routes'],
                'recording' => [
                    'record',
                    'record_format',
                    'record_inbound_external',
                    'record_outbound_external',
                    'record_inbound_internal',
                    'record_outbound_internal',
                    'record_on_demand',
                    'record_priority',
                ],
                'voicemail' => ['vm_enabled'],
                'routing' => ['ringtime', 'followme', 'fallback_type', 'fallback_dest', 'pickup_groups'],
                'phone' => ['max_contacts', 'webrtc', 'phone_modes'],
                'sip' => ['codecs', 'dtmf', 'language', 'transport', 'qualify'],
                'crm' => ['crm_trigger'],
            ];
            $copyFields = [];
            foreach (array_unique(array_map('strval', $features)) as $feature) {
                foreach ($featureFields[$feature] ?? [] as $field) {
                    $copyFields[$field] = true;
                }
            }
            if (!$targetIds) {
                json_out(['ok' => false, 'error' => 'En az bir hedef abone seçin'], 422);
            }
            if (!$copyFields) {
                json_out(['ok' => false, 'error' => 'Kopyalanacak en az bir özellik seçin'], 422);
            }
            if (count($targetIds) > 5000) {
                json_out(['ok' => false, 'error' => 'Tek işlemde en fazla 5000 hedef seçilebilir'], 422);
            }
            $targetIndex = array_fill_keys($targetIds, true);
            $sourceDept = (string) ($source['dept'] ?? '');
            $rows = store_read('extensions');
            $copied = 0;
            foreach ($rows as &$target) {
                $targetId = (string) ($target['id'] ?? '');
                if (!isset($targetIndex[$targetId]) || $targetId === $sourceId) {
                    continue;
                }
                assert_row_scope($target);
                if ((string) ($target['dept'] ?? '') !== $sourceDept) {
                    json_out(['ok' => false, 'error' => 'Özellikler yalnızca aynı firmadaki abonelere kopyalanabilir'], 422);
                }
                foreach (array_keys($copyFields) as $field) {
                    if (array_key_exists($field, $source)) {
                        $target[$field] = $source[$field];
                    } else {
                        unset($target[$field]);
                    }
                }
                $copied++;
            }
            unset($target);
            if ($copied !== count($targetIds)) {
                json_out(['ok' => false, 'error' => 'Hedef abonelerden biri bulunamadı'], 404);
            }
            store_write('extensions', $rows);
            json_out(array_merge(['ok' => true, 'copied' => $copied], apply_to_pbx()));

        case 'extension_import':
            $dept = require_dept_id();
            if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
                json_out(['ok' => false, 'error' => 'CSV dosyası seçin'], 422);
            }
            if ((int) ($_FILES['file']['size'] ?? 0) > 2 * 1024 * 1024) {
                json_out(['ok' => false, 'error' => 'CSV dosyası 2 MB üstü olamaz'], 422);
            }
            $handle = fopen((string) $_FILES['file']['tmp_name'], 'rb');
            if ($handle === false) {
                json_out(['ok' => false, 'error' => 'CSV dosyası okunamadı'], 422);
            }
            $firstLine = fgets($handle);
            if ($firstLine === false) {
                fclose($handle);
                json_out(['ok' => false, 'error' => 'CSV dosyası boş'], 422);
            }
            $delimiter = substr_count($firstLine, ';') >= substr_count($firstLine, ',') ? ';' : ',';
            rewind($handle);
            $headers = fgetcsv($handle, 0, $delimiter, '"', '\\');
            $normalizeHeader = static fn(string $value): string =>
                extension_import_normalize_label($value);
            $headerAliases = [
                'dahili' => 'exten', 'exten' => 'exten',
                'ad' => 'name', 'isim' => 'name', 'name' => 'name',
                'parola' => 'password', 'sifre' => 'password', 'password' => 'password',
                'abone_turu' => 'technology', 'teknoloji' => 'technology',
                'technology' => 'technology', 'tur' => 'technology',
                'did' => 'did', 'gelen_did' => 'did', 'gelen_numara' => 'did',
                'giden_cid' => 'cid_num', 'cid_num' => 'cid_num',
                'sip_kullanici' => 'sipuser', 'sipuser' => 'sipuser',
                'auth_kullanici' => 'authuser', 'authuser' => 'authuser',
                'dahdi_grup' => 'dahdi_group', 'dahdi_group' => 'dahdi_group',
                'dahdi_hedef' => 'dahdi_dial', 'dahdi_dial' => 'dahdi_dial',
                'custom_hedef' => 'custom_dial', 'ozel_hedef' => 'custom_dial',
                'custom_dial' => 'custom_dial',
                'dis_arama' => 'outbound_enabled', 'outbound' => 'outbound_enabled',
                'outbound_enabled' => 'outbound_enabled',
                'dis_arama_yetkisi' => 'outbound_enabled',
                'giden_arama_kurallari' => 'outbound_route_rules',
                'outbound_routes' => 'outbound_route_rules',
                'telefon' => 'phone_mode', 'telefon_turu' => 'phone_mode', 'phone_mode' => 'phone_mode',
                'kayit' => 'record', 'record' => 'record',
                'kodekler' => 'codecs', 'codecs' => 'codecs',
                'cagri_toplama_gruplari' => 'pickup_groups',
                'pickup_gruplari' => 'pickup_groups',
                'pickup_groups' => 'pickup_groups',
                'pickupgroup' => 'pickup_groups',
                'gelen_cagri_numarasini_gizle' => 'mask_incoming_number',
                'mask_incoming_number' => 'mask_incoming_number',
                'giden_cagri_numarasini_gizle' => 'mask_outgoing_number',
                'mask_outgoing_number' => 'mask_outgoing_number',
                'kisa_numaralari_goster' => 'show_short_numbers',
                '7_hane_ve_altini_goster' => 'show_short_numbers',
                'show_short_numbers' => 'show_short_numbers',
                'cevaplanmazsa_mesgulse_tur' => 'fallback_type',
                'cevaplanmazsa_mesgulse_hedef' => 'fallback_dest',
                'fallback_type' => 'fallback_type', 'fallback_dest' => 'fallback_dest',
            ];
            $columns = [];
            foreach ((array) $headers as $position => $header) {
                $normalized = $normalizeHeader((string) $header);
                if (isset($headerAliases[$normalized])) {
                    $columns[$headerAliases[$normalized]] = $position;
                }
            }
            if (!isset($columns['exten'])) {
                fclose($handle);
                json_out(['ok' => false, 'error' => 'CSV başlıklarında dahili alanı zorunludur'], 422);
            }
            $previewOnly = !empty($_POST['preview_only']);
            $updateMode = (string) ($_POST['update_mode'] ?? (!empty($_POST['update_existing']) ? 'all' : 'none'));
            if (!in_array($updateMode, ['none', 'all', 'selected'], true)) {
                fclose($handle);
                json_out(['ok' => false, 'error' => 'Geçersiz güncelleme seçeneği'], 422);
            }
            $selectedExisting = [];
            foreach ((array) ($_POST['selected_existing'] ?? []) as $selectedExten) {
                $selectedExten = preg_replace('/\D/', '', (string) $selectedExten) ?? '';
                if ($selectedExten !== '') {
                    $selectedExisting[$selectedExten] = true;
                }
            }
            $rows = store_read('extensions');
            $inboundRows = store_read('inbound');
            $didRowsChanged = false;
            $tenantOutboundRoutes = [];
            foreach (store_read('outbound') as $route) {
                if ((string) ($route['dept'] ?? '') !== $dept) {
                    continue;
                }
                $routeId = ast_sanitize_id((string) ($route['id'] ?? ''));
                if ($routeId !== '') {
                    $tenantOutboundRoutes[$routeId] = (string) ($route['name'] ?? $routeId);
                }
            }
            $rowIndexes = [];
            $existingIds = [];
            $sipOwners = [];
            $authOwners = [];
            foreach ($rows as $position => $row) {
                $rowId = (string) ($row['id'] ?? '');
                $rowIndexes[$rowId] = $position;
                $existingIds[$rowId] = true;
                $sipOwners[sip_user($row)] = (string) ($row['id'] ?? '');
                $auth = ast_sanitize_id((string) ($row['authuser'] ?? ''));
                if ($auth !== '') {
                    $authOwners[$auth] = true;
                }
            }
            $booleanValue = static fn(string $value): bool => in_array(
                mb_strtolower(trim(extension_import_utf8($value)), 'UTF-8'),
                ['1', 'true', 'yes', 'evet', 'acik', 'açık', 'var'],
                true
            );
            $technologyValue = static function (string $value) use ($normalizeHeader): string {
                $technology = $normalizeHeader($value);
                return [
                    '' => 'pjsip',
                    'sip' => 'pjsip',
                    'pjsip' => 'pjsip',
                    'dahdi' => 'dahdi',
                    'pri' => 'dahdi',
                    'dahdi_pri' => 'dahdi',
                    'custom' => 'custom',
                    'ozel' => 'custom',
                    'ozel_custom' => 'custom',
                ][$technology] ?? '';
            };
            $created = 0;
            $updated = 0;
            $skipped = 0;
            $lineNumber = 1;
            $errors = [];
            $conflicts = [];
            $conflictIds = [];
            $conflictPositions = [];
            $changedExisting = 0;
            while (($values = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
                $lineNumber++;
                if ($lineNumber > 1001) {
                    $errors[] = 'En fazla 1000 abone içe aktarılabilir';
                    break;
                }
                if (count($values) === 1 && trim((string) ($values[0] ?? '')) === '') {
                    continue;
                }
                $valueOf = static fn(string $field): string => isset($columns[$field])
                    ? trim(extension_import_utf8((string) ($values[$columns[$field]] ?? '')))
                    : '';
                $exten = preg_replace('/\D/', '', $valueOf('exten')) ?? '';
                $technologyInput = $valueOf('technology');
                $technology = $technologyValue($technologyInput);
                $password = $valueOf('password');
                if (strlen($exten) < 2 || strlen($exten) > 8) {
                    $errors[] = "{$lineNumber}. satır: dahili 2-8 haneli olmalıdır";
                    continue;
                }
                if ($technology === '') {
                    $errors[] = "{$lineNumber}. satır: abone türü PJSIP, DAHDI veya CUSTOM olmalıdır";
                    continue;
                }
                $id = ext_id($dept, $exten);
                $existingPosition = $rowIndexes[$id] ?? null;
                if ($existingPosition !== null && $technologyInput === '') {
                    $technology = strtolower((string) ($rows[$existingPosition]['technology'] ?? 'pjsip'));
                }
                $isStoredExtension = isset($existingIds[$id]);
                if ($isStoredExtension && !isset($conflictIds[$id])) {
                    $conflictPositions[$id] = count($conflicts);
                    $conflicts[] = [
                        'exten' => $exten,
                        'current_name' => (string) ($rows[$existingPosition]['name'] ?? ''),
                        'import_name' => $valueOf('name'),
                        'changed' => false,
                    ];
                    $conflictIds[$id] = true;
                }
                $shouldUpdate = $previewOnly
                    || $updateMode === 'all'
                    || ($updateMode === 'selected' && isset($selectedExisting[$exten]));
                if ($existingPosition !== null && !$shouldUpdate) {
                    $skipped++;
                    continue;
                }
                if ($technology === 'pjsip' && $password === '' && $existingPosition !== null) {
                    $password = (string) ($rows[$existingPosition]['password'] ?? '');
                }
                if ($technology === 'pjsip' && strlen($password) < 8) {
                    $errors[] = "{$lineNumber}. satır: PJSIP parolası en az 8 karakter olmalıdır";
                    continue;
                }
                $dahdiGroup = null;
                $dahdiDial = '';
                $customDial = '';
                if ($technology === 'dahdi') {
                    $rawDahdiDial = $valueOf('dahdi_dial');
                    $compoundDahdi = [];
                    $hasCompoundDahdi = preg_match(
                        '~^(?:DAHDI/)?g([0-9]{1,2})/([0-9]{1,20})$~iD',
                        $rawDahdiDial,
                        $compoundDahdi
                    ) === 1;
                    $submittedGroup = filter_var(
                        $hasCompoundDahdi ? $compoundDahdi[1] : $valueOf('dahdi_group'),
                        FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 0, 'max_range' => 63]]
                    );
                    if ($submittedGroup === false) {
                        $errors[] = "{$lineNumber}. satır: DAHDI grubu 0-63 arasında olmalıdır";
                        continue;
                    }
                    $dahdiGroup = (int) $submittedGroup;
                    $dahdiDial = $hasCompoundDahdi ? $compoundDahdi[2] : $rawDahdiDial;
                    $dahdiDial = $dahdiDial !== '' ? $dahdiDial : $exten;
                    if (preg_match('/^[0-9]{1,20}$/D', $dahdiDial) !== 1) {
                        $errors[] = "{$lineNumber}. satır: DAHDI hedefi numara veya g3/201 biçiminde olmalıdır";
                        continue;
                    }
                } elseif ($technology === 'custom') {
                    $customDial = $valueOf('custom_dial');
                    if (
                        strlen($customDial) > 160
                        || preg_match('~^[A-Za-z][A-Za-z0-9_]*/[A-Za-z0-9_+*#@.:\-/]+$~D', $customDial) !== 1
                    ) {
                        $errors[] = "{$lineNumber}. satır: custom hedef geçersiz; örnek local/110@from-alcatel";
                        continue;
                    }
                }
                if ($existingPosition === null) {
                    $sip = '';
                    $auth = '';
                    if ($technology === 'pjsip') {
                        $sip = pick_sip_user($dept, $exten, $valueOf('sipuser') ?: $exten);
                        $baseSip = $sip;
                        $suffix = 2;
                        while (isset($sipOwners[$sip]) && $sipOwners[$sip] !== $id) {
                            $sip = $baseSip . '-' . $suffix++;
                        }
                        $auth = ast_sanitize_id($valueOf('authuser'));
                        if ($auth === '' || isset($authOwners[$auth])) {
                            do {
                                $auth = bin2hex(random_bytes(8));
                            } while (isset($authOwners[$auth]));
                        }
                        $authOwners[$auth] = true;
                        $sipOwners[$sip] = $id;
                    }
                    $defaultFallback = extension_default_fallback($dept);
                    $row = [
                        'id' => $id, 'dept' => $dept, 'exten' => $exten,
                        'technology' => $technology,
                        'sipuser' => $sip, 'authuser' => $auth,
                        'dahdi_group' => $dahdiGroup, 'dahdi_dial' => $dahdiDial,
                        'custom_dial' => $customDial,
                        'name' => $valueOf('name') ?: 'Abone ' . $exten,
                        'password' => $technology === 'pjsip' ? $password : '', 'max_contacts' => 1,
                        'codecs' => ['alaw', 'ulaw'], 'callerid' => $valueOf('name') ?: 'Abone ' . $exten,
                        'vm_enabled' => false, 'vm_pin' => (string) random_int(100000, 999999), 'vm_email' => '',
                        'cid_num' => '', 'record' => false, 'record_format' => 'wav',
                        'record_inbound_external' => 'dontcare',
                        'record_outbound_external' => 'dontcare',
                        'record_inbound_internal' => 'dontcare',
                        'record_outbound_internal' => 'dontcare',
                        'record_on_demand' => false,
                        'record_priority' => 10,
                        'ringtime' => 30, 'followme' => '', 'fallback_type' => $defaultFallback['type'],
                        'fallback_dest' => $defaultFallback['dest'], 'dtmf' => 'rfc4733', 'language' => 'tr',
                        'transport' => 'udp', 'qualify' => 60, 'webrtc' => false,
                        'phone_modes' => [$technology === 'pjsip' ? 'softphone' : $technology],
                        'crm_trigger' => 'disabled',
                        'outbound_enabled' => false,
                        'pickup_groups' => [1],
                        'mask_incoming_number' => false,
                        'mask_outgoing_number' => false,
                        'show_short_numbers' => true,
                    ];
                    $created++;
                } else {
                    $row = $rows[$existingPosition];
                    $row['technology'] = $technology;
                    $row['password'] = $technology === 'pjsip' ? $password : '';
                    $row['dahdi_group'] = $dahdiGroup;
                    $row['dahdi_dial'] = $dahdiDial;
                    $row['custom_dial'] = $customDial;
                    if ($technology === 'pjsip') {
                        $row['sipuser'] = ast_sanitize_id($valueOf('sipuser'))
                            ?: (string) ($row['sipuser'] ?? pick_sip_user($dept, $exten, $exten));
                        $row['authuser'] = ast_sanitize_id($valueOf('authuser'))
                            ?: (string) ($row['authuser'] ?? '');
                        if ($row['authuser'] === '') {
                            do {
                                $row['authuser'] = bin2hex(random_bytes(8));
                            } while (isset($authOwners[$row['authuser']]));
                        }
                    } else {
                        $row['sipuser'] = '';
                        $row['authuser'] = '';
                        $row['webrtc'] = false;
                        $row['phone_modes'] = [$technology];
                    }
                    if ($valueOf('name') !== '') {
                        $row['name'] = $valueOf('name');
                        $row['callerid'] = $valueOf('name');
                    }
                }
                if (isset($columns['outbound_enabled']) || isset($columns['outbound_route_rules'])) {
                    try {
                        $row = extension_import_apply_outbound_selection(
                            $row,
                            extension_import_outbound_selection(
                                $valueOf('outbound_enabled'),
                                $valueOf('outbound_route_rules'),
                                $tenantOutboundRoutes
                            )
                        );
                    } catch (InvalidArgumentException $exception) {
                        $errors[] = "{$lineNumber}. satır: dış arama alanında "
                            . $exception->getMessage();
                        continue;
                    }
                }
                if (isset($columns['record'])) {
                    $row['record'] = $booleanValue($valueOf('record'));
                }
                if (isset($columns['cid_num'])) {
                    $cidNumber = trim($valueOf('cid_num'));
                    if (strlen($cidNumber) > 1 && $cidNumber[0] === "'" && str_contains('=+-@', $cidNumber[1])) {
                        $cidNumber = substr($cidNumber, 1);
                    }
                    $row['cid_num'] = $cidNumber;
                }
                if (isset($columns['mask_incoming_number'])) {
                    $row['mask_incoming_number'] = $booleanValue($valueOf('mask_incoming_number'));
                }
                if (isset($columns['mask_outgoing_number'])) {
                    $row['mask_outgoing_number'] = $booleanValue($valueOf('mask_outgoing_number'));
                }
                if (isset($columns['show_short_numbers'])) {
                    $row['show_short_numbers'] = $booleanValue($valueOf('show_short_numbers'));
                } elseif (!array_key_exists('show_short_numbers', $row)) {
                    $row['show_short_numbers'] = true;
                }
                if (isset($columns['fallback_type']) || isset($columns['fallback_dest'])) {
                    $submittedFallbackType = $normalizeHeader($valueOf('fallback_type'));
                    $submittedFallbackType = [
                        'abone' => 'extension',
                        'kuyruk' => 'queue',
                        'ring_grup' => 'ringgroup',
                        'zaman_kosulu' => 'time',
                        'duyuru' => 'announcement',
                        'konferans' => 'conference',
                        'gunduz_gece' => 'flow',
                        'anons_page' => 'paging',
                        'mesaj_kutusu' => 'voicemail',
                        'dis_numara' => 'external',
                        'ozel_hedef' => 'custom',
                        'kapat' => 'hangup',
                    ][$submittedFallbackType] ?? $submittedFallbackType;
                    if ($submittedFallbackType === '') {
                        $submittedFallbackType = extension_default_fallback($dept)['type'];
                    }
                    $fallbackType = dest_allowed($submittedFallbackType);
                    if ($fallbackType !== $submittedFallbackType) {
                        $errors[] = "{$lineNumber}. satır: cevaplanmazsa/meşgulse hedef türü geçersiz";
                        continue;
                    }
                    $submittedFallbackDest = $valueOf('fallback_dest');
                    $fallbackDest = dest_resolve_for_dept($dept, $fallbackType, $submittedFallbackDest);
                    if ($fallbackType !== 'hangup' && $fallbackDest === '') {
                        $errors[] = "{$lineNumber}. satır: cevaplanmazsa/meşgulse hedefi bulunamadı";
                        continue;
                    }
                    $row['fallback_type'] = $fallbackType;
                    $row['fallback_dest'] = $fallbackDest;
                }
                if ($technology === 'pjsip' && isset($columns['phone_mode'])) {
                    $mode = $normalizeHeader($valueOf('phone_mode'));
                    $mode = ['webphone' => 'webrtc', 'masaustu' => 'desk_phone'][$mode] ?? $mode;
                    if (!in_array($mode, ['webrtc', 'softphone', 'desk_phone'], true)) {
                        $errors[] = "{$lineNumber}. satır: telefon türü webrtc, softphone veya desk_phone olmalıdır";
                        continue;
                    }
                    $row['phone_modes'] = [$mode];
                    $row['webrtc'] = $mode === 'webrtc';
                }
                if (isset($columns['codecs']) && $valueOf('codecs') !== '') {
                    $codecs = preg_split('/[|,\s]+/', strtolower($valueOf('codecs'))) ?: [];
                    $codecs = array_values(array_intersect(['alaw', 'ulaw', 'gsm', 'g722', 'g726', 'g729', 'opus'], $codecs));
                    if (!$codecs) {
                        $errors[] = "{$lineNumber}. satır: geçerli kodek bulunamadı";
                        continue;
                    }
                    $row['codecs'] = $codecs;
                }
                if (isset($columns['pickup_groups'])) {
                    try {
                        $row['pickup_groups'] = extension_pickup_groups($valueOf('pickup_groups'), true);
                    } catch (InvalidArgumentException $exception) {
                        $errors[] = "{$lineNumber}. satır: " . $exception->getMessage();
                        continue;
                    }
                } elseif (!isset($row['pickup_groups'])) {
                    $row['pickup_groups'] = [1];
                }
                if (isset($columns['did'])) {
                    try {
                        $inboundRows = extension_sync_managed_did_rows(
                            $inboundRows,
                            $dept,
                            $exten,
                            $valueOf('did'),
                            (string) ($row['name'] ?? $exten)
                        );
                        $didRowsChanged = true;
                    } catch (InvalidArgumentException $exception) {
                        $errors[] = "{$lineNumber}. satır: " . $exception->getMessage();
                        continue;
                    }
                }
                if ($existingPosition === null) {
                    $rowIndexes[$id] = count($rows);
                    $rows[] = $row;
                } else {
                    $rowChanged = $row !== $rows[$existingPosition];
                    if ($rowChanged) {
                        $updated++;
                        $changedExisting++;
                    }
                    if (isset($conflictPositions[$id])) {
                        $conflicts[$conflictPositions[$id]]['changed'] = $rowChanged;
                    }
                    $rows[$existingPosition] = $row;
                }
            }
            fclose($handle);
            if ($errors) {
                json_out([
                    'ok' => false,
                    'error' => implode("\n", array_slice($errors, 0, 10)),
                ], 422);
            }
            if ($previewOnly) {
                json_out([
                    'ok' => true,
                    'preview' => true,
                    'conflicts' => $conflicts,
                    'created' => $created,
                    'changed_existing' => $changedExisting,
                    'recognized_fields' => array_keys($columns),
                ]);
            }
            assert_extension_capacity($dept, $created);
            store_write('extensions', $rows);
            if ($didRowsChanged) {
                store_write('inbound', $inboundRows);
            }
            json_out(array_merge([
                'ok' => true, 'created' => $created, 'updated' => $updated, 'skipped' => $skipped,
            ], apply_to_pbx()));

        case 'provision_device_save':
            $dept = require_dept_id();
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $existing = $id !== '' ? provisioning_device($id) : null;
            if ($existing) {
                assert_row_scope($existing);
                $dept = (string) $existing['dept'];
            }
            $mac = provisioning_mac((string) ($_POST['mac'] ?? ''));
            if ($mac === '') {
                json_out(['ok' => false, 'error' => 'MAC adresini 00:11:22:33:44:55 biçiminde girin'], 422);
            }
            foreach (provisioning_devices() as $other) {
                if ((string) $other['mac'] === $mac && (string) $other['id'] !== $id) {
                    json_out(['ok' => false, 'error' => 'Bu MAC adresi başka bir cihazda kayıtlı'], 409);
                }
            }
            $vendor = (string) ($_POST['vendor'] ?? '');
            if (!in_array($vendor, ['yealink', 'grandstream', 'gigaset'], true)) {
                json_out(['ok' => false, 'error' => 'Desteklenmeyen telefon markası'], 422);
            }
            $extensionId = ast_sanitize_id((string) ($_POST['extension_id'] ?? ''));
            $extension = find_by('extensions', 'id', $extensionId);
            if (!$extension || (string) ($extension['dept'] ?? '') !== $dept) {
                json_out(['ok' => false, 'error' => 'Seçilen dahili bu firmaya ait değil'], 422);
            }
            assert_row_scope($extension);
            $transport = (string) ($_POST['transport'] ?? 'udp');
            if (!in_array($transport, ['udp', 'tcp', 'tls'], true)) {
                $transport = 'udp';
            }
            $templateId = ast_sanitize_id((string) ($_POST['template_id'] ?? ''));
            if ($templateId === '') {
                $templateId = $vendor . '-generic';
            }
            $template = provisioning_template($templateId, $dept);
            if (!$template || (string) $template['vendor'] !== $vendor) {
                json_out(['ok' => false, 'error' => 'Seçilen telefon şablonu bu marka için geçerli değil'], 422);
            }
            $maxAccounts = max(1, (int) ($template['account_count'] ?? 1));
            $accountSlot = max(1, min($maxAccounts, (int) ($_POST['account_slot'] ?? 1)));
            if ($vendor !== 'yealink') {
                $accountSlot = 1;
            }
            $id = $id !== '' ? $id : 'prov-' . strtolower($mac);
            provisioning_save_device([
                'id' => $id,
                'dept' => $dept,
                'mac' => $mac,
                'vendor' => $vendor,
                'model' => substr(trim((string) ($_POST['model'] ?? '')), 0, 80),
                'extension_id' => $extensionId,
                'display_name' => substr(trim((string) ($_POST['display_name'] ?? '')), 0, 120),
                'transport' => $transport,
                'account_slot' => $accountSlot,
                'template_id' => $templateId,
                'enabled' => !empty($_POST['enabled']),
            ]);
            $fileCount = provisioning_publish_all();
            json_out(['ok' => true, 'id' => $id, 'file_count' => $fileCount]);

        case 'provision_schedule_save':
            $dept = require_dept_id();
            $frequency = (string) ($_POST['schedule_frequency'] ?? 'daily');
            if (!in_array($frequency, ['daily', 'weekly'], true)) {
                $frequency = 'daily';
            }
            $time = trim((string) ($_POST['schedule_time'] ?? '03:00'));
            if (
                preg_match('/^(\d{2}):(\d{2})$/D', $time, $timeParts) !== 1
                || (int) $timeParts[1] > 23
                || (int) $timeParts[2] > 59
            ) {
                json_out(['ok' => false, 'error' => 'Otomatik kontrol saati geçersiz'], 422);
            }
            provisioning_save_settings([
                'dept' => $dept,
                'schedule_enabled' => !empty($_POST['schedule_enabled']),
                'schedule_frequency' => $frequency,
                'schedule_weekday' => max(0, min(6, (int) ($_POST['schedule_weekday'] ?? 0))),
                'schedule_time' => $time,
                'window_minutes' => max(15, min(360, (int) ($_POST['window_minutes'] ?? 60))),
            ]);
            json_out(['ok' => true, 'file_count' => provisioning_publish_all()]);

        case 'provision_keys_save':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $device = provisioning_device($id);
            if (!$device) {
                json_out(['ok' => false, 'error' => 'Provision cihazı bulunamadı'], 404);
            }
            assert_row_scope($device);
            $template = provisioning_template(
                (string) ($device['template_id'] ?? ''),
                (string) $device['dept']
            );
            $maxKeys = max(0, min(120, (int) ($template['key_count'] ?? 0)));
            $keys = json_decode((string) ($_POST['keys'] ?? '[]'), true);
            if (!is_array($keys)) {
                json_out(['ok' => false, 'error' => 'Tuş listesi geçersiz'], 422);
            }
            $allowedTypes = ['none', 'line', 'blf', 'speed_dial', 'transfer', 'park', 'dtmf', 'url'];
            $clean = [];
            foreach ($keys as $key) {
                $index = (int) ($key['key_index'] ?? 0);
                $type = (string) ($key['key_type'] ?? 'none');
                if ($index < 1 || $index > $maxKeys || !in_array($type, $allowedTypes, true)) {
                    continue;
                }
                $clean[] = [
                    'key_index' => $index,
                    'key_type' => $type,
                    'label' => (string) ($key['label'] ?? ''),
                    'key_value' => (string) ($key['key_value'] ?? ''),
                    'extension' => (string) ($key['extension'] ?? ''),
                    'account_slot' => max(1, min(32, (int) ($key['account_slot'] ?? $device['account_slot'] ?? 1))),
                ];
            }
            provisioning_save_device_keys($id, (string) $device['dept'], $clean);
            json_out(['ok' => true, 'file_count' => provisioning_publish_all()]);

        case 'provision_template_save':
            $dept = require_dept_id();
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            if ($id !== '' && isset(provisioning_builtin_templates()[$id])) {
                json_out(['ok' => false, 'error' => 'Hazır sistem şablonları değiştirilemez'], 422);
            }
            $id = $id !== '' ? $id : 'tpl-' . bin2hex(random_bytes(8));
            $name = substr(trim((string) ($_POST['name'] ?? '')), 0, 120);
            if ($name === '') {
                json_out(['ok' => false, 'error' => 'Şablon adı zorunlu'], 422);
            }
            $vendor = (string) ($_POST['vendor'] ?? 'yealink');
            if (!in_array($vendor, ['yealink', 'grandstream', 'gigaset'], true)) {
                json_out(['ok' => false, 'error' => 'Şablon markası geçersiz'], 422);
            }
            provisioning_save_template([
                'id' => $id,
                'dept' => $dept,
                'name' => $name,
                'vendor' => $vendor,
                'model' => substr(trim((string) ($_POST['model'] ?? '')), 0, 80),
                'account_count' => max(1, min(32, (int) ($_POST['account_count'] ?? 1))),
                'key_count' => max(0, min(120, (int) ($_POST['key_count'] ?? 0))),
                'config_body' => substr((string) ($_POST['config_body'] ?? ''), 0, 65535),
            ]);
            json_out(['ok' => true, 'id' => $id]);

        case 'provision_template_delete':
            $dept = require_dept_id();
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            if ($id === '' || isset(provisioning_builtin_templates()[$id])) {
                json_out(['ok' => false, 'error' => 'Hazır sistem şablonları silinemez'], 422);
            }
            provisioning_delete_template($id, $dept);
            json_out(['ok' => true, 'file_count' => provisioning_publish_all()]);

        case 'provision_device_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $device = provisioning_device($id);
            if ($device) {
                assert_row_scope($device);
                provisioning_delete_device($id);
            }
            json_out(['ok' => true, 'file_count' => provisioning_publish_all()]);

        case 'provision_publish':
            json_out(['ok' => true, 'file_count' => provisioning_publish_all()]);

        case 'pri_status':
            $result = pbx_ssh(
                "printf '%s\n' '--- dahdi_hardware ---'\n"
                . "(command -v dahdi_hardware >/dev/null && dahdi_hardware) || true\n"
                . "printf '%s\n' '--- dahdi_scan ---'\n"
                . "(command -v dahdi_scan >/dev/null && dahdi_scan) || true\n"
                . "printf '%s\n' '--- Asterisk DAHDI ---'\n"
                . "asterisk -rx 'module show like chan_dahdi.so' 2>&1 || true\n"
                . "asterisk -rx 'dahdi show status' 2>&1 || true\n"
                . "asterisk -rx 'dahdi show channels' 2>&1 || true"
            );
            $detectedPriSpans = pri_detected_spans((string) ($result['output'] ?? ''));
            if (!is_super()) {
                $tenantDept = (string) current_dept_id();
                $assignedSpans = [];
                $tenantSpans = [];
                foreach (store_read('pri_spans') as $configuredSpan) {
                    $configuredNumber = (int) ($configuredSpan['span'] ?? 0);
                    if ($configuredNumber < 1) continue;
                    $assignedSpans[$configuredNumber] = true;
                    if ((string) ($configuredSpan['dept'] ?? '') === $tenantDept) {
                        $tenantSpans[$configuredNumber] = true;
                    }
                }
                $detectedPriSpans = array_values(array_filter(
                    $detectedPriSpans,
                    static fn(array $span): bool =>
                        !isset($assignedSpans[(int) ($span['span'] ?? 0)])
                        || isset($tenantSpans[(int) ($span['span'] ?? 0)])
                ));
            }
            json_out([
                'ok' => true,
                'available' => str_contains((string) ($result['output'] ?? ''), '--- dahdi_scan ---'),
                'output' => (string) ($result['output'] ?? ''),
                'spans' => $detectedPriSpans,
            ]);

        case 'pri_span_save':
            $dept = require_dept_id();
            $span = max(1, min(32, (int) ($_POST['span'] ?? 1)));
            $scan = pbx_ssh("command -v dahdi_scan >/dev/null && dahdi_scan 2>/dev/null || true");
            preg_match_all('/^\[(\d+)\]$/m', (string) ($scan['output'] ?? ''), $detectedSpanMatches);
            $detectedSpans = array_map('intval', $detectedSpanMatches[1] ?? []);
            if ($detectedSpans && !in_array($span, $detectedSpans, true)) {
                json_out([
                    'ok' => false,
                    'error' => 'Fiziksel span bulunamadı. Algılanan span: ' . implode(', ', $detectedSpans),
                ], 422);
            }
            $id = ast_sanitize_id((string) ($_POST['id'] ?? '')) ?: 'pri-span-' . $span;
            $old = find_by('pri_spans', 'id', $id);
            if ($old) {
                assert_row_scope($old);
            }
            $bchannels = preg_replace('/\s+/', '', (string) ($_POST['bchannels'] ?? '1-15,17-31')) ?? '';
            $channelNumbers = pri_channel_numbers($bchannels);
            $dchannel = max(1, min(1024, (int) ($_POST['dchannel'] ?? 16)));
            if (in_array($dchannel, $channelNumbers, true)) {
                json_out(['ok' => false, 'error' => 'D-kanalı B-kanalı aralığında olamaz'], 422);
            }
            $group = max(0, min(63, (int) ($_POST['group'] ?? $span)));
            $signalling = (string) ($_POST['signalling'] ?? 'pri_cpe');
            if (!in_array($signalling, ['pri_cpe', 'pri_net'], true)) {
                json_out(['ok' => false, 'error' => 'Geçersiz PRI sinyalleşme rolü'], 422);
            }
            $switchtype = (string) ($_POST['switchtype'] ?? 'euroisdn');
            if (!in_array($switchtype, ['euroisdn', 'qsig', 'national', 'dms100', '4ess', '5ess'], true)) {
                json_out(['ok' => false, 'error' => 'Geçersiz PRI switch tipi'], 422);
            }
            $framing = (string) ($_POST['framing'] ?? 'ccs');
            $coding = (string) ($_POST['coding'] ?? 'hdb3');
            if (!in_array($framing, ['ccs', 'cas'], true) || !in_array($coding, ['hdb3', 'ami'], true)) {
                json_out(['ok' => false, 'error' => 'Geçersiz E1 framing/kodlama değeri'], 422);
            }
            $dialplan = (string) ($_POST['pridialplan'] ?? 'unknown');
            if (!in_array($dialplan, ['unknown', 'local', 'national', 'international', 'dynamic'], true)) {
                $dialplan = 'unknown';
            }
            $rxgain = max(-12.0, min(12.0, round((float) ($_POST['rxgain'] ?? 0) * 2) / 2));
            $txgain = max(-12.0, min(12.0, round((float) ($_POST['txgain'] ?? 0) * 2) / 2));
            $enabled = !empty($_POST['enabled']);
            foreach (store_read('pri_spans') as $other) {
                if ((string) ($other['id'] ?? '') === $id) {
                    continue;
                }
                if ((int) ($other['span'] ?? 0) === $span) {
                    json_out(['ok' => false, 'error' => 'Bu fiziksel span zaten tanımlı'], 422);
                }
                if ($enabled && !empty($other['enabled'])) {
                    $otherChannels = pri_channel_numbers((string) ($other['bchannels'] ?? ''));
                    $otherChannels[] = (int) ($other['dchannel'] ?? 0);
                    if (array_intersect([...$channelNumbers, $dchannel], $otherChannels)) {
                        json_out(['ok' => false, 'error' => 'DAHDI kanal aralığı başka bir etkin span ile çakışıyor'], 422);
                    }
                }
            }
            store_upsert('pri_spans', [
                'id' => $id,
                'dept' => $dept,
                'name' => substr(trim((string) ($_POST['name'] ?? 'PRI Span ' . $span)), 0, 120),
                'span' => $span,
                'group' => $group,
                'enabled' => $enabled,
                'timing' => max(0, min(31, (int) ($_POST['timing'] ?? 1))),
                'lbo' => max(0, min(7, (int) ($_POST['lbo'] ?? 0))),
                'framing' => $framing,
                'coding' => $coding,
                'crc4' => !empty($_POST['crc4']),
                'bchannels' => $bchannels,
                'dchannel' => $dchannel,
                'signalling' => $signalling,
                'switchtype' => $switchtype,
                'pridialplan' => $dialplan,
                'rxgain' => $rxgain,
                'txgain' => $txgain,
                'overlapdial' => !empty($_POST['overlapdial']),
                'echocancel' => !empty($_POST['echocancel']),
                'denoise' => !empty($_POST['denoise']),
                'updated_at' => date(DATE_ATOM),
                'updated_by' => store_actor(),
            ], 'id');
            json_out(array_merge(['ok' => true], apply_pri_configs_to_pbx()));

        case 'pri_span_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $spanRow = find_by('pri_spans', 'id', $id);
            if (!$spanRow) {
                json_out(['ok' => false, 'error' => 'PRI spanı bulunamadı'], 404);
            }
            assert_row_scope($spanRow);
            foreach (store_read('outbound') as $route) {
                $routeTrunks = is_array($route['trunks'] ?? null)
                    ? array_map('strval', $route['trunks'])
                    : [(string) ($route['trunk'] ?? '')];
                if (in_array($id, $routeTrunks, true)) {
                    json_out(['ok' => false, 'error' => 'Bu PRI spanı bir giden arama kuralında kullanılıyor'], 409);
                }
            }
            store_delete('pri_spans', 'id', $id);
            json_out(array_merge(['ok' => true], apply_pri_configs_to_pbx()));

        case 'trunk_save':
            $dept = require_dept_id();
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $host = trim((string) ($_POST['host'] ?? ''));
            if ($id === '' || $host === '') {
                json_out(['ok' => false, 'error' => 'Trunk adı ve sunucu zorunlu']);
            }
            $old = find_by('trunks', 'id', $id);
            if ($old) {
                assert_row_scope($old);
            }
            $trunkType = ($_POST['type'] ?? 'register') === 'peer' ? 'peer' : 'register';
            $codecs = $_POST['codecs'] ?? ['ulaw', 'alaw', 'gsm', 'g726', 'g729', 'g722'];
            if (!is_array($codecs)) {
                $codecs = [$codecs];
            }
            $dtmfMode = (string) ($_POST['dtmf_mode'] ?? 'auto');
            if (!in_array($dtmfMode, ['auto', 'rfc4733', 'inband', 'info'], true)) {
                $dtmfMode = 'auto';
            }
            $mediaEncryption = (string) ($_POST['media_encryption'] ?? 'no');
            if (!in_array($mediaEncryption, ['no', 'sdes', 'dtls'], true)) {
                $mediaEncryption = 'no';
            }
            $cidOption = (string) ($_POST['cid_option'] ?? 'force_trunk');
            if (!in_array($cidOption, ['allow_any', 'block_foreign', 'remove_cnam', 'force_trunk'], true)) {
                $cidOption = 'force_trunk';
            }
            $outboundCallerId = preg_replace('/\D+/', '', (string) ($_POST['outbound_caller_id'] ?? '')) ?? '';
            $inboundMode = (string) ($_POST['inbound_mode'] ?? 'routes');
            if (!in_array($inboundMode, ['routes', 'direct'], true)) {
                $inboundMode = 'routes';
            }
            $qualifyEnabled = array_key_exists('qualify_enabled', $_POST)
                ? (string) $_POST['qualify_enabled'] !== 'no'
                : (!array_key_exists('qualify_frequency', $_POST)
                    || (int) $_POST['qualify_frequency'] > 0);
            $qualifyFrequency = $qualifyEnabled
                ? max(1, (int) ($_POST['qualify_frequency'] ?? 60))
                : 0;
            $identifyMatches = [];
            $identifyInput = preg_split(
                '/[\s,;]+/',
                trim((string) ($_POST['identify_matches'] ?? '')),
                -1,
                PREG_SPLIT_NO_EMPTY
            ) ?: [];
            foreach (array_unique($identifyInput) as $identifyMatch) {
                [$identifyIp, $identifyPrefix] = array_pad(explode('/', $identifyMatch, 2), 2, null);
                $ipVersion = filter_var($identifyIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    ? 4
                    : (filter_var($identifyIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 6 : 0);
                $prefixValid = $identifyPrefix === null
                    || (ctype_digit($identifyPrefix)
                        && (int) $identifyPrefix <= ($ipVersion === 4 ? 32 : 128));
                if ($ipVersion === 0 || !$prefixValid) {
                    json_out(['ok' => false, 'error' => 'Geçersiz gelen SIP kaynak IP/CIDR: ' . $identifyMatch], 422);
                }
                $identifyMatches[] = $identifyMatch;
            }
            if (count($identifyMatches) > 16) {
                json_out(['ok' => false, 'error' => 'En fazla 16 gelen SIP kaynak IP/CIDR girilebilir.'], 422);
            }
            store_upsert('trunks', [
                'id' => $id,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? $id)),
                'type' => $trunkType,
                'inbound_mode' => $inboundMode,
                'enabled' => $old ? ($old['enabled'] ?? true) : true,
                'report_visible' => !empty($_POST['report_visible']),
                'host' => $host,
                'port' => (int) ($_POST['port'] ?? 5060) ?: 5060,
                'username' => trim((string) ($_POST['username'] ?? '')),
                'password' => (string) ($_POST['password'] ?? ''),
                'from_user' => trim((string) ($_POST['from_user'] ?? '')),
                'from_domain' => trim((string) ($_POST['from_domain'] ?? '')),
                'identify_matches' => $identifyMatches,
                'outbound_caller_id' => $outboundCallerId,
                'cid_option' => $cidOption,
                'codecs' => array_values($codecs),
                'dtmf_mode' => $dtmfMode,
                'direct_media' => !empty($_POST['direct_media']),
                'fax_detect' => !empty($_POST['fax_detect']),
                'media_encryption' => $mediaEncryption,
                'rewrite_contact' => !empty($_POST['rewrite_contact']),
                'rtp_symmetric' => !empty($_POST['rtp_symmetric']),
                'trust_id_inbound' => !empty($_POST['trust_id_inbound']),
                'support_path' => !empty($_POST['support_path']),
                'qualify_frequency' => $qualifyFrequency,
                'expiration' => max(60, (int) ($_POST['expiration'] ?? 3600)),
                'retry_interval' => max(1, (int) ($_POST['retry_interval'] ?? 60)),
                'max_retries' => max(0, (int) ($_POST['max_retries'] ?? 10)),
                'auth_rejection_permanent' => !empty($_POST['auth_rejection_permanent']),
                't38_udptl' => !empty($_POST['t38_udptl']),
                't38_udptl_nat' => !empty($_POST['t38_udptl_nat']),
            ], 'id');
            ensure_default_outbound($dept, $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'trunk_toggle':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('trunks', 'id', $id);
            if (!$row) {
                json_out(['ok' => false, 'error' => 'Trunk bulunamadı'], 404);
            }
            assert_row_scope($row);
            $wasEnabled = (bool) ($row['enabled'] ?? true);
            $row['enabled'] = !$wasEnabled;
            store_upsert('trunks', $row, 'id');
            if ($wasEnabled && !$row['enabled'] && (string) ($row['type'] ?? 'register') === 'register') {
                pbx_cli('pjsip send unregister ' . $id);
            }
            $applyResult = apply_trunk_toggle_to_pbx($row);
            require_once __DIR__ . '/includes/alarms.php';
            $trunkEnabled = !empty($row['enabled']);
            astera_alarm_emit_event(
                (string) ($row['dept'] ?? ''),
                'trunk_error',
                ($trunkEnabled ? 'Trunk yeniden etkinleştirildi: ' : 'Trunk devre dışı bırakıldı: ')
                    . (string) ($row['name'] ?? $row['id']),
                'Trunk: ' . (string) $row['id']
                    . "\nSunucu: " . (string) ($row['host'] ?? '')
                    . ':' . (int) ($row['port'] ?? 5060),
                $trunkEnabled ? 'info' : 'warning',
                $trunkEnabled ? 'recovered' : 'triggered'
            );
            json_out(array_merge([
                'ok' => true,
                'enabled' => $row['enabled'],
                'message' => $row['enabled'] ? 'Trunk etkinleştirildi.' : 'Trunk kapatıldı.',
            ], $applyResult));

        case 'trunk_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('trunks', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            foreach (store_read('outbound') as $route) {
                $routeTrunks = is_array($route['trunks'] ?? null)
                    ? array_map('strval', $route['trunks'])
                    : [(string) ($route['trunk'] ?? '')];
                if (in_array($id, $routeTrunks, true)) {
                    json_out(['ok' => false, 'error' => 'Bu trunk bir giden arama kuralında kullanılıyor'], 409);
                }
            }
            if ($row && !empty($row['enabled']) && (string) ($row['type'] ?? 'register') === 'register') {
                pbx_cli('pjsip send unregister ' . $id);
            }
            store_delete('trunks', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx(true, ['trunk_delete'])));

        case 'outbound_save':
            $dept = require_dept_id();
            $id = ast_sanitize_id((string) ($_POST['id'] ?? '')) ?: ($dept . 'out' . substr(bin2hex(random_bytes(3)), 0, 6));
            $postedPatterns = json_decode((string) ($_POST['patterns_json'] ?? ''), true);
            $postedTrunks = json_decode((string) ($_POST['trunks_json'] ?? ''), true);
            if (!is_array($postedPatterns) || !array_is_list($postedPatterns)
                || !is_array($postedTrunks) || !array_is_list($postedTrunks)) {
                json_out(['ok' => false, 'error' => 'Giden rota bilgileri geçersiz'], 422);
            }
            $patterns = [];
            foreach ($postedPatterns as $index => $postedPattern) {
                if (!is_array($postedPattern)) {
                    json_out(['ok' => false, 'error' => 'Arama kalıbı geçersiz'], 422);
                }
                $prepend = preg_replace('/\D/', '', (string) ($postedPattern['prepend'] ?? '')) ?? '';
                $dialPrefix = preg_replace('/\D/', '', (string) ($postedPattern['prefix'] ?? '')) ?? '';
                $match = ast_dial_pattern((string) ($postedPattern['match'] ?? $postedPattern['pattern'] ?? ''));
                $callerId = ast_dial_pattern((string) ($postedPattern['caller_id'] ?? ''));
                if ($match === '') {
                    json_out(['ok' => false, 'error' => ($index + 1) . '. arama kalıbı geçersiz'], 422);
                }
                if (trim((string) ($postedPattern['caller_id'] ?? '')) !== '' && $callerId === '') {
                    json_out(['ok' => false, 'error' => ($index + 1) . '. arayan numara kalıbı geçersiz'], 422);
                }
                $patterns[] = [
                    'prepend' => $prepend,
                    'prefix' => $dialPrefix,
                    'match' => $match,
                    'caller_id' => $callerId,
                    'strip_count' => $dialPrefix === ''
                        ? max(0, (int) ($postedPattern['strip_count'] ?? 0))
                        : strlen($dialPrefix),
                ];
            }
            if (!$patterns) {
                json_out(['ok' => false, 'error' => 'En az bir arama kalıbı zorunlu'], 422);
            }
            $trunks = [];
            foreach ($postedTrunks as $postedTrunk) {
                $trunkId = ast_sanitize_id((string) $postedTrunk);
                if ($trunkId === '' || in_array($trunkId, $trunks, true)) {
                    continue;
                }
                $trunkRow = find_by('trunks', 'id', $trunkId) ?? find_by('pri_spans', 'id', $trunkId);
                if (!$trunkRow || (string) ($trunkRow['dept'] ?? '') !== $dept) {
                    json_out(['ok' => false, 'error' => 'Trunk bu firmaya ait değil: ' . $trunkId], 422);
                }
                $trunks[] = $trunkId;
            }
            if (!$trunks) {
                json_out(['ok' => false, 'error' => 'En az bir trunk zorunlu'], 422);
            }
            $firstPattern = $patterns[0];
            $matchBody = str_starts_with($firstPattern['match'], '_')
                ? substr($firstPattern['match'], 1)
                : $firstPattern['match'];
            $legacyPattern = $firstPattern['prefix'] . $matchBody;
            if (preg_match('/[XZN.!\[]/', $legacyPattern) === 1) {
                $legacyPattern = '_' . $legacyPattern;
            }
            store_upsert('outbound', [
                'id' => $id,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? $legacyPattern)),
                'patterns' => $patterns,
                'trunks' => $trunks,
                'equal_distribution' => !empty($_POST['equal_distribution']),
                'pattern' => $legacyPattern,
                'strip' => (int) $firstPattern['strip_count'],
                'prefix' => (string) $firstPattern['prepend'],
                'trunk' => $trunks[0],
                'pin' => ast_sanitize_id((string) ($_POST['pin'] ?? '')),
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'outbound_reorder':
            $dept = require_dept_id();
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $direction = strtolower((string) ($_POST['direction'] ?? ''));
            if ($id === '' || !in_array($direction, ['up', 'down'], true)) {
                json_out(['ok' => false, 'error' => 'Geçersiz sıralama isteği'], 422);
            }
            $outboundRows = store_read('outbound');
            $targetIndex = null;
            $deptIndexes = [];
            foreach ($outboundRows as $index => $outboundRow) {
                if ((string) ($outboundRow['dept'] ?? '') !== $dept) {
                    continue;
                }
                $deptIndexes[] = $index;
                if ((string) ($outboundRow['id'] ?? '') === $id) {
                    $targetIndex = $index;
                }
            }
            if ($targetIndex === null) {
                json_out(['ok' => false, 'error' => 'Giden arama kuralı bulunamadı'], 404);
            }
            $position = array_search($targetIndex, $deptIndexes, true);
            $swapPosition = $direction === 'up' ? $position - 1 : $position + 1;
            if (!isset($deptIndexes[$swapPosition])) {
                json_out(['ok' => true, 'moved' => false]);
            }
            $swapIndex = $deptIndexes[$swapPosition];
            [$outboundRows[$targetIndex], $outboundRows[$swapIndex]] = [
                $outboundRows[$swapIndex],
                $outboundRows[$targetIndex],
            ];
            store_write('outbound', array_values($outboundRows));
            json_out(array_merge(['ok' => true, 'moved' => true], apply_to_pbx()));

        case 'outbound_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('outbound', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('outbound', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'inbound_save':
            $dept = require_dept_id();
            $id = ast_sanitize_id((string) ($_POST['id'] ?? '')) ?: ($dept . 'in' . substr(bin2hex(random_bytes(3)), 0, 6));
            $did = ast_dial_pattern((string) ($_POST['did'] ?? ''));
            $callerIdRaw = trim((string) ($_POST['caller_id'] ?? ''));
            $callerId = $callerIdRaw === '' ? '' : ast_dial_pattern($callerIdRaw);
            $destType = dest_allowed((string) ($_POST['dest_type'] ?? 'extension'));
            $dest = ast_sanitize_id((string) ($_POST['dest'] ?? ''));
            if ($did === '' || ($dest === '' && $destType !== 'hangup')) {
                json_out(['ok' => false, 'error' => 'Geçerli DID ve hedef zorunlu'], 422);
            }
            if ($callerIdRaw !== '' && $callerId === '') {
                json_out(['ok' => false, 'error' => 'Arayan numara kalıbı geçersiz'], 422);
            }
            foreach (store_read('inbound') as $otherRoute) {
                if (
                    (string) ($otherRoute['id'] ?? '') !== $id
                    && (string) ($otherRoute['dept'] ?? '') === $dept
                    && (string) ($otherRoute['did'] ?? '') === $did
                    && (string) ($otherRoute['caller_id'] ?? '') === $callerId
                ) {
                    json_out([
                        'ok' => false,
                        'error' => 'Aynı DID ve arayan numara kalıbına sahip başka bir gelen kural var',
                    ], 409);
                }
            }
            $recordMode = (string) ($_POST['record_mode'] ?? 'inherit');
            if (!in_array($recordMode, ['inherit', 'force', 'off'], true)) {
                $recordMode = 'inherit';
            }
            store_upsert('inbound', [
                'id' => $id,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? $did)),
                'did' => $did,
                'caller_id' => $callerId,
                'priority' => max(0, min(9999, (int) ($_POST['priority'] ?? 100))),
                'cid_prefix' => str_replace(["\r", "\n"], '', trim((string) ($_POST['cid_prefix'] ?? ''))),
                'alert_info' => str_replace(["\r", "\n"], '', trim((string) ($_POST['alert_info'] ?? ''))),
                'musicclass' => ast_sanitize_id((string) ($_POST['musicclass'] ?? 'default')) ?: 'default',
                'language' => ast_sanitize_id((string) ($_POST['language'] ?? 'tr')) ?: 'tr',
                'signal_ringing' => !empty($_POST['signal_ringing']),
                'pause_before_answer' => max(0, min(30, (int) ($_POST['pause_before_answer'] ?? 0))),
                'privacy_manager' => !empty($_POST['privacy_manager']),
                'record_mode' => $recordMode,
                'dest_type' => $destType,
                'dest' => $dest,
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'inbound_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('inbound', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('inbound', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'queue_missed_followup_save':
            if (!can_page('queue_missed_calls')) {
                json_out(['ok' => false, 'error' => 'Bu raporu düzenleme yetkiniz yok'], 403);
            }
            $dept = require_dept_id();
            $queueLogId = max(0, (int) ($_POST['queue_log_id'] ?? 0));
            $status = trim((string) ($_POST['status'] ?? 'pending'));
            $note = trim((string) ($_POST['note'] ?? ''));
            $contactDirection = trim((string) ($_POST['contact_direction'] ?? 'unknown'));
            $callbackAtInput = trim((string) ($_POST['callback_at'] ?? ''));
            if ($queueLogId <= 0) {
                json_out(['ok' => false, 'error' => 'Kaçan çağrı kaydı geçersiz'], 422);
            }
            if (!in_array($status, ['pending', 'called', 'reached', 'unreachable'], true)) {
                json_out(['ok' => false, 'error' => 'Takip durumu geçersiz'], 422);
            }
            if (!in_array($contactDirection, ['outbound', 'inbound', 'unknown'], true)) {
                json_out(['ok' => false, 'error' => 'Arama yönü geçersiz'], 422);
            }
            if (mb_strlen($note, 'UTF-8') > 2000) {
                json_out(['ok' => false, 'error' => 'Açıklama en fazla 2000 karakter olabilir'], 422);
            }
            $callbackAt = null;
            if ($callbackAtInput !== '') {
                try {
                    $callbackAt = (new DateTimeImmutable($callbackAtInput))->format(DATE_ATOM);
                } catch (Throwable) {
                    json_out(['ok' => false, 'error' => 'Geri arama tarihi geçersiz'], 422);
                }
            }
            $allowedQueueIds = [];
            foreach (scoped('queues') as $queue) {
                if ((string) ($queue['dept'] ?? '') === $dept) {
                    $allowedQueueIds[(string) ($queue['id'] ?? '')] = true;
                }
            }
            $queueLogRows = callcenter_rows(
                "SELECT id,queuename FROM queue_log WHERE id=:id "
                . "AND event IN ('ABANDON','EXITWITHTIMEOUT') LIMIT 1",
                ['id' => $queueLogId]
            );
            $queueLog = $queueLogRows[0] ?? null;
            if (!is_array($queueLog) || !isset($allowedQueueIds[(string) ($queueLog['queuename'] ?? '')])) {
                json_out(['ok' => false, 'error' => 'Kaçan çağrı kaydı bu firmaya ait değil'], 404);
            }
            $pdo = callcenter_pdo();
            if (!$pdo instanceof PDO) {
                json_out(['ok' => false, 'error' => 'Veritabanı bağlantısı kurulamadı'], 503);
            }
            $statement = $pdo->prepare(
                'INSERT INTO callcenter_queue_missed_followups '
                . '(dept_id,queue_log_id,status,note,contact_direction,callback_at,created_by,updated_by) '
                . 'VALUES (:dept,:queue_log_id,:status,:note,:contact_direction,:callback_at,:actor,:actor) '
                . 'ON CONFLICT (dept_id,queue_log_id) DO UPDATE SET '
                . 'status=EXCLUDED.status,note=EXCLUDED.note,contact_direction=EXCLUDED.contact_direction,'
                . 'callback_at=EXCLUDED.callback_at,'
                . 'updated_by=EXCLUDED.updated_by,updated_at=now()'
            );
            $statement->execute([
                'dept' => $dept,
                'queue_log_id' => $queueLogId,
                'status' => $status,
                'note' => $note,
                'contact_direction' => $contactDirection,
                'callback_at' => $callbackAt,
                'actor' => store_actor(),
            ]);
            json_out(['ok' => true, 'message' => 'Takip durumu ve açıklama kaydedildi']);

        case 'queue_save':
            $dept = require_dept_id();
            $postedId = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $oldQueue = $postedId !== '' ? find_by('queues', 'id', $postedId) : null;
            if (!$oldQueue && $postedId !== '') {
                $oldQueue = find_by('queues', 'id', $dept . '-' . $postedId);
            }
            if ($oldQueue) {
                assert_row_scope($oldQueue);
            }
            if (!$oldQueue) {
                try {
                    license_assert_scoped_capacity('callcenter.queues', 1, $dept);
                } catch (RuntimeException $exception) {
                    json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
                }
            }
            $postedQueueNumber = trim((string) ($_POST['exten'] ?? ''));
            if ($oldQueue) {
                $exten = preg_replace('/\D/', '', (string) ($oldQueue['exten'] ?? '')) ?? '';
            } elseif (preg_match('/^[0-9]{2,10}$/D', $postedQueueNumber) === 1) {
                $exten = $postedQueueNumber;
            } else {
                json_out(['ok' => false, 'error' => 'Kuyruk numarası 2-10 haneli rakam olmalıdır'], 422);
            }
            $tenantCode = preg_replace('/\D/', '', dept_code_of($dept)) ?? '';
            if ($tenantCode === '') {
                json_out(['ok' => false, 'error' => 'Tenant kalıcı kodu bulunamadı'], 422);
            }
            $id = $oldQueue
                ? (string) $oldQueue['id']
                : ast_sanitize_id($tenantCode . $exten);
            if (!$oldQueue && find_by('queues', 'id', $id)) {
                json_out(['ok' => false, 'error' => $id . ' kuyruk kimliği zaten kullanılıyor'], 422);
            }
            foreach (store_read('queues') as $registeredQueue) {
                if ((string) ($registeredQueue['dept'] ?? '') === $dept
                    && (string) ($registeredQueue['exten'] ?? '') === $exten
                    && (string) ($registeredQueue['id'] ?? '') !== $id) {
                    json_out([
                        'ok' => false,
                        'error' => $exten . ' kuyruk numarası zaten kayıtlı',
                    ], 422);
                }
            }
            $usages = dial_code_usages($dept, $exten, 'queues', $id);
            if ($usages) {
                json_out(['ok' => false, 'error' => $exten . ' kodu kullanılıyor: ' . implode(', ', $usages)], 422);
            }
            $members = $_POST['members'] ?? [];
            if (!is_array($members)) {
                $members = array_filter(array_map('trim', explode(',', (string) $members)));
            }
            $normalizedMembers = [];
            foreach ($members as $member) {
                $rawMember = trim((string) $member);
                if (preg_match('/^(?:[0-9]{2,20}|[0-9]{7,20}#)$/D', $rawMember) !== 1) {
                    json_out([
                        'ok' => false,
                        'error' => 'Kuyruk üyesi yalnız rakam veya dış numara için sonda # içerebilir: ' . $rawMember,
                    ], 422);
                }
                $normalizedMember = normalize_group_member($rawMember);
                if ($normalizedMember !== '') {
                    $normalizedMembers[] = $normalizedMember;
                }
            }
            $members = array_values(array_unique($normalizedMembers));
            $postedPenalties = json_decode((string) ($_POST['member_penalties_json'] ?? '[]'), true);
            $penaltyByMember = [];
            if (is_array($postedPenalties)) {
                foreach ($postedPenalties as $penaltyRow) {
                    if (!is_array($penaltyRow)) {
                        continue;
                    }
                    $penaltyMember = normalize_group_member((string) ($penaltyRow['member'] ?? ''));
                    if ($penaltyMember !== '' && in_array($penaltyMember, $members, true)) {
                        $penaltyByMember[$penaltyMember] = max(
                            1,
                            min(99, (int) ($penaltyRow['penalty'] ?? 1))
                        );
                    }
                }
            }
            $memberPenalties = array_map(
                static fn(string $member): array => [
                    'member' => $member,
                    'penalty' => (int) ($penaltyByMember[$member] ?? 1),
                ],
                $members
            );
            $strategy = ast_sanitize_id((string) ($_POST['strategy'] ?? 'ringall')) ?: 'ringall';
            if (!array_key_exists($strategy, ring_strategies())) {
                $strategy = 'ringall';
            }
            $joinempty = (string) ($_POST['joinempty'] ?? 'yes');
            if (!in_array($joinempty, ['yes', 'no', 'strict'], true)) {
                $joinempty = 'yes';
            }
            $leavewhenempty = (string) ($_POST['leavewhenempty'] ?? 'no');
            if (!in_array($leavewhenempty, ['yes', 'no', 'strict'], true)) {
                $leavewhenempty = 'no';
            }
            $autopause = (string) ($_POST['autopause'] ?? 'no');
            if (!in_array($autopause, ['yes', 'no', 'all'], true)) {
                $autopause = 'no';
            }
            $holdtime = (string) ($_POST['announce_holdtime'] ?? 'no');
            if (!in_array($holdtime, ['yes', 'no', 'once'], true)) {
                $holdtime = 'no';
            }
            $round = (int) ($_POST['announce_round_seconds'] ?? 10);
            if (!in_array($round, [0, 5, 10, 15, 20, 30], true)) {
                $round = 10;
            }
            $announce = normalize_sound_name((string) ($_POST['announce'] ?? ''));
            $periodicAnnounce = normalize_sound_name((string) ($_POST['periodic_announce'] ?? ''));
            if (!tenant_sound_allowed($dept, $announce) || !tenant_sound_allowed($dept, $periodicAnnounce)) {
                json_out(['ok' => false, 'error' => 'Seçilen ses bu firmaya ait değil'], 422);
            }
            $recordFormat = strtolower((string) ($_POST['record_format'] ?? 'wav'));
            if (!in_array($recordFormat, ['wav', 'gsm', 'ulaw'], true)) {
                $recordFormat = 'wav';
            }
            $missedCallEmails = preg_split(
                '/[\s,;]+/',
                mb_strtolower(trim((string) ($_POST['missed_call_emails'] ?? '')), 'UTF-8'),
                -1,
                PREG_SPLIT_NO_EMPTY
            ) ?: [];
            $missedCallEmails = array_values(array_unique($missedCallEmails));
            if (count($missedCallEmails) > 50) {
                json_out(['ok' => false, 'error' => 'Bir kuyruk için en fazla 50 e-posta alıcısı tanımlanabilir'], 422);
            }
            foreach ($missedCallEmails as $email) {
                if (mb_strlen($email, 'UTF-8') > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    json_out(['ok' => false, 'error' => 'Geçersiz bildirim e-posta adresi: ' . $email], 422);
                }
            }
            $missedCallFromName = trim((string) ($_POST['missed_call_from_name'] ?? 'Astera Santral ve Callcenter'));
            $missedCallSubject = trim((string) (
                $_POST['missed_call_subject_template']
                ?? '[Astera Santral ve Callcenter] Kaçan çağrı - {kuyruk}'
            ));
            $missedCallBody = trim((string) (
                $_POST['missed_call_body_template']
                ?? "Astera Santral ve Callcenter\n\nKaçan çağrı bildirimi\n\n"
                    . "Kuyruk Adı: {kuyruk}\nNumara: {numara}\nTarih / Saat: {tarih} {saat}\n"
                    . "Kaçtığı Sıra: {sira}\nBekleme Süresi: {bekleme} sn\nSantral: {santral}"
            ));
            if ($missedCallFromName === '' || mb_strlen($missedCallFromName, 'UTF-8') > 160
                || preg_match('/[\r\n]/', $missedCallFromName)) {
                json_out(['ok' => false, 'error' => 'Mail gönderen adı 1-160 karakter olmalıdır'], 422);
            }
            if ($missedCallSubject === '' || mb_strlen($missedCallSubject, 'UTF-8') > 500
                || preg_match('/[\r\n]/', $missedCallSubject)) {
                json_out(['ok' => false, 'error' => 'Mail konusu 1-500 karakter olmalıdır'], 422);
            }
            if ($missedCallBody === '' || mb_strlen($missedCallBody, 'UTF-8') > 8000) {
                json_out(['ok' => false, 'error' => 'Mail içeriği 1-8000 karakter olmalıdır'], 422);
            }
            $mohFile = trim((string) ($_POST['moh_file'] ?? ''));
            $musicClass = dept_code_of($dept);
            if ($mohFile !== '') {
                $mohSync = pbx_sync_moh_selection($dept, $mohFile);
                if (empty($mohSync['ok'])) {
                    json_out([
                        'ok' => false,
                        'error' => (string) ($mohSync['output'] ?? 'Bekleme müziği seçilemedi'),
                    ], 422);
                }
                $musicClass = (string) ($mohSync['class'] ?? $musicClass);
            }
            store_upsert('queues', [
                'id' => $id,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? ('Kuyruk ' . $exten))),
                'language' => ast_sanitize_id((string) ($_POST['language'] ?? 'tr')) ?: 'tr',
                'record' => !empty($_POST['record']),
                'record_format' => $recordFormat,
                'exten' => $exten,
                'strategy' => $strategy,
                'timeout' => max(5, (int) ($_POST['timeout'] ?? 20)),
                'retry' => max(1, min(60, (int) ($_POST['retry'] ?? 5))),
                'wrapuptime' => max(0, (int) ($_POST['wrapuptime'] ?? 5)),
                'maxlen' => max(0, (int) ($_POST['maxlen'] ?? 0)),
                'queue_timeout' => max(0, min(86400, (int) ($_POST['queue_timeout'] ?? 300))),
                'servicelevel' => max(1, min(86400, (int) ($_POST['servicelevel'] ?? 60))),
                'weight' => max(0, min(100, (int) ($_POST['weight'] ?? 0))),
                'memberdelay' => max(0, min(60, (int) ($_POST['memberdelay'] ?? 0))),
                'musicclass' => $musicClass,
                'moh_file' => $mohFile,
                'cid_prefix' => trim((string) ($_POST['cid_prefix'] ?? '')),
                'joinempty' => $joinempty,
                'leavewhenempty' => $leavewhenempty,
                'ringinuse' => !empty($_POST['ringinuse']),
                'autofill' => !empty($_POST['autofill']),
                'autopause' => $autopause,
                'autopausebusy' => !empty($_POST['autopausebusy']),
                'autopausenoanswer' => !empty($_POST['autopausenoanswer']),
                'autopauseunavailable' => !empty($_POST['autopauseunavailable']),
                'autopausedelay' => max(0, min(3600, (int) ($_POST['autopausedelay'] ?? 0))),
                'timeoutrestart' => !empty($_POST['timeoutrestart']),
                'shared_lastcall' => !empty($_POST['shared_lastcall']),
                'caller_transfer' => !empty($_POST['caller_transfer']),
                'agent_transfer' => !empty($_POST['agent_transfer']),
                'announce' => $announce,
                'announce_position' => !empty($_POST['announce_position']),
                'announce_frequency' => max(0, min(3600, (int) ($_POST['announce_frequency'] ?? 60))),
                'announce_position_startdelay' => max(
                    0,
                    min(3600, (int) ($_POST['announce_position_startdelay'] ?? 60))
                ),
                'min_announce_frequency' => max(0, min(3600, (int) ($_POST['min_announce_frequency'] ?? 15))),
                'announce_holdtime' => $holdtime,
                'announce_round_seconds' => $round,
                'announce_position_limit' => max(0, min(999, (int) ($_POST['announce_position_limit'] ?? 0))),
                'periodic_announce' => $periodicAnnounce,
                'periodic_announce_frequency' => max(0, min(86400, (int) ($_POST['periodic_announce_frequency'] ?? 60))),
                'relative_periodic_announce' => !empty($_POST['relative_periodic_announce']),
                'announce_to_first_user' => !empty($_POST['announce_to_first_user']),
                'reportholdtime' => !empty($_POST['reportholdtime']),
                'timeout_type' => dest_allowed((string) ($_POST['timeout_type'] ?? 'hangup')),
                'timeout_dest' => ast_sanitize_id((string) ($_POST['timeout_dest'] ?? '')),
                'members' => array_values($members),
                'member_penalties' => array_values($memberPenalties),
                'dial_aliases' => array_values((array) ($oldQueue['dial_aliases'] ?? [])),
            ], 'id');
            $existingMissedCallEmails = array_column(callcenter_rows(
                'SELECT email FROM callcenter_queue_notification_recipients '
                . 'WHERE dept_id=:dept AND queue_id=:queue AND active ORDER BY email',
                ['dept' => $dept, 'queue' => $id]
            ), 'email');
            sort($existingMissedCallEmails);
            $sortedMissedCallEmails = $missedCallEmails;
            sort($sortedMissedCallEmails);
            if ($existingMissedCallEmails !== $sortedMissedCallEmails) {
                $recipientStatements = [[
                    'DELETE FROM callcenter_queue_notification_recipients '
                    . 'WHERE dept_id=:dept AND queue_id=:queue',
                    ['dept' => $dept, 'queue' => $id],
                ]];
                foreach ($sortedMissedCallEmails as $email) {
                    $recipientStatements[] = [
                        'INSERT INTO callcenter_queue_notification_recipients '
                        . '(dept_id,queue_id,email,active) VALUES (:dept,:queue,:email,TRUE)',
                        ['dept' => $dept, 'queue' => $id, 'email' => $email],
                    ];
                }
                callcenter_execute_batch($recipientStatements);
            }
            callcenter_execute(
                'INSERT INTO callcenter_queue_settings '
                . '(dept_id,queue_id,missed_call_from_name,missed_call_subject_template,missed_call_body_template) '
                . 'VALUES (:dept,:queue,:from_name,:subject,:body) '
                . 'ON CONFLICT (dept_id,queue_id) DO UPDATE SET '
                . 'missed_call_from_name=EXCLUDED.missed_call_from_name,'
                . 'missed_call_subject_template=EXCLUDED.missed_call_subject_template,'
                . 'missed_call_body_template=EXCLUDED.missed_call_body_template,updated_at=now()',
                [
                    'dept' => $dept,
                    'queue' => $id,
                    'from_name' => $missedCallFromName,
                    'subject' => $missedCallSubject,
                    'body' => $missedCallBody,
                ]
            );
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'queue_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('queues', 'id', $id);
            if ($row) {
                assert_row_scope($row);
                callcenter_execute(
                    'DELETE FROM callcenter_queue_notification_recipients '
                    . 'WHERE dept_id=:dept AND queue_id=:queue',
                    ['dept' => (string) ($row['dept'] ?? ''), 'queue' => $id]
                );
                callcenter_execute(
                    'DELETE FROM callcenter_queue_settings WHERE dept_id=:dept AND queue_id=:queue',
                    ['dept' => (string) ($row['dept'] ?? ''), 'queue' => $id]
                );
            }
            store_delete('queues', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'ringgroup_save':
            $dept = require_dept_id();
            $postedId = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $existing = $postedId !== '' ? find_by('ringgroups', 'id', $postedId) : null;
            if (!$existing && $postedId !== '' && !str_starts_with($postedId, $dept . '-')) {
                $existing = find_by('ringgroups', 'id', $dept . '-' . $postedId);
            }
            if ($existing) {
                assert_row_scope($existing);
                $id = (string) ($existing['id'] ?? '');
            } else {
                $id = '';
                try {
                    license_assert_scoped_capacity('callcenter.ringgroups', 1, $dept);
                } catch (RuntimeException $exception) {
                    json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
                }
            }
            $postedRingNumber = trim((string) ($_POST['exten'] ?? ''));
            if ($existing) {
                $exten = preg_replace('/\D/', '', (string) ($existing['exten'] ?? '')) ?? '';
            } elseif (preg_match('/^[0-9]{2,10}$/D', $postedRingNumber) === 1) {
                $exten = $postedRingNumber;
            } else {
                json_out(['ok' => false, 'error' => 'Ring grup numarası 2-10 haneli rakam olmalıdır'], 422);
            }
            $tenantCode = preg_replace('/\D/', '', dept_code_of($dept)) ?? '';
            if ($tenantCode === '') {
                json_out(['ok' => false, 'error' => 'Tenant kalıcı kodu bulunamadı'], 422);
            }
            if ($id === '') {
                $id = ast_sanitize_id($tenantCode . $exten);
            }
            if (!$existing && find_by('ringgroups', 'id', $id)) {
                json_out(['ok' => false, 'error' => $id . ' ring grup kimliği zaten kullanılıyor'], 422);
            }
            foreach (store_read('ringgroups') as $registeredGroup) {
                if ((string) ($registeredGroup['dept'] ?? '') === $dept
                    && (string) ($registeredGroup['exten'] ?? '') === $exten
                    && (string) ($registeredGroup['id'] ?? '') !== $id) {
                    json_out([
                        'ok' => false,
                        'error' => $exten . ' ring grup numarası zaten kayıtlı',
                    ], 422);
                }
            }
            $usages = dial_code_usages($dept, $exten, 'ringgroups', $id);
            if ($usages) {
                json_out(['ok' => false, 'error' => $exten . ' kodu kullanılıyor: ' . implode(', ', $usages)], 422);
            }
            $members = $_POST['members'] ?? [];
            if (!is_array($members)) {
                $members = array_filter(array_map('trim', explode(',', (string) $members)));
            }
            $allowedMembers = [];
            foreach (store_read('extensions') as $extension) {
                if ((string) ($extension['dept'] ?? '') === $dept) {
                    $allowedMembers[] = (string) ($extension['exten'] ?? '');
                }
            }
            $members = array_values(array_unique(array_filter(array_map(
                static fn ($member) => normalize_group_member((string) $member),
                $members
            ))));
            foreach ($members as $member) {
                if (!group_member_is_external($member) && !in_array($member, $allowedMembers, true)) {
                    json_out([
                        'ok' => false,
                        'error' => 'Ring grup üyesi geçersiz veya bu firmada kayıtlı değil: ' . $member,
                    ], 422);
                }
            }
            if (!$members) {
                json_out(['ok' => false, 'error' => 'Seçilen firmaya ait en az bir abone seçin']);
            }
            $postedPriorities = json_decode((string) ($_POST['member_priorities_json'] ?? '[]'), true);
            $priorityByMember = [];
            if (is_array($postedPriorities)) {
                foreach ($postedPriorities as $priorityRow) {
                    if (!is_array($priorityRow)) {
                        continue;
                    }
                    $priorityMember = normalize_group_member((string) ($priorityRow['member'] ?? ''));
                    if ($priorityMember !== '' && in_array($priorityMember, $members, true)) {
                        $priorityByMember[$priorityMember] = max(
                            1,
                            min(99, (int) ($priorityRow['priority'] ?? 1))
                        );
                    }
                }
            }
            $memberPriorities = array_map(
                static fn(string $member): array => [
                    'member' => $member,
                    'priority' => (int) ($priorityByMember[$member] ?? 1),
                ],
                $members
            );
            $recordFormat = strtolower((string) ($_POST['record_format'] ?? 'wav'));
            if (!in_array($recordFormat, ['wav', 'gsm', 'ulaw'], true)) {
                $recordFormat = 'wav';
            }
            $announcement = normalize_sound_name((string) ($_POST['announcement'] ?? ''));
            if (!tenant_sound_allowed($dept, $announcement)) {
                json_out(['ok' => false, 'error' => 'Seçilen ses bu firmaya ait değil'], 422);
            }
            $mohFile = trim((string) ($_POST['moh_file'] ?? ''));
            $musicClass = dept_code_of($dept);
            if ($mohFile !== '') {
                $mohSync = pbx_sync_moh_selection($dept, $mohFile);
                if (empty($mohSync['ok'])) {
                    json_out([
                        'ok' => false,
                        'error' => (string) ($mohSync['output'] ?? 'Bekleme müziği seçilemedi'),
                    ], 422);
                }
                $musicClass = (string) ($mohSync['class'] ?? $musicClass);
            }
            store_upsert('ringgroups', [
                'id' => $id,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? $exten)),
                'description' => trim((string) ($_POST['description'] ?? '')),
                'language' => ast_sanitize_id((string) ($_POST['language'] ?? 'tr')) ?: 'tr',
                'exten' => $exten,
                'strategy' => ($_POST['strategy'] ?? 'ringall') === 'hunt' ? 'hunt' : 'ringall',
                'ring_time' => max(5, (int) ($_POST['ring_time'] ?? 20)),
                'confirm_calls' => !empty($_POST['confirm_calls']),
                'announcement' => $announcement,
                'music_class' => $musicClass,
                'moh_file' => $mohFile,
                'cid_prefix' => trim((string) ($_POST['cid_prefix'] ?? '')),
                'skip_busy' => !empty($_POST['skip_busy']),
                'record' => !empty($_POST['record']),
                'record_format' => $recordFormat,
                'timeout' => max(5, (int) ($_POST['timeout'] ?? 25)),
                'timeout_type' => dest_allowed((string) ($_POST['timeout_type'] ?? 'hangup')),
                'timeout_dest' => ast_sanitize_id((string) ($_POST['timeout_dest'] ?? '')),
                'members' => array_values($members),
                'member_priorities' => array_values($memberPriorities),
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'ringgroup_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('ringgroups', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('ringgroups', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'recordings':
            if (!panel_user_can_listen_recordings()) {
                json_out(['ok' => false, 'error' => 'Ses kaydı dinleme yetkiniz yok'], 403);
            }
            json_out(['ok' => true, 'files' => pbx_recordings(current_dept_id())]);

        case 'visual_ivr_open':
            $dept = require_dept_id();
            $projectId = (int) ($_POST['project_id'] ?? 0);
            $versionId = (int) ($_POST['version_id'] ?? 0);
            $contextKey = trim((string) ($_POST['context_key'] ?? ''));
            if ($contextKey !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $contextKey) !== 1) {
                throw new InvalidArgumentException('Context kimliği geçersiz');
            }
            $versions = visual_ivr_versions($dept, $projectId);
            $document = $versions
                ? visual_ivr_load_document($dept, $projectId, $versionId > 0 ? $versionId : null)
                : null;
            if ($contextKey !== '') {
                $authorized = $document && array_filter(
                    $document['document']['contexts'] ?? [],
                    static fn(array $context): bool => ($context['key'] ?? '') === $contextKey
                );
                if (!$authorized) {
                    throw new RuntimeException('Context bu tenant/proje sürümünde bulunamadı');
                }
            }
            json_out([
                'ok' => true,
                'document' => $document,
                'versions' => $versions,
                'inventory' => visual_ivr_inventory($dept),
            ]);

        case 'visual_ivr_versions':
            $dept = require_dept_id();
            json_out(['ok' => true, 'versions' => visual_ivr_versions($dept, (int) ($_POST['project_id'] ?? 0))]);

        case 'visual_ivr_save':
            $dept = require_dept_id();
            $result = visual_ivr_save_document(
                $dept,
                (int) ($_POST['project_id'] ?? 0),
                visual_ivr_decode_document((string) ($_POST['document'] ?? $_POST['graph'] ?? '')),
                (string) ($_POST['title'] ?? '')
            );
            json_out(['ok' => true, 'version' => $result, 'message' => 'Yeni değişmez sürüm kaydedildi']);

        case 'ivr_save':
            $dept = require_dept_id();
            $local = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $existing = $local !== '' ? find_by('ivrs', 'id', $local) : null;
            if (!$existing && $local !== '' && !str_starts_with($local, $dept . '-')) {
                $existing = find_by('ivrs', 'id', $dept . '-' . $local);
            }
            if ($existing) {
                assert_row_scope($existing);
                $id = (string) ($existing['id'] ?? '');
            } else {
                $id = '';
                try {
                    license_assert_scoped_capacity('ivr.enabled', 1, $dept);
                } catch (RuntimeException $exception) {
                    json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
                }
            }
            $exten = preg_replace('/\D/', '', (string) ($existing['exten'] ?? '')) ?? '';
            if ($exten === '') {
                $exten = next_available_dial_code($dept);
            }
            if ($exten === '') {
                json_out(['ok' => false, 'error' => '8500-9999 aralığında kullanılabilir IVR numarası kalmadı'], 422);
            }
            $usages = dial_code_usages($dept, $exten, 'ivrs', $id);
            if ($usages) {
                json_out(['ok' => false, 'error' => $exten . ' kodu kullanılıyor: ' . implode(', ', $usages)], 422);
            }
            if ($id === '') {
                $id = $dept . '-ivr-' . $exten;
            }
            $digits = json_decode((string) ($_POST['digits_json'] ?? '{}'), true);
            if (!is_array($digits)) {
                $digits = [];
            }
            $validatedDigits = [];
            foreach ($digits as $digit => $target) {
                $digit = trim((string) $digit);
                if (!preg_match('/^[0-9*#]{1,4}$/', $digit)) {
                    json_out(['ok' => false, 'error' => 'IVR tuşlaması 1-4 haneli; yalnızca 0-9, * ve # olabilir'], 422);
                }
                if (isset($validatedDigits[$digit])) {
                    json_out(['ok' => false, 'error' => 'Aynı IVR tuşlaması birden fazla kullanılamaz: ' . $digit], 422);
                }
                $targetType = dest_allowed((string) ($target['type'] ?? 'hangup'));
                $targetDest = ast_sanitize_id((string) ($target['dest'] ?? ''));
                if (!dest_belongs_to_dept($dept, $targetType, $targetDest)) {
                    json_out(['ok' => false, 'error' => $digit . ' tuşunun hedefi bu firmaya ait değil'], 422);
                }
                $validatedDigits[$digit] = ['type' => $targetType, 'dest' => $targetDest];
                if (count($validatedDigits) > 50) {
                    json_out(['ok' => false, 'error' => 'En fazla 50 IVR tuşlaması eklenebilir'], 422);
                }
            }
            $blockedExtensions = json_decode((string) ($_POST['blocked_extensions_json'] ?? '[]'), true);
            if (!is_array($blockedExtensions)) {
                $blockedExtensions = [];
            }
            $deptExtensions = [];
            foreach (store_read('extensions') as $extension) {
                if ((string) ($extension['dept'] ?? '') === $dept) {
                    $number = ast_sanitize_id((string) ($extension['exten'] ?? ''));
                    if ($number !== '') {
                        $deptExtensions[$number] = true;
                    }
                }
            }
            $blockedExtensions = array_values(array_unique(array_filter(
                array_map(static fn($number) => ast_sanitize_id((string) $number), $blockedExtensions),
                static fn(string $number): bool => isset($deptExtensions[$number])
            )));
            $blockedType = ast_sanitize_id((string) ($_POST['blocked_type'] ?? 'hangup')) ?: 'hangup';
            $blockedDest = ast_sanitize_id((string) ($_POST['blocked_dest'] ?? ''));
            if ($blockedExtensions && !dest_belongs_to_dept($dept, $blockedType, $blockedDest)) {
                json_out(['ok' => false, 'error' => 'Yasaklı dahili hedefi bu firmaya ait değil'], 422);
            }
            $sound = normalize_sound_name((string) ($_POST['sound'] ?? 'hello-world')) ?: 'hello-world';
            if (!tenant_sound_allowed($dept, $sound)) {
                json_out(['ok' => false, 'error' => 'Seçilen ses bu firmaya ait değil'], 422);
            }
            $timeoutType = dest_allowed((string) ($_POST['timeout_type'] ?? 'hangup'));
            $timeoutDest = ast_sanitize_id((string) ($_POST['timeout_dest'] ?? ''));
            if (!dest_belongs_to_dept($dept, $timeoutType, $timeoutDest)) {
                json_out(['ok' => false, 'error' => 'Zaman aşımı hedefi bu firmaya ait değil'], 422);
            }
            $invalidTypeRaw = (string) ($_POST['invalid_type'] ?? 'repeat');
            $invalidType = $invalidTypeRaw === 'repeat' ? 'repeat' : dest_allowed($invalidTypeRaw);
            $invalidDest = ast_sanitize_id((string) ($_POST['invalid_dest'] ?? ''));
            if ($invalidType !== 'repeat' && !dest_belongs_to_dept($dept, $invalidType, $invalidDest)) {
                json_out(['ok' => false, 'error' => 'Geçersiz tuşlama hedefi bu firmaya ait değil'], 422);
            }
            $ivrRow = [
                'id' => $id,
                'dept' => $dept,
                'exten' => $exten,
                'name' => trim((string) ($_POST['name'] ?? $exten)),
                'language' => ast_sanitize_id((string) ($_POST['language'] ?? 'tr')) ?: 'tr',
                'sound' => $sound,
                'response_timeout' => max(1, min(60, (int) ($_POST['response_timeout'] ?? 6))),
                'timeout_type' => $timeoutType,
                'timeout_dest' => $timeoutDest,
                'invalid_type' => $invalidType,
                'invalid_dest' => $invalidDest,
                'direct_dial' => !empty($_POST['direct_dial']),
                'blocked_extensions' => $blockedExtensions,
                'blocked_type' => $blockedType,
                'blocked_dest' => $blockedDest,
                'digits' => $validatedDigits,
            ];
            if ($existing) {
                $changed = false;
                foreach ($ivrRow as $field => $value) {
                    if (
                        json_encode($existing[$field] ?? null, JSON_UNESCAPED_UNICODE)
                        !== json_encode($value, JSON_UNESCAPED_UNICODE)
                    ) {
                        $changed = true;
                        break;
                    }
                }
                if (!$changed) {
                    json_out([
                        'ok' => true,
                        'unchanged' => true,
                        'pending' => false,
                        'pending_count' => store_pending_count(),
                        'output' => 'Değişiklik yapılmadı.',
                    ]);
                }
            }
            store_upsert('ivrs', $ivrRow, 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'ivr_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('ivrs', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('ivrs', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'time_save':
            $dept = require_dept_id();
            $local = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            if ($local === '') {
                for ($sequence = 1; $sequence <= 9999; $sequence++) {
                    $candidate = $dept . '-mesai-' . str_pad((string) $sequence, 3, '0', STR_PAD_LEFT);
                    if (!find_by('timeconditions', 'id', $candidate)) {
                        $local = $candidate;
                        break;
                    }
                }
                if ($local === '') {
                    json_out(['ok' => false, 'error' => 'Otomatik zaman koşulu kodu üretilemedi'], 500);
                }
            }
            $id = str_starts_with($local, $dept . '-') ? $local : ($dept . '-' . $local);
            $rulesInput = json_decode((string) ($_POST['rules_json'] ?? '[]'), true);
            $rules = [];
            $validDays = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
            foreach (is_array($rulesInput) ? array_slice($rulesInput, 0, 30) : [] as $rule) {
                $start = (string) ($rule['start'] ?? '');
                $end = (string) ($rule['end'] ?? '');
                $days = array_values(array_intersect($validDays, (array) ($rule['days'] ?? [])));
                if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end) || !$days) {
                    continue;
                }
                $rules[] = [
                    'name' => trim((string) ($rule['name'] ?? 'Çalışma aralığı')),
                    'start' => $start,
                    'end' => $end,
                    'days' => $days,
                ];
            }
            if (!$rules) {
                json_out(['ok' => false, 'error' => 'En az bir çalışma aralığı ve gün seçmelisiniz'], 422);
            }
            $exceptionsInput = json_decode((string) ($_POST['exceptions_json'] ?? '[]'), true);
            $exceptions = [];
            foreach (is_array($exceptionsInput) ? array_slice($exceptionsInput, 0, 100) : [] as $exception) {
                $from = (string) ($exception['from'] ?? '');
                $to = (string) ($exception['to'] ?? $from);
                $time = (string) ($exception['time'] ?? '00:00-23:59');
                $fromDate = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
                $toDate = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
                if (!$fromDate || !$toDate || $toDate < $fromDate || $fromDate->diff($toDate)->days > 366
                    || !preg_match('/^\d{2}:\d{2}-\d{2}:\d{2}$/', $time)) {
                    json_out(['ok' => false, 'error' => 'Özel tarih veya saat aralığı geçersiz'], 422);
                }
                $exceptions[] = [
                    'name' => trim((string) ($exception['name'] ?? 'Özel tarih')),
                    'from' => $from,
                    'to' => $to,
                    'state' => ($exception['state'] ?? 'closed') === 'open' ? 'open' : 'closed',
                    'time' => $time,
                ];
            }
            $timezone = (string) ($_POST['timezone'] ?? 'Europe/Istanbul');
            if (!in_array($timezone, ['Europe/Istanbul', 'UTC', 'Europe/London', 'Europe/Berlin'], true)) {
                $timezone = 'Europe/Istanbul';
            }
            $legacyDays = implode('&', $rules[0]['days']);
            $trueType = ast_sanitize_id((string) ($_POST['true_type'] ?? 'hangup')) ?: 'hangup';
            $trueDest = ast_sanitize_id((string) ($_POST['true_dest'] ?? ''));
            $falseType = ast_sanitize_id((string) ($_POST['false_type'] ?? 'hangup')) ?: 'hangup';
            $falseDest = ast_sanitize_id((string) ($_POST['false_dest'] ?? ''));
            if (!dest_belongs_to_dept($dept, $trueType, $trueDest)
                || !dest_belongs_to_dept($dept, $falseType, $falseDest)) {
                json_out(['ok' => false, 'error' => 'Zaman koşulu hedefi seçili firmaya ait değil'], 422);
            }
            $name = trim((string) ($_POST['name'] ?? ''));
            store_upsert('timeconditions', [
                'id' => $id,
                'dept' => $dept,
                'name' => $name !== '' ? $name : $local,
                'timezone' => $timezone,
                'rules' => $rules,
                'exceptions' => $exceptions,
                'turkey_holidays' => !empty($_POST['turkey_holidays']),
                'turkey_half_days' => !empty($_POST['turkey_half_days']),
                'time' => $rules[0]['start'] . '-' . $rules[0]['end'],
                'days' => $legacyDays,
                'true_type' => $trueType,
                'true_dest' => $trueDest,
                'false_type' => $falseType,
                'false_dest' => $falseDest,
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'time_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('timeconditions', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('timeconditions', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'announcement_save':
            $dept = require_dept_id();
            $local = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            if ($local === '') {
                json_out(['ok' => false, 'error' => 'Kod zorunlu']);
            }
            $id = str_starts_with($local, $dept . '-') ? $local : ($dept . '-' . $local);
            $sound = normalize_sound_name((string) ($_POST['sound'] ?? 'hello-world')) ?: 'hello-world';
            if (!tenant_sound_allowed($dept, $sound)) {
                json_out(['ok' => false, 'error' => 'Seçilen ses bu firmaya ait değil'], 422);
            }
            store_upsert('announcements', [
                'id' => $id,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? $local)),
                'language' => ast_sanitize_id((string) ($_POST['language'] ?? 'tr')) ?: 'tr',
                'sound' => $sound,
                'dest_type' => ast_sanitize_id((string) ($_POST['dest_type'] ?? 'hangup')) ?: 'hangup',
                'dest' => ast_sanitize_id((string) ($_POST['dest'] ?? '')),
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'announcement_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('announcements', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('announcements', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'conference_save':
            $dept = require_dept_id();
            $local = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $exten = preg_replace('/\D/', '', (string) ($_POST['exten'] ?? '')) ?? '';
            if ($local === '' || $exten === '') {
                json_out(['ok' => false, 'error' => 'Kod ve dahili zorunlu']);
            }
            $id = str_starts_with($local, $dept . '-') ? $local : ($dept . '-' . $local);
            $recordFormat = strtolower((string) ($_POST['record_format'] ?? 'wav'));
            if (!in_array($recordFormat, ['wav', 'gsm', 'ulaw'], true)) {
                $recordFormat = 'wav';
            }
            store_upsert('conferences', [
                'id' => $id,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? $local)),
                'exten' => $exten,
                'pin' => ast_sanitize_id((string) ($_POST['pin'] ?? '')),
                'record' => !empty($_POST['record']),
                'record_format' => $recordFormat,
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'conference_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('conferences', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('conferences', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'blacklist_save':
            $dept = require_dept_id();
            $number = preg_replace('/\D+/', '', (string) ($_POST['number'] ?? '')) ?? '';
            if (strlen($number) < 3) {
                json_out(['ok' => false, 'error' => 'Numara çok kısa']);
            }
            store_upsert('blacklist', [
                'id' => $dept . '-' . $number,
                'dept' => $dept,
                'number' => $number,
                'name' => trim((string) ($_POST['name'] ?? $number)),
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'blacklist_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('blacklist', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('blacklist', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'bulk_extensions':
            $dept = require_dept_id();
            $start = (int) ($_POST['start'] ?? 0);
            $end = (int) ($_POST['end'] ?? 0);
            $requestedTechnology = strtolower(trim((string) ($_POST['technology'] ?? 'pjsip')));
            if (!in_array($requestedTechnology, ['pjsip', 'dahdi', 'custom', 'alcatel_ip'], true)) {
                json_out(['ok' => false, 'error' => 'Geçersiz abone bağlantı türü'], 422);
            }
            $alcatelIp = $requestedTechnology === 'alcatel_ip';
            $technology = $alcatelIp ? 'custom' : $requestedTechnology;
            $authSameAsSip = !empty($_POST['auth_same_as_sip']);
            $pass = trim((string) ($_POST['password'] ?? ''));
            if ($start < 100 || $end < $start || ($end - $start + 1) > 50) {
                json_out(['ok' => false, 'error' => 'Aralık 100+ ve en fazla 50 dahili']);
            }
            if ($technology === 'pjsip' && $pass === '') {
                $pass = 'Ast!' . bin2hex(random_bytes(6));
            }
            if ($technology === 'pjsip' && strlen($pass) < 8) {
                json_out(['ok' => false, 'error' => 'Abone parolası en az 8 karakter olmalıdır'], 422);
            }
            $dahdiGroup = null;
            if ($technology === 'dahdi') {
                $submittedGroup = trim((string) ($_POST['dahdi_group'] ?? ''));
                $groupMatch = [];
                if (preg_match('/^g?([0-9]{1,2})$/iD', $submittedGroup, $groupMatch) !== 1) {
                    json_out(['ok' => false, 'error' => 'DAHDI grubunu 2 veya g2 biçiminde girin'], 422);
                }
                $dahdiGroup = (int) $groupMatch[1];
                if ($dahdiGroup > 63) {
                    json_out(['ok' => false, 'error' => 'DAHDI grubu 0-63 arasında olmalıdır'], 422);
                }
            }
            $customTemplate = trim((string) ($_POST['custom_dial_template'] ?? ''));
            if ($alcatelIp) {
                $customTrunkId = trim((string) ($_POST['custom_trunk_id'] ?? ''));
                $customTrunk = find_by('trunks', 'id', $customTrunkId);
                if (
                    $customTrunkId === ''
                    || !$customTrunk
                    || (string) ($customTrunk['dept'] ?? '') !== $dept
                ) {
                    json_out(['ok' => false, 'error' => 'Geçerli bir Alcatel-IP trunk seçin'], 422);
                }
                if (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,79}$/D', $customTrunkId) !== 1) {
                    json_out(['ok' => false, 'error' => 'Trunk kimliği custom kanal için uygun değil'], 422);
                }
                $customTemplate = 'PJSIP/{exten}@' . $customTrunkId;
            }
            if (
                $technology === 'custom'
                && !str_contains($customTemplate, '{exten}')
                && preg_match('/xxx/i', $customTemplate) !== 1
            ) {
                json_out([
                    'ok' => false,
                    'error' => 'Custom Trunk şablonunda xxx veya {exten} bulunmalıdır',
                ], 422);
            }
            $extensionRows = store_read('extensions');
            $existingIds = array_fill_keys(array_map(
                static fn($row) => (string) ($row['id'] ?? ''),
                $extensionRows
            ), true);
            $existingAuthUsers = array_fill_keys(array_filter(array_map(
                static fn($row) => ast_sanitize_id((string) ($row['authuser'] ?? '')),
                $extensionRows
            )), true);
            $startPosition = count($extensionRows);
            $newRows = [];
            $newCount = 0;
            for ($n = $start; $n <= $end; $n++) {
                if (!isset($existingIds[ext_id($dept, (string) $n)])) {
                    $newCount++;
                }
            }
            assert_extension_capacity($dept, $newCount);
            for ($n = $start; $n <= $end; $n++) {
                $exten = (string) $n;
                $id = ext_id($dept, $exten);
                if (isset($existingIds[$id])) {
                    continue;
                }
                $sip = '';
                $auth = '';
                if ($technology === 'pjsip') {
                    $sip = pick_sip_user($dept, $exten, $exten);
                    if ($authSameAsSip) {
                        if (isset($existingAuthUsers[$sip])) {
                            json_out([
                                'ok' => false,
                                'error' => 'Auth kullanıcısı zaten kayıtlı: ' . $sip,
                            ], 422);
                        }
                        $auth = $sip;
                    } else {
                        do {
                            $auth = bin2hex(random_bytes(6));
                        } while (isset($existingAuthUsers[$auth]));
                    }
                    $existingAuthUsers[$auth] = true;
                }
                $customDial = $technology === 'custom'
                    ? preg_replace(
                        '/xxx/i',
                        $exten,
                        str_replace('{exten}', $exten, $customTemplate)
                    )
                    : '';
                if (
                    $technology === 'custom'
                    && (
                        strlen($customDial) > 160
                        || preg_match('~^[A-Za-z][A-Za-z0-9_]*/[A-Za-z0-9_+*#@.:\-/]+$~D', $customDial) !== 1
                    )
                ) {
                    json_out([
                        'ok' => false,
                        'error' => 'Custom kanal şablonu geçersiz. Örnek: local/{exten}@from-alcatel',
                    ], 422);
                }
                $newRow = [
                    'id' => $id,
                    'dept' => $dept,
                    'exten' => $exten,
                    'technology' => $technology,
                    'sipuser' => $sip,
                    'authuser' => $auth,
                    'dahdi_group' => $dahdiGroup,
                    'dahdi_dial' => $technology === 'dahdi' ? $exten : '',
                    'custom_dial' => $customDial,
                    'name' => 'Abone ' . $exten,
                    'password' => $technology === 'pjsip' ? $pass : '',
                    'max_contacts' => 1,
                    'codecs' => ['alaw', 'ulaw'],
                    'callerid' => 'Abone ' . $exten,
                    'vm_enabled' => !empty($_POST['vm_enabled']),
                    'vm_pin' => (string) random_int(100000, 999999),
                    'ringtime' => 30,
                    'followme' => '',
                    'webrtc' => false,
                    'phone_modes' => [$technology === 'pjsip' ? 'softphone' : $technology],
                    'crm_trigger' => 'disabled',
                    'pickup_groups' => [1],
                    'outbound_enabled' => !array_key_exists('outbound_enabled', $_POST)
                        || !empty($_POST['outbound_enabled']),
                ];
                $extensionRows[] = $newRow;
                $newRows[] = $newRow;
                $existingIds[$id] = true;
            }
            store_append_rows('extensions', $extensionRows, $newRows, $startPosition);
            $applyResult = apply_to_pbx();
            if ($newRows) {
                require_once __DIR__ . '/includes/alarms.php';
                $createdExtensions = array_map(
                    static fn(array $row): string => (string) ($row['exten'] ?? ''),
                    $newRows
                );
                astera_alarm_emit_event(
                    $dept,
                    'extension_added',
                    count($newRows) . ' yeni abone toplu olarak eklendi',
                    'Aboneler: ' . implode(', ', $createdExtensions)
                        . "\nBağlantı türü: " . strtoupper($technology)
                );
            }
            json_out(array_merge([
                'ok' => true,
                'created' => count($newRows),
            ], $applyResult));

        case 'parking_save':
            $dept = require_dept_id();
            $id = $dept . '-park';
            store_upsert('parking', [
                'id' => $id,
                'dept' => $dept,
                'parkext' => ast_sanitize_id((string) ($_POST['parkext'] ?? '700')) ?: '700',
                'start' => ast_sanitize_id((string) ($_POST['start'] ?? '701')) ?: '701',
                'end' => ast_sanitize_id((string) ($_POST['end'] ?? '709')) ?: '709',
                'time' => max(15, (int) ($_POST['time'] ?? 45)),
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'flow_save':
            $dept = require_dept_id();
            $local = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            if ($local === '') {
                json_out(['ok' => false, 'error' => 'Kod zorunlu']);
            }
            $id = scoped_id($dept, $local);
            $feat = trim((string) ($_POST['feature'] ?? '*28'));
            if (!preg_match('/^\*[0-9]{2,6}$/', $feat)) {
                json_out(['ok' => false, 'error' => 'Özellik kodu * ile başlamalı (ör. *28)']);
            }
            store_upsert('flows', [
                'id' => $id,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? $local)),
                'feature' => $feat,
                'true_type' => dest_allowed((string) ($_POST['true_type'] ?? 'extension')),
                'true_dest' => ast_sanitize_id((string) ($_POST['true_dest'] ?? '')),
                'false_type' => dest_allowed((string) ($_POST['false_type'] ?? 'hangup')),
                'false_dest' => ast_sanitize_id((string) ($_POST['false_dest'] ?? '')),
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'flow_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('flows', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('flows', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'disa_save':
            $dept = require_dept_id();
            $local = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            if ($local === '') {
                json_out(['ok' => false, 'error' => 'Kod zorunlu']);
            }
            $id = scoped_id($dept, $local);
            store_upsert('disas', [
                'id' => $id,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? $local)),
                'pin' => ast_sanitize_id((string) ($_POST['pin'] ?? '')),
                'exten' => preg_replace('/\D/', '', (string) ($_POST['exten'] ?? '')) ?? '',
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'disa_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('disas', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('disas', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'paging_save':
            $dept = require_dept_id();
            $local = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $exten = preg_replace('/\D/', '', (string) ($_POST['exten'] ?? '')) ?? '';
            if ($local === '' || $exten === '') {
                json_out(['ok' => false, 'error' => 'Kod ve dahili zorunlu']);
            }
            $id = scoped_id($dept, $local);
            $members = $_POST['members'] ?? [];
            if (!is_array($members)) {
                $members = array_filter(array_map('trim', explode(',', (string) $members)));
            }
            if (!$members) {
                json_out(['ok' => false, 'error' => 'En az bir üye seçin']);
            }
            store_upsert('pagings', [
                'id' => $id,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? $local)),
                'exten' => $exten,
                'duplex' => !empty($_POST['duplex']),
                'members' => array_values($members),
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'paging_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('pagings', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('pagings', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'speed_save':
            $dept = require_dept_id();
            $code = ast_sanitize_id((string) ($_POST['code'] ?? ''));
            $number = preg_replace('/[^0-9*#]/', '', (string) ($_POST['number'] ?? '')) ?? '';
            if ($code === '' || $number === '') {
                json_out(['ok' => false, 'error' => 'Kod ve numara zorunlu']);
            }
            store_upsert('speeddials', [
                'id' => $dept . '-' . $code,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? $code)),
                'code' => $code,
                'number' => $number,
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'speed_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('speeddials', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('speeddials', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'custom_save':
            $dept = require_dept_id();
            $local = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            if ($local === '') {
                json_out(['ok' => false, 'error' => 'Kod zorunlu']);
            }
            $id = scoped_id($dept, $local);
            $sound = normalize_sound_name((string) ($_POST['sound'] ?? ''));
            if (!tenant_sound_allowed($dept, $sound)) {
                json_out(['ok' => false, 'error' => 'Seçilen ses bu firmaya ait değil'], 422);
            }
            store_upsert('customs', [
                'id' => $id,
                'dept' => $dept,
                'name' => trim((string) ($_POST['name'] ?? $local)),
                'sound' => $sound,
                'goto_context' => ast_sanitize_id((string) ($_POST['goto_context'] ?? '')),
                'goto_exten' => ast_sanitize_id((string) ($_POST['goto_exten'] ?? 's')) ?: 's',
                'goto_pri' => max(1, (int) ($_POST['goto_pri'] ?? 1)),
                'dest_type' => dest_allowed((string) ($_POST['dest_type'] ?? 'hangup')),
                'dest' => ast_sanitize_id((string) ($_POST['dest'] ?? '')),
            ], 'id');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'custom_delete':
            $id = ast_sanitize_id((string) ($_POST['id'] ?? ''));
            $row = find_by('customs', 'id', $id);
            if ($row) {
                assert_row_scope($row);
            }
            store_delete('customs', 'id', $id);
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'context_detail':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Yetkisiz işlem'], 403);
            }
            $contextName = trim((string) ($_POST['context'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9_.-]+$/', $contextName)) {
                json_out(['ok' => false, 'error' => 'Geçersiz context'], 422);
            }
            $known = array_column(pbx_context_inventory(), null, 'name');
            if (!isset($known[$contextName])) {
                json_out(['ok' => false, 'error' => 'Context bulunamadı'], 404);
            }
            json_out([
                'ok' => true,
                'context' => $contextName,
                'output' => pbx_cli('dialplan show ' . $contextName),
            ]);

        case 'custom_context_save':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Yetkisiz işlem'], 403);
            }
            if (!custom_context_schema_ready()) {
                json_out(['ok' => false, 'error' => 'Özel context veritabanı migration’ı uygulanmamış'], 503);
            }
            $dept = require_dept_id();
            $contextId = ast_sanitize_id((string) ($_POST['context_id'] ?? ''));
            if ($contextId === '') {
                json_out(['ok' => false, 'error' => 'Context kodu zorunlu'], 422);
            }
            $description = trim((string) ($_POST['description'] ?? ''));
            if (mb_strlen($description) > 255) {
                json_out(['ok' => false, 'error' => 'Açıklama 255 karakteri aşamaz'], 422);
            }
            try {
                $steps = custom_context_parse_steps((string) ($_POST['steps_text'] ?? ''));
                custom_context_save($dept, $contextId, $description, $steps);
            } catch (InvalidArgumentException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            store_request_mark_changed('custom_contexts');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'custom_context_delete':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Yetkisiz işlem'], 403);
            }
            if (!custom_context_schema_ready()) {
                json_out(['ok' => false, 'error' => 'Özel context veritabanı migration’ı uygulanmamış'], 503);
            }
            $dept = ast_sanitize_id((string) ($_POST['dept'] ?? ''));
            $contextId = ast_sanitize_id((string) ($_POST['context_id'] ?? ''));
            if ($dept === '' || $contextId === '' || custom_context_find($dept, $contextId) === null) {
                json_out(['ok' => false, 'error' => 'Özel context bulunamadı'], 404);
            }
            custom_context_delete($dept, $contextId);
            store_request_mark_changed('custom_contexts');
            json_out(array_merge(['ok' => true], apply_to_pbx()));

        case 'sound_list':
            json_out(array_merge(['ok' => true], pbx_media_with_usage(current_dept_id())));

        case 'sound_languages':
            json_out(['ok' => true, 'languages' => pbx_sound_languages()]);

        case 'sound_upload':
            $dept = require_dept_id();
            $kind = (string) ($_POST['kind'] ?? 'sound') === 'moh' ? 'moh' : 'sound';
            $res = pbx_upload_media($dept, $kind);
            json_out($res);

        case 'sound_delete':
            $path = (string) ($_POST['path'] ?? '');
            $kind = (string) ($_POST['kind'] ?? '') === 'moh' ? 'moh' : 'sound';
            $inventory = pbx_media_with_usage(current_dept_id());
            $collection = $kind === 'moh' ? $inventory['moh'] : $inventory['files'];
            $file = null;
            foreach ($collection as $candidate) {
                if ((string) ($candidate['path'] ?? '') === $path) {
                    $file = $candidate;
                    break;
                }
            }
            if ($file === null || empty($file['dept'])) {
                json_out(['ok' => false, 'error' => 'Dosya bulunamadı veya firma kapsamı dışında'], 404);
            }
            if (!empty($file['in_use'])) {
                json_out([
                    'ok' => false,
                    'error' => 'Bu ses dosyası kullanımda olduğu için silinemez',
                    'usage' => $file['usage'],
                ], 409);
            }
            json_out(pbx_delete_media($path));

        case 'logs':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $files = asterisk_log_files();
            if (!$files) {
                json_out(['ok' => true, 'files' => [], 'file' => '', 'output' => 'Log dosyası bulunamadı.']);
            }
            $knownFiles = array_column($files, null, 'name');
            $file = trim((string) ($_POST['file'] ?? ''));
            if ($file === '' || !isset($knownFiles[$file])) {
                $file = isset($knownFiles['full.log'])
                    ? 'full.log'
                    : (string) ($files[0]['name'] ?? '');
            }
            $query = trim((string) ($_POST['query'] ?? ''));
            if (mb_strlen($query) > 200) {
                json_out(['ok' => false, 'error' => 'Arama metni 200 karakteri aşamaz'], 422);
            }
            $lines = max(50, min(2000, (int) ($_POST['lines'] ?? 200)));
            $selectedLog = $knownFiles[$file];
            if (($selectedLog['type'] ?? 'file') === 'journal') {
                $baseCommand = 'journalctl -u fail2ban.service --no-pager -n 5000 2>/dev/null';
                $command = $query === ''
                    ? $baseCommand . ' | tail -n ' . $lines
                    : $baseCommand . ' | LC_ALL=C grep -iF -- '
                        . escapeshellarg($query) . ' | tail -n ' . $lines;
            } else {
                $path = (string) ($selectedLog['path'] ?? '');
                $command = $query === ''
                    ? 'tail -n ' . $lines . ' -- ' . escapeshellarg($path) . ' 2>/dev/null'
                    : 'LC_ALL=C grep -iF -- ' . escapeshellarg($query) . ' '
                        . escapeshellarg($path) . ' 2>/dev/null | tail -n ' . $lines;
            }
            $res = pbx_ssh($command);
            $visibleFiles = array_map(static function (array $log): array {
                unset($log['path'], $log['type']);
                return $log;
            }, $files);
            json_out([
                'ok' => true,
                'files' => $visibleFiles,
                'file' => $file,
                'query' => $query,
                'lines' => $lines,
                'output' => (string) ($res['output'] ?? ''),
            ]);

        case 'ssl_issue':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $domain = strtolower(trim((string) ($_POST['domain'] ?? PANEL_DOMAIN)));
            $email = trim((string) ($_POST['email'] ?? ''));
            if ($domain !== strtolower(PANEL_DOMAIN)
                || preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
                json_out(['ok' => false, 'error' => 'Geçersiz veya yapılandırılmamış alan adı']);
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                json_out(['ok' => false, 'error' => 'Geçerli bir bildirim e-postası girin']);
            }
            $res = pbx_ssh(
                "set -e\n"
                . 'certbot --nginx --non-interactive --agree-tos --redirect --keep-until-expiring '
                . '--email ' . escapeshellarg($email) . ' -d ' . escapeshellarg($domain)
                . "\nsystemctl enable --now certbot.timer"
                . "\nsystemctl is-active certbot.timer"
            );
            json_out([
                'ok' => !empty($res['ok']),
                'output' => (string) ($res['output'] ?? ''),
                'error' => !empty($res['ok']) ? null
                    : 'Sertifika alınamadı. DNS ile 80/443 yönlendirmesini kontrol edin.' . "\n"
                    . (string) ($res['output'] ?? ''),
            ], !empty($res['ok']) ? 200 : 422);

        case 'ssl_dns_issue':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $baseDomain = 'asterapbx.net';
            $pbxName = strtolower(trim((string) ($_POST['pbx_name'] ?? '')));
            $email = trim((string) ($_POST['email'] ?? ''));
            $cloudflareToken = trim((string) ($_POST['cloudflare_token'] ?? ''));
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $pbxName) !== 1) {
                json_out(['ok' => false, 'error' => 'Santral adı geçersiz'], 422);
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                json_out(['ok' => false, 'error' => 'Geçerli bir bildirim e-postası girin'], 422);
            }
            if (preg_match('/^[A-Za-z0-9_-]{20,200}$/D', $cloudflareToken) !== 1) {
                json_out(['ok' => false, 'error' => 'Cloudflare API Token biçimi geçersiz'], 422);
            }
            $domain = $pbxName . '.' . $baseDomain;
            $credentialsFile = tempnam(sys_get_temp_dir(), 'astera-cf-');
            if ($credentialsFile === false
                || file_put_contents(
                    $credentialsFile,
                    'dns_cloudflare_api_token = ' . $cloudflareToken . PHP_EOL,
                    LOCK_EX
                ) === false) {
                json_out(['ok' => false, 'error' => 'Geçici Cloudflare kimlik dosyası oluşturulamadı'], 500);
            }
            @chmod($credentialsFile, 0600);
            $remoteToken = '/tmp/astera-cloudflare-' . bin2hex(random_bytes(8)) . '.ini';
            $remoteHook = '/tmp/astera-cert-deploy-' . bin2hex(random_bytes(8)) . '.sh';
            try {
                $tokenUpload = pbx_upload($credentialsFile, $remoteToken);
                $hookUpload = pbx_upload(
                    __DIR__ . '/ops/ssl/astera-cert-deploy.sh',
                    $remoteHook
                );
            } finally {
                @unlink($credentialsFile);
            }
            if (empty($tokenUpload['ok']) || empty($hookUpload['ok'])) {
                pbx_ssh('rm -f ' . escapeshellarg($remoteToken) . ' ' . escapeshellarg($remoteHook));
                json_out([
                    'ok' => false,
                    'error' => 'DNS sertifika dosyaları santrale aktarılamadı',
                ], 500);
            }
            $res = pbx_ssh(implode("\n", [
                'set -e',
                "if ! certbot plugins 2>/dev/null | grep -q 'dns-cloudflare'; then "
                    . 'apt-get update && DEBIAN_FRONTEND=noninteractive '
                    . 'apt-get install -y python3-certbot-dns-cloudflare; fi',
                'install -d -o root -g root -m 0700 /etc/letsencrypt',
                'install -o root -g root -m 0600 ' . escapeshellarg($remoteToken)
                    . ' /etc/letsencrypt/cloudflare.ini',
                'install -o root -g root -m 0750 ' . escapeshellarg($remoteHook)
                    . ' /usr/local/sbin/astera-cert-deploy.sh',
                'rm -f ' . escapeshellarg($remoteToken) . ' ' . escapeshellarg($remoteHook),
                'certbot certonly --dns-cloudflare '
                    . '--dns-cloudflare-credentials /etc/letsencrypt/cloudflare.ini '
                    . '--dns-cloudflare-propagation-seconds 30 '
                    . '--non-interactive --agree-tos --keep-until-expiring '
                    . '--email ' . escapeshellarg($email)
                    . ' --cert-name ' . escapeshellarg($domain)
                    . ' -d ' . escapeshellarg($domain)
                    . ' --deploy-hook /usr/local/sbin/astera-cert-deploy.sh',
                '/usr/local/sbin/astera-cert-deploy.sh ' . escapeshellarg($domain),
                'systemctl enable --now certbot.timer',
                'systemctl is-active certbot.timer',
            ]));
            json_out([
                'ok' => !empty($res['ok']),
                'domain' => $domain,
                'output' => (string) ($res['output'] ?? ''),
                'error' => !empty($res['ok']) ? null
                    : 'Cloudflare DNS sertifikası alınamadı.' . "\n"
                    . (string) ($res['output'] ?? ''),
            ], !empty($res['ok']) ? 200 : 422);

        case 'ssl_renew_test':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $res = pbx_ssh('certbot renew --dry-run --no-random-sleep-on-renew');
            json_out([
                'ok' => !empty($res['ok']),
                'output' => (string) ($res['output'] ?? ''),
                'error' => !empty($res['ok']) ? null
                    : 'Yenileme testi başarısız' . "\n" . (string) ($res['output'] ?? ''),
            ], !empty($res['ok']) ? 200 : 422);

        case 'ntp_setting_apply':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $enabled = !empty($_POST['enabled']);
            $servers = (string) ($_POST['ntp_servers'] ?? '');
            $result = ntp_apply_settings($enabled, $servers);
            json_out([
                'ok' => true,
                'message' => $enabled
                    ? 'NTP ayarları uygulandı ve eşitleme başlatıldı'
                    : 'NTP eşitlemesi kapatıldı',
                'result' => $result,
            ]);

        case 'ntp_sync_now':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            json_out([
                'ok' => true,
                'message' => 'NTP eşitlemesi yeniden başlatıldı',
                'result' => ntp_sync_now(),
            ]);

        case 'ntp_manual_time_apply':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $systemTime = (string) ($_POST['system_time'] ?? '');
            $result = ntp_set_manual_time($systemTime);
            json_out([
                'ok' => true,
                'message' => 'Sistem saati güncellendi; otomatik NTP eşitlemesi kapatıldı',
                'result' => $result,
            ]);

        case 'ntp_timezone_apply':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $timezone = (string) ($_POST['timezone'] ?? '');
            $pgBefore = ntp_postgres_timezone();
            $pgNeedsSetup = ntp_postgres_timezone_needs_setup($pgBefore);
            $applyPostgresql = array_key_exists('apply_postgresql', $_POST)
                ? backup_bool($_POST['apply_postgresql'] ?? '')
                : $pgNeedsSetup;
            $applyAsterisk = array_key_exists('apply_asterisk', $_POST)
                ? backup_bool($_POST['apply_asterisk'] ?? '')
                : $pgNeedsSetup;
            try {
                $result = ntp_set_timezone($timezone, $applyPostgresql, $applyAsterisk);
            } catch (RuntimeException $exception) {
                json_out([
                    'ok' => false,
                    'error' => $exception->getMessage(),
                    'redirect' => 'index.php?p=security',
                ], 422);
            }
            $parts = ['Sistem saat dilimi güncellendi'];
            if (!empty($result['applied_postgresql'])) {
                $parts[] = 'Veritabanı eşitlendi';
            }
            if (!empty($result['applied_asterisk'])) {
                $parts[] = 'Asterisk yeniden başlatıldı';
            }
            json_out([
                'ok' => true,
                'message' => implode(' · ', $parts),
                'result' => $result,
            ]);

        case 'report_schedule_save':
            require_once __DIR__ . '/includes/report_mail.php';
            $deptId = (string) (current_dept_id() ?? '');
            if ($deptId === '') {
                json_out(['ok' => false, 'error' => 'Firma seçimi gerekli'], 422);
            }
            $scheduleId = (int) ($_POST['schedule_id'] ?? 0);
            try {
                $values = report_mail_parse_schedule_post($_POST);
                $savedId = report_mail_save_schedule($deptId, $values, $scheduleId);
            } catch (RuntimeException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            json_out([
                'ok' => true,
                'message' => $scheduleId > 0 ? 'Rapor görevi güncellendi' : 'Rapor görevi oluşturuldu',
                'schedule_id' => $savedId,
            ]);

        case 'report_schedule_delete':
            require_once __DIR__ . '/includes/report_mail.php';
            $deptId = (string) (current_dept_id() ?? '');
            $scheduleId = (int) ($_POST['schedule_id'] ?? 0);
            if ($deptId === '' || $scheduleId <= 0) {
                json_out(['ok' => false, 'error' => 'Geçersiz görev'], 422);
            }
            if (!report_mail_schedule($scheduleId, $deptId)) {
                json_out(['ok' => false, 'error' => 'Görev bulunamadı'], 404);
            }
            report_mail_delete_schedule($scheduleId, $deptId);
            json_out(['ok' => true, 'message' => 'Rapor görevi silindi']);

        case 'report_schedule_run':
            require_once __DIR__ . '/includes/report_mail.php';
            $deptId = (string) (current_dept_id() ?? '');
            $scheduleId = (int) ($_POST['schedule_id'] ?? 0);
            if ($deptId === '' || $scheduleId <= 0) {
                json_out(['ok' => false, 'error' => 'Geçersiz görev'], 422);
            }
            $schedule = report_mail_schedule($scheduleId, $deptId);
            if (!$schedule) {
                json_out(['ok' => false, 'error' => 'Görev bulunamadı'], 404);
            }
            try {
                $runId = report_mail_execute($schedule, true);
            } catch (Throwable $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            report_mail_touch_next_run($scheduleId, $schedule);
            $deliveries = report_mail_run_deliveries($runId);
            $message = report_mail_format_run_message($runId);
            $sentCount = count(array_filter(
                $deliveries,
                static fn(array $row): bool => (string) ($row['status'] ?? '') === 'sent'
            ));
            $ok = $sentCount > 0;
            json_out([
                'ok' => $ok,
                'message' => $message,
                'error' => $ok ? null : $message,
                'run_id' => $runId,
                'deliveries' => $deliveries,
            ], $ok ? 200 : 422);

        case 'network_route_save':
            $route = network_posted_route();
            $routeId = (int) ($_POST['route_id'] ?? 0);
            $pdo = pbx_relational_pdo();
            if (!$pdo) {
                json_out(['ok' => false, 'error' => 'Routing veritabanı bağlantısı kurulamadı'], 500);
            }
            $pdo->beginTransaction();
            try {
                $enabledSql = !empty($route['enabled']) ? 'TRUE' : 'FALSE';
                $saved = $routeId > 0
                    ? (pbx_relational_json_rows(
                        "UPDATE network_static_routes SET "
                        . 'dept_id=' . pbx_sql_literal($route['dept_id']) . ','
                        . 'interface_name=' . pbx_sql_literal($route['interface_name']) . ','
                        . 'destination=' . pbx_sql_literal($route['destination']) . '::cidr,'
                        . 'gateway=' . pbx_sql_literal($route['gateway']) . '::inet,'
                        . 'metric=' . (int) $route['metric'] . ','
                        . 'description=' . pbx_sql_literal($route['description']) . ','
                        . 'enabled=' . $enabledSql . ',updated_at=now(),'
                        . 'updated_by=' . pbx_sql_literal(store_actor())
                        . ' WHERE route_id=' . $routeId . ' RETURNING route_id'
                    )[0] ?? null)
                    : (pbx_relational_json_rows(
                        "INSERT INTO network_static_routes "
                        . "(dept_id,interface_name,destination,gateway,metric,description,enabled,updated_by) VALUES ("
                        . pbx_sql_literal($route['dept_id']) . ','
                        . pbx_sql_literal($route['interface_name']) . ','
                        . pbx_sql_literal($route['destination']) . '::cidr,'
                        . pbx_sql_literal($route['gateway']) . '::inet,'
                        . (int) $route['metric'] . ','
                        . pbx_sql_literal($route['description']) . ',' . $enabledSql . ','
                        . pbx_sql_literal(store_actor()) . ') RETURNING route_id'
                    )[0] ?? null);
                if (!$saved) {
                    throw new RuntimeException('Statik rota kaydedilemedi');
                }
                $sync = network_sync_static_routes();
                $pdo->commit();
                json_out([
                    'ok' => true,
                    'route_id' => (int) $saved['route_id'],
                    'enabled' => !empty($route['enabled']),
                    'message' => !empty($route['enabled'])
                        ? 'Statik rota kaydedildi ve uygulandı'
                        : 'Rota veritabanına kaydedildi; Ethernet kartı aktif olmadığından uygulama bekliyor',
                    'output' => (string) ($sync['output'] ?? ''),
                ]);
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }

        case 'network_route_delete':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $routeId = (int) ($_POST['route_id'] ?? 0);
            $pdo = pbx_relational_pdo();
            if (!$pdo || $routeId <= 0) {
                json_out(['ok' => false, 'error' => 'Geçersiz rota kaydı'], 422);
            }
            $pdo->beginTransaction();
            try {
                $deleted = pbx_relational_json_rows(
                    'DELETE FROM network_static_routes WHERE route_id=' . $routeId
                    . ' RETURNING route_id'
                )[0] ?? null;
                if (!$deleted) {
                    throw new RuntimeException('Statik rota bulunamadı');
                }
                $sync = network_sync_static_routes();
                $pdo->commit();
                json_out(['ok' => true, 'output' => (string) ($sync['output'] ?? '')]);
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }

        case 'network_setting_save':
            $setting = network_posted_setting();
            $existing = network_setting((string) $setting['interface_name']);
            if ($existing && !empty($existing['rollback_unit']) && empty($existing['confirmed'])) {
                json_out(['ok' => false, 'error' => 'Önce bekleyen ağ değişikliğini onaylayın veya geri alınmasını bekleyin'], 409);
            }
            $trustedNetwork = '';
            if ($setting['method'] === 'manual') {
                $trustedNetwork = network_ipv4_network_cidr((string) $setting['ipv4_cidr']);
                if ($trustedNetwork === '') {
                    json_out(['ok' => false, 'error' => 'Yeni yerel subnet hesaplanamadı'], 422);
                }
                astera_fail2ban_allow_network($trustedNetwork);
                security_firewall_add_management_network($trustedNetwork, store_actor());
            }
            network_save_setting($setting);
            json_out([
                'ok' => true,
                'message' => 'Ethernet ayarı kaydedildi',
                'trusted_network' => $trustedNetwork,
            ]);

        case 'network_setting_apply':
            $setting = network_posted_setting();
            $existing = network_setting((string) $setting['interface_name']);
            $savedKeys = ['method', 'ipv4_cidr', 'gateway', 'dns_servers', 'mtu'];
            if (!$existing || array_filter(
                $savedKeys,
                static fn(string $key): bool =>
                    (string) ($existing[$key] ?? '') !== (string) ($setting[$key] ?? '')
            )) {
                json_out([
                    'ok' => false,
                    'error' => 'IP değişiminden önce ayarı kaydedin; yönetim ve Fail2ban güven kayıtları hazırlanmalıdır',
                ], 409);
            }
            $interface = (string) $setting['interface_name'];
            $uuid = trim((string) $setting['connection_uuid']);
            $liveInterface = null;
            foreach (network_inventory() as $inventoryRow) {
                if ((string) ($inventoryRow['interface_name'] ?? '') === $interface) {
                    $liveInterface = $inventoryRow;
                    break;
                }
            }
            if ($liveInterface && network_setting_matches_live($setting, $liveInterface)) {
                if ($uuid === '' || $uuid === '--') {
                    $uuid = trim((string) ($liveInterface['connection_uuid'] ?? ''));
                }
                $validation = pbx_ssh(
                    'netplan generate && nmcli connection show uuid ' . escapeshellarg($uuid)
                    . ' >/dev/null'
                );
                if (empty($validation['ok'])) {
                    json_out([
                        'ok' => false,
                        'error' => 'Kalıcı NetworkManager/Netplan profili doğrulanamadı: '
                            . (string) ($validation['output'] ?? ''),
                    ], 422);
                }
                $setting['confirmed'] = true;
                $setting['rollback_unit'] = '';
                $setting['backup_connection'] = '';
                $setting['applied_at'] = '';
                network_save_setting($setting);
                json_out([
                    'ok' => true,
                    'no_op' => true,
                    'output' => 'Canlı ağ ve kalıcı NetworkManager/Netplan profili zaten bu değerlerde; bağlantı yeniden başlatılmadı.',
                ]);
            }
            try {
                security_firewall_assert_network_change(
                    $existing,
                    trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''))
                );
            } catch (RuntimeException $exception) {
                json_out(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            if ($existing && !empty($existing['rollback_unit']) && empty($existing['confirmed'])) {
                json_out(['ok' => false, 'error' => 'Bu arayüzde onay bekleyen bir ağ değişikliği var'], 409);
            }
            $connectionName = '';
            foreach (network_inventory() as $inventoryRow) {
                if ((string) ($inventoryRow['interface_name'] ?? '') === $interface) {
                    $liveInterface = $inventoryRow;
                    $connectionName = trim((string) ($inventoryRow['connection_name'] ?? ''));
                    break;
                }
            }
            if ($uuid === '' || $uuid === '--') {
                $connectionName = 'Astera-' . $interface;
                $profile = pbx_ssh(
                    'nmcli connection show id ' . escapeshellarg($connectionName) . " >/dev/null 2>&1 || "
                    . 'nmcli connection add type ethernet ifname ' . escapeshellarg($interface)
                    . ' con-name ' . escapeshellarg($connectionName)
                    . " ipv4.method disabled connection.autoconnect no >/dev/null\n"
                    . 'nmcli -g connection.uuid connection show id ' . escapeshellarg($connectionName)
                );
                $uuid = trim((string) ($profile['output'] ?? ''));
                if (empty($profile['ok']) || preg_match('/^[a-f0-9-]{36}$/iD', $uuid) !== 1) {
                    json_out(['ok' => false, 'error' => 'Ethernet bağlantı profili oluşturulamadı'], 422);
                }
                $setting['connection_uuid'] = $uuid;
            }
            if ($connectionName === '' || $connectionName === '--') {
                $connectionName = 'Astera-' . $interface;
            }
            $token = date('YmdHis') . '-' . bin2hex(random_bytes(3));
            $backupName = 'astera-backup-' . $interface . '-' . $token;
            $rollbackUnit = 'astera-network-rollback-' . $token;
            $applyUnit = 'astera-network-apply-' . $token;
            $applyPath = '/tmp/' . $applyUnit . '.sh';
            $rollbackPath = '/tmp/' . $rollbackUnit . '.sh';
            $readyPath = '/run/' . $rollbackUnit . '.ready';
            $configBackup = '/var/backups/astera-network/' . $token;
            $staticNetplan = '/etc/netplan/01-astera-static.yaml';
            $staticNetplanBackup = $configBackup . '/01-astera-static.yaml';
            $rollbackScript = "#!/bin/bash\nset -e\n"
                . 'if [ -f ' . escapeshellarg($staticNetplanBackup) . ' ]; then install -m 0600 '
                . escapeshellarg($staticNetplanBackup) . ' ' . escapeshellarg($staticNetplan) . "; fi\n"
                . 'nmcli connection delete uuid ' . escapeshellarg($uuid) . " >/dev/null 2>&1 || true\n"
                . 'nmcli connection clone id ' . escapeshellarg($backupName) . ' '
                . escapeshellarg($connectionName) . " >/dev/null\n"
                . 'nmcli connection modify id ' . escapeshellarg($connectionName)
                . " connection.autoconnect yes >/dev/null\n"
                . 'nmcli connection delete id ' . escapeshellarg($backupName) . " >/dev/null 2>&1 || true\n"
                . 'nmcli connection up id ' . escapeshellarg($connectionName) . "\n"
                . 'printf %s ' . escapeshellarg(base64_encode(
                    'DELETE FROM network_interface_settings WHERE interface_name='
                    . pbx_sql_literal($interface) . ";\n"
                ))
                . ' | base64 -d | sudo -u postgres psql -v ON_ERROR_STOP=1 -d '
                . escapeshellarg(PBX_DB_NAME) . " >/dev/null\n"
                . 'rm -f ' . escapeshellarg($readyPath) . "\n"
                . 'rm -f ' . escapeshellarg($rollbackPath) . "\n";
            $modify = 'nmcli connection modify uuid ' . escapeshellarg($uuid)
                . " connection.autoconnect yes ipv4.routes '' 802-3-ethernet.mtu " . (int) $setting['mtu'];
            if ($setting['method'] === 'dhcp') {
                $modify .= " ipv4.method auto ipv4.addresses '' ipv4.gateway '' ipv4.dns ''"
                    . ' ipv4.ignore-auto-dns no';
            } else {
                $modify .= ' ipv4.method manual ipv4.addresses ' . escapeshellarg((string) $setting['ipv4_cidr'])
                    . ' ipv4.gateway ' . escapeshellarg((string) $setting['gateway'])
                    . ' ipv4.dns ' . escapeshellarg((string) $setting['dns_servers'])
                    . ' ipv4.ignore-auto-dns ' . ((string) $setting['dns_servers'] !== '' ? 'yes' : 'no');
            }
            $applyScript = "#!/bin/bash\nset -e\n"
                . 'trap ' . escapeshellarg('rm -f ' . $applyPath) . " EXIT\n"
                . 'install -d -m 0700 ' . escapeshellarg($configBackup) . "\n"
                . 'cp -a /etc/netplan ' . escapeshellarg($configBackup . '/netplan') . "\n"
                . 'cp -a /etc/NetworkManager/system-connections '
                . escapeshellarg($configBackup . '/system-connections') . "\n"
                . 'nmcli connection clone uuid ' . escapeshellarg($uuid) . ' '
                . escapeshellarg($backupName) . " >/dev/null\n"
                . 'nmcli connection modify id ' . escapeshellarg($backupName)
                . " connection.autoconnect no >/dev/null\n"
                . 'systemd-run --quiet --unit=' . escapeshellarg($rollbackUnit)
                . ' --on-active=3m /bin/bash ' . escapeshellarg($rollbackPath) . "\n"
                . network_static_netplan_detach_script($interface, $staticNetplan, $staticNetplanBackup)
                . $modify . "\n"
                . 'if ! nmcli connection up uuid ' . escapeshellarg($uuid) . "; then\n"
                . '  systemctl stop ' . escapeshellarg($rollbackUnit . '.timer') . " 2>/dev/null || true\n"
                . '  /bin/bash ' . escapeshellarg($rollbackPath) . "\n"
                . "  exit 1\nfi\n"
                . 'touch ' . escapeshellarg($readyPath) . "\n";
            $setting['rollback_unit'] = $rollbackUnit;
            $setting['backup_connection'] = $backupName;
            $setting['confirmed'] = false;
            $setting['applied_at'] = date(DATE_ATOM);
            network_save_setting($setting);
            $confirmToken = bin2hex(random_bytes(24));
            network_set_confirm_token($interface, $confirmToken, 180);
            $schedule = pbx_ssh(
                'printf %s ' . escapeshellarg(base64_encode($rollbackScript))
                . ' | base64 -d > ' . escapeshellarg($rollbackPath) . "\n"
                . 'printf %s ' . escapeshellarg(base64_encode($applyScript))
                . ' | base64 -d > ' . escapeshellarg($applyPath) . "\n"
                . 'chmod 0700 ' . escapeshellarg($rollbackPath) . ' ' . escapeshellarg($applyPath) . "\n"
                . 'systemd-run --quiet --unit=' . escapeshellarg($applyUnit)
                . ' --on-active=5s /bin/bash ' . escapeshellarg($applyPath)
            );
            if (empty($schedule['ok'])) {
                pbx_ssh('rm -f ' . escapeshellarg($applyPath) . ' ' . escapeshellarg($rollbackPath));
                $setting['rollback_unit'] = '';
                $setting['backup_connection'] = '';
                $setting['confirmed'] = true;
                $setting['applied_at'] = '';
                network_save_setting($setting);
                pbx_odbc_sql(
                    'UPDATE network_interface_settings SET confirm_token_hash=NULL,'
                    . 'confirm_token_expires_at=NULL WHERE interface_name='
                    . pbx_sql_literal($interface)
                );
                json_out([
                    'ok' => false,
                    'error' => 'Ağ değişikliği zamanlanamadı: ' . (string) ($schedule['output'] ?? ''),
                ], 422);
            }
            json_out([
                'ok' => true,
                'output' => 'Ayar 5 saniye içinde uygulanacak. 3 dakika içinde yeni bağlantı üzerinden onaylayın.',
                'rollback_unit' => $rollbackUnit,
                'rollback_seconds' => 180,
                'confirm_url' => 'https://' . explode('/', (string) $setting['ipv4_cidr'], 2)[0]
                    . '/network_confirm.php?token=' . rawurlencode($confirmToken),
            ]);

        case 'network_setting_status':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $interface = network_interface_name((string) ($_POST['interface_name'] ?? ''));
            $setting = network_setting($interface);
            if (!$setting || empty($setting['rollback_unit']) || !empty($setting['confirmed'])) {
                json_out(['ok' => true, 'pending' => false, 'ready' => false]);
            }
            json_out([
                'ok' => true,
                'pending' => true,
                'ready' => network_pending_setting_is_ready($setting),
            ]);

        case 'network_setting_confirm':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $confirmToken = trim((string) ($_POST['confirm_token'] ?? ''));
            $interface = network_interface_name((string) ($_POST['interface_name'] ?? ''));
            $setting = $confirmToken !== ''
                ? network_setting_by_confirm_token($confirmToken)
                : network_setting($interface);
            if (!$setting || empty($setting['rollback_unit']) || !empty($setting['confirmed'])) {
                json_out(['ok' => false, 'error' => 'Onay bekleyen ağ değişikliği yok'], 422);
            }
            $resultOutput = network_confirm_pending_setting($setting);
            $interface = (string) $setting['interface_name'];
            $identityCidr = (string) ($setting['ipv4_cidr'] ?? '');
            if ($identityCidr === '') {
                foreach (network_inventory() as $liveInterface) {
                    if ((string) ($liveInterface['interface_name'] ?? '') === $interface) {
                        $identityCidr = (string) ($liveInterface['ipv4_cidr'] ?? '');
                        break;
                    }
                }
            }
            if ($identityCidr !== '') {
                network_sync_pbx_identity($interface, $identityCidr);
            }
            json_out(['ok' => true, 'output' => $resultOutput]);

        case 'security_firewall_save':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $management = security_networks($_POST['management_networks'] ?? '');
            $sipNetworks = security_networks($_POST['sip_networks'] ?? '');
            $rtpNetworks = security_networks($_POST['rtp_networks'] ?? $sipNetworks);
            $currentIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            if (filter_var($currentIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $management[] = $currentIp . '/32';
            }
            $management = security_firewall_normalize_networks($management);
            security_firewall_save(
                $management,
                $sipNetworks,
                $rtpNetworks,
                !empty($_POST['public_web']),
                store_actor()
            );
            $management = security_firewall_networks('management');
            $sipNetworks = security_firewall_networks('sip');
            $rtpNetworks = security_firewall_networks('rtp');
            json_out([
                'ok' => true,
                'message' => 'Yönetim ve telefon operatör allowlist kuralları kaydedildi; UFW değiştirilmedi',
                'management_networks' => $management,
                'sip_networks' => $sipNetworks,
                'rtp_networks' => $rtpNetworks,
            ]);

        case 'security_firewall_apply':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $management = security_firewall_networks('management');
            $sipNetworks = security_firewall_networks('sip');
            $rtpNetworks = security_firewall_networks('rtp');
            $policy = security_firewall_policy();
            $publicWeb = !empty($policy['public_web']);
            if (!$management || !$sipNetworks || !$rtpNetworks) {
                json_out([
                    'ok' => false,
                    'error' => 'Önce Yönetim Erişimi, Telefon Operatör Erişimi ve RTP ağlarını kaydedin',
                ], 422);
            }
            $trunkHosts = [];
            foreach (store_read('trunks') as $trunk) {
                if (array_key_exists('enabled', $trunk) && !$trunk['enabled']) {
                    continue;
                }
                $sources = array_merge(
                    [trim((string) ($trunk['host'] ?? ''))],
                    (array) ($trunk['identify_matches'] ?? [])
                );
                foreach ($sources as $source) {
                    $source = trim((string) $source);
                    if ($source === '') {
                        continue;
                    }
                    if (preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/Di', $source) === 1) {
                        $trunkHosts[] = strtolower($source);
                    }
                }
            }
            $sipNetworks = array_values(array_unique($sipNetworks));
            $rtpNetworks = array_values(array_unique($rtpNetworks));
            $trunkHosts = array_values(array_unique($trunkHosts));
            $calls = pbx_ssh("asterisk -rx 'core show channels count'");
            if (
                empty($calls['ok'])
                || preg_match('/^(\d+)\s+active channels/im', (string) ($calls['output'] ?? ''), $callMatch) !== 1
            ) {
                json_out(['ok' => false, 'error' => 'Aktif çağrı durumu doğrulanamadı; UFW uygulanmadı'], 422);
            }
            if ((int) $callMatch[1] > 0) {
                json_out([
                    'ok' => false,
                    'error' => 'Aktif çağrı bulundu; güvenlik duvarı uygulaması çağrılar bitene kadar ertelendi',
                ], 409);
            }
            $earlyTrustArgs = [
                '/usr/bin/python3',
                __DIR__ . '/bin/configure_ufw_early_trust.py',
            ];
            foreach ($management as $network) {
                $earlyTrustArgs[] = '--management';
                $earlyTrustArgs[] = $network;
            }
            foreach ($sipNetworks as $network) {
                $earlyTrustArgs[] = '--sip';
                $earlyTrustArgs[] = $network;
            }
            foreach ($rtpNetworks as $network) {
                $earlyTrustArgs[] = '--rtp';
                $earlyTrustArgs[] = $network;
            }
            $earlyTrustCommand = implode(' ', array_map('escapeshellarg', $earlyTrustArgs));
            $trunkFirewallArgs = [
                '/usr/bin/python3',
                __DIR__ . '/bin/trunk_firewall_root.py',
                'configure',
            ];
            foreach (array_merge($sipNetworks, $trunkHosts) as $source) {
                $trunkFirewallArgs[] = '--signalling';
                $trunkFirewallArgs[] = $source;
            }
            foreach (array_merge($rtpNetworks, $trunkHosts) as $source) {
                $trunkFirewallArgs[] = '--media';
                $trunkFirewallArgs[] = $source;
            }
            $trunkFirewallCommand = implode(' ', array_map('escapeshellarg', $trunkFirewallArgs));
            $rollbackUnit = 'astera-firewall-rollback-' . date('YmdHis');
            $backupDir = '/var/backups/astera-firewall/' . $rollbackUnit;
            $rollbackPath = '/tmp/' . $rollbackUnit . '.sh';
            $rollbackScript = implode("\n", [
                '#!/usr/bin/env bash',
                'set -u',
                'systemctl stop astera-trunk-firewall.timer 2>/dev/null || true',
                'cp -a ' . escapeshellarg($backupDir . '/ufw/.') . ' /etc/ufw/',
                'if [ -d ' . escapeshellarg($backupDir . '/fail2ban') . ' ]; then '
                    . 'rm -rf /etc/fail2ban; cp -a '
                    . escapeshellarg($backupDir . '/fail2ban') . ' /etc/fail2ban; '
                    . 'fail2ban-client -t && systemctl restart fail2ban; fi',
                'if [ -f ' . escapeshellarg($backupDir . '/geoip.conf') . ' ]; then '
                    . 'cp -a ' . escapeshellarg($backupDir . '/geoip.conf') . ' /etc/astera/geoip.conf; fi',
                'if [ -f ' . escapeshellarg($backupDir . '/trunk-firewall.json') . ' ]; then '
                    . 'cp -a ' . escapeshellarg($backupDir . '/trunk-firewall.json')
                    . ' /etc/astera/trunk-firewall.json; fi',
                'ufw --force reload || ufw --force disable',
                'if [ -x /usr/local/sbin/astera-geoip ]; then '
                    . '/usr/local/sbin/astera-geoip firewall || true; fi',
                'if [ -x /usr/local/sbin/astera-trunk-firewall ]; then '
                    . '/usr/local/sbin/astera-trunk-firewall refresh || true; fi',
                'systemctl start astera-trunk-firewall.timer 2>/dev/null || true',
                '',
            ]);
            $commands = [
                'set -e',
                'install -d -m 0700 ' . escapeshellarg($backupDir),
                'cp -a /etc/ufw ' . escapeshellarg($backupDir . '/ufw'),
                'cp -a /etc/fail2ban ' . escapeshellarg($backupDir . '/fail2ban'),
                'if [ -f /etc/astera/geoip.conf ]; then cp -a /etc/astera/geoip.conf '
                    . escapeshellarg($backupDir . '/geoip.conf') . '; fi',
                'if [ -f /etc/astera/trunk-firewall.json ]; then cp -a '
                    . '/etc/astera/trunk-firewall.json '
                    . escapeshellarg($backupDir . '/trunk-firewall.json') . '; fi',
                'iptables-save > ' . escapeshellarg($backupDir . '/iptables.rules'),
                'ipset save > ' . escapeshellarg($backupDir . '/ipset.rules') . ' 2>/dev/null || true',
                'printf %s ' . escapeshellarg(base64_encode($rollbackScript))
                    . ' | base64 -d > ' . escapeshellarg($rollbackPath),
                'chmod 0700 ' . escapeshellarg($rollbackPath),
                'systemd-run --quiet --unit=' . escapeshellarg($rollbackUnit)
                    . ' --on-active=5m /bin/bash ' . escapeshellarg($rollbackPath),
                '/usr/local/sbin/astera-fail2ban sync-management '
                    . escapeshellarg(implode(' ', $management)),
                $earlyTrustCommand,
                'ufw --force reset',
                'ufw default deny incoming',
                'ufw default allow outgoing',
                'ufw logging medium',
                'ufw allow in on lo',
                'ufw allow 80/tcp comment astera-http-certbot',
            ];
            if ($publicWeb) {
                $commands[] = 'ufw allow 443/tcp comment astera-https';
            }
            foreach ($management as $network) {
                $source = escapeshellarg($network);
                $commands[] = "{ printf '%s\\n' 22 45555 45556; "
                    . "sshd -T 2>/dev/null | awk '\$1 == \"port\" {print \$2}'; } "
                    . " | sort -un | while IFS= read -r ssh_port; do "
                    . "case \"\$ssh_port\" in ''|*[!0-9]*) continue ;; esac; "
                    . "ufw allow from {$source} to any port \"\$ssh_port\" proto tcp "
                    . "comment astera-management-ssh; done";
                $commands[] = "ufw allow from {$source} to any port 5432 proto tcp comment astera-management-db";
                $commands[] = "ufw allow from {$source} to any port 10000 proto tcp comment astera-management-webmin";
                if (!$publicWeb) {
                    $commands[] = "ufw allow from {$source} to any port 443 proto tcp comment astera-management-web";
                }
            }
            foreach ($sipNetworks as $network) {
                $source = escapeshellarg($network);
                $commands[] = "ufw allow from {$source} to any port 5060 proto udp comment astera-sip-udp";
                $commands[] = "ufw allow from {$source} to any port 5060 proto tcp comment astera-sip-tcp";
                $commands[] = "ufw allow from {$source} to any port 5061 proto tcp comment astera-sip-tls";
            }
            foreach (array_values(array_unique(array_merge($management, $sipNetworks))) as $network) {
                $source = escapeshellarg($network);
                $commands[] = "ufw allow from {$source} to any port 8088 proto tcp comment astera-webrtc-ws";
                $commands[] = "ufw allow from {$source} to any port 8089 proto tcp comment astera-webrtc-wss";
            }
            foreach ($rtpNetworks as $network) {
                $source = escapeshellarg($network);
                $commands[] = "ufw allow from {$source} to any port 10000:20000 proto udp comment astera-rtp";
            }
            $commands[] = 'ufw --dry-run --force enable >/dev/null';
            $commands[] = 'iptables-restore --test </etc/ufw/user.rules';
            $commands[] = 'if [ -s /etc/ufw/user6.rules ]; then '
                . 'ip6tables-restore --test </etc/ufw/user6.rules; fi';
            $commands[] = 'ufw --force enable';
            $commands[] = 'if [ -x /usr/local/sbin/astera-geoip ]; then '
                . '/usr/local/sbin/astera-geoip firewall; fi';
            $commands[] = $trunkFirewallCommand;
            $commands[] = 'if systemctl list-unit-files astera-network-routes.service --no-legend 2>/dev/null'
                . " | grep -q '^astera-network-routes\\.service'; then "
                . 'systemctl reload astera-network-routes.service; fi';
            $commands[] = 'ufw status numbered';
            $res = pbx_ssh(implode("\n", $commands));
            if (!empty($res['ok'])) {
                security_firewall_mark_applied($rollbackUnit, store_actor());
            }
            json_out([
                'ok' => !empty($res['ok']),
                'output' => (string) ($res['output'] ?? ''),
                'rollback_unit' => $rollbackUnit,
                'error' => !empty($res['ok']) ? null : 'Güvenlik duvarı uygulanamadı',
            ], !empty($res['ok']) ? 200 : 422);

        case 'security_firewall_disable':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $policy = security_firewall_policy();
            $rollbackUnit = ast_sanitize_id((string) ($policy['rollback_unit'] ?? ''));
            $commands = ['set -e'];
            if ($rollbackUnit !== '') {
                $commands[] = 'systemctl stop '
                    . escapeshellarg($rollbackUnit . '.timer') . ' '
                    . escapeshellarg($rollbackUnit . '.service')
                    . ' 2>/dev/null || true';
                $commands[] = 'systemctl reset-failed '
                    . escapeshellarg($rollbackUnit . '.service')
                    . ' 2>/dev/null || true';
            }
            $commands[] = 'ufw --force disable';
            $commands[] = 'ufw status';
            $res = pbx_ssh(implode("\n", $commands));
            if (empty($res['ok'])) {
                json_out([
                    'ok' => false,
                    'error' => 'UFW devre dışı bırakılamadı',
                    'output' => (string) ($res['output'] ?? ''),
                ], 422);
            }
            security_firewall_mark_disabled(store_actor());
            json_out([
                'ok' => true,
                'enabled' => false,
                'output' => (string) ($res['output'] ?? ''),
            ]);

        case 'security_geoip_apply':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $policyMode = geoip_normalize_policy_mode($_POST['geo_policy_mode'] ?? 'allow_only');
            $rules = geoip_normalize_rules($_POST['geo_rules'] ?? '[]');
            $sets = geoip_rules_by_set($rules);
            if ($policyMode === 'allow_only'
                && (!$sets['allow_ipv4'] || !$sets['allow_ipv6'])) {
                json_out([
                    'ok' => false,
                    'error' => 'Allow-only modunda IPv4 ve IPv6 için en az bir izinli ülke seçilmelidir',
                ], 422);
            }
            $settings = find_by('security_settings', 'id', 'firewall') ?? ['id' => 'firewall'];
            $trustedNetworks = array_values(array_unique(array_merge(
                security_firewall_networks('management'),
                security_firewall_networks('sip')
            )));
            $currentIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            if (filter_var($currentIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $trustedNetworks[] = $currentIp . '/32';
            }
            $trustedNetworks = array_values(array_filter(
                array_unique($trustedNetworks),
                static fn (mixed $network): bool =>
                    preg_match('/^[0-9a-fA-F:.,\/-]+$/D', (string) $network) === 1
            ));

            $install = geoip_install_remote_helper();
            if (empty($install['ok'])) {
                json_out([
                    'ok' => false,
                    'error' => 'GeoIP altyapısı kurulamadı',
                    'output' => (string) ($install['output'] ?? ''),
                ], 422);
            }
            $geoConfig = implode("\n", [
                'POLICY_MODE=' . escapeshellarg($policyMode),
                'ALLOW_IPV4=' . escapeshellarg(implode(',', $sets['allow_ipv4'])),
                'BLOCK_IPV4=' . escapeshellarg(implode(',', $sets['block_ipv4'])),
                'ALLOW_IPV6=' . escapeshellarg(implode(',', $sets['allow_ipv6'])),
                'BLOCK_IPV6=' . escapeshellarg(implode(',', $sets['block_ipv6'])),
                'TRUSTED_NETWORKS=' . escapeshellarg(implode(',', $trustedNetworks)),
                '',
            ]);
            $apply = pbx_ssh(
                'set -e; install -d -o root -g root -m 0750 /etc/astera; '
                . 'printf %s ' . escapeshellarg(base64_encode($geoConfig))
                . ' | base64 -d > /etc/astera/geoip.conf; '
                . 'chown root:root /etc/astera/geoip.conf; chmod 0600 /etc/astera/geoip.conf; '
                . '/usr/local/sbin/astera-geoip update'
            );
            if (empty($apply['ok'])) {
                json_out([
                    'ok' => false,
                    'error' => 'Ülke listeleri uygulanamadı; mevcut ipset listeleri korunuyor',
                    'output' => (string) ($apply['output'] ?? ''),
                ], 422);
            }
            $settings['geoip_rules'] = $rules;
            $settings['geoip_policy_mode'] = $policyMode;
            $settings['geoip_updated_at'] = date(DATE_ATOM);
            $settings['geoip_updated_by'] = store_actor();
            store_upsert('security_settings', $settings, 'id');
            json_out([
                'ok' => true,
                'message' => 'SIP 5060 ve SSH ülke kuralları uygulandı',
                'output' => (string) ($apply['output'] ?? ''),
                'status' => geoip_remote_status(),
            ]);

        case 'security_geoip_update':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $status = geoip_remote_status();
            if (empty($status['installed'])) {
                $install = geoip_install_remote_helper();
                if (empty($install['ok'])) {
                    json_out([
                        'ok' => false,
                        'error' => 'GeoIP altyapısı kurulamadı',
                        'output' => (string) ($install['output'] ?? ''),
                    ], 422);
                }
            }
            $update = pbx_ssh('/usr/local/sbin/astera-geoip update');
            json_out([
                'ok' => !empty($update['ok']),
                'message' => !empty($update['ok']) ? 'GeoIP listeleri güncellendi' : null,
                'error' => !empty($update['ok']) ? null : 'GeoIP listeleri güncellenemedi',
                'output' => (string) ($update['output'] ?? ''),
                'status' => geoip_remote_status(),
            ], !empty($update['ok']) ? 200 : 422);

        case 'security_firewall_test':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $policy = security_firewall_policy();
            if (ast_sanitize_id((string) ($policy['rollback_unit'] ?? '')) === '') {
                json_out(['ok' => false, 'error' => 'Bağlantı testi bekleyen UFW uygulaması yok'], 422);
            }
            $test = pbx_ssh(
                "set -e\n"
                . "ufw status | grep -Eq '^Status: active$|^Durum: etkin$'\n"
                . "systemctl is-active --quiet ssh nginx asterisk fail2ban\n"
                . "fail2ban-client status sshd >/dev/null\n"
                . "asterisk -rx 'core show channels count'\n"
                . "printf '%s\\n' 'HTTPS isteği ulaştı; SSH, nginx, Asterisk, UFW ve Fail2ban sağlıklı.'"
            );
            if (empty($test['ok'])) {
                json_out([
                    'ok' => false,
                    'error' => 'Bağlantı veya servis testi başarısız; onay verilmedi',
                    'output' => (string) ($test['output'] ?? ''),
                ], 422);
            }
            json_out(['ok' => true, 'output' => (string) ($test['output'] ?? '')]);

        case 'security_firewall_confirm':
            if (!is_super()) {
                json_out(['ok' => false, 'error' => 'Sadece sistem yöneticisi'], 403);
            }
            $policy = security_firewall_policy();
            $unit = ast_sanitize_id((string) ($policy['rollback_unit'] ?? ''));
            if ($unit === '') {
                json_out(['ok' => false, 'error' => 'Onay bekleyen güvenlik duvarı işlemi yok'], 422);
            }
            $res = pbx_ssh(
                'systemctl stop ' . escapeshellarg($unit . '.timer') . ' '
                . escapeshellarg($unit . '.service') . " 2>/dev/null || true\n"
                . 'systemctl reset-failed ' . escapeshellarg($unit . '.service') . " 2>/dev/null || true\n"
                . 'ufw status numbered'
            );
            if (empty($res['ok'])) {
                json_out([
                    'ok' => false,
                    'error' => 'Rollback zamanlayıcısı iptal edilemedi',
                    'output' => (string) ($res['output'] ?? ''),
                ], 422);
            }
            security_firewall_mark_confirmed(store_actor());
            json_out(['ok' => true, 'output' => (string) ($res['output'] ?? '')]);

        case 'apply':
            json_out(array_merge(['ok' => true], apply_to_pbx(true)));

        case 'reload':
            $applyId = store_apply_begin();
            $res = pbx_ssh("asterisk -rx 'core reload'");
            store_apply_finish($applyId, !empty($res['ok']), (string) ($res['output'] ?? ''));
            json_out(['ok' => $res['ok'], 'output' => $res['output']]);

        default:
            json_out(['ok' => false, 'error' => 'Bilinmeyen işlem'], 400);
    }
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 500);
}
