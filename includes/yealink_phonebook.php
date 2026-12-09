<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/tenant.php';

function yealink_phonebook_sanitize_id(string $value): string
{
    return preg_replace('/[^A-Za-z0-9_-]/', '', $value) ?? '';
}

function yealink_phonebook_directory(): string
{
    return ROOT_PATH . DIRECTORY_SEPARATOR . 'rehber';
}

function yealink_phonebook_network_allowlist(): array
{
    $raw = astera_env(
        'ASTERA_PHONEBOOK_NETWORK',
        astera_env('ASTERA_PBX_LOCAL_NET', '192.168.181.0/24')
    );
    $candidates = preg_split('/\s*,\s*/', trim($raw)) ?: [];
    if (function_exists('network_settings') && function_exists('network_ipv4_network_cidr')) {
        foreach (network_settings() as $setting) {
            $cidr = network_ipv4_network_cidr((string) ($setting['ipv4_cidr'] ?? ''));
            if ($cidr !== '') {
                $candidates[] = $cidr;
            }
        }
    }
    $networks = [];
    foreach ($candidates as $part) {
        $part = trim((string) $part);
        if ($part !== '' && preg_match('/^([0-9]{1,3}\.){3}[0-9]{1,3}\/([0-9]|[12][0-9]|3[0-2])$/D', $part) === 1) {
            $networks[] = $part;
        }
    }
    return $networks ? array_values(array_unique($networks)) : ['192.168.181.0/24'];
}

function yealink_phonebook_ipv4_in_cidr(string $ip, string $cidr): bool
{
    if (preg_match('/^([0-9.]+)\/(\d{1,2})$/D', $cidr, $match) !== 1) {
        return false;
    }
    $prefix = (int) $match[2];
    if ($prefix < 0 || $prefix > 32) {
        return false;
    }
    $ipLong = ip2long($ip);
    $netLong = ip2long($match[1]);
    if ($ipLong === false || $netLong === false) {
        return false;
    }
    if ($prefix === 0) {
        return true;
    }
    $mask = $prefix === 32 ? 0xFFFFFFFF : (~((1 << (32 - $prefix)) - 1) & 0xFFFFFFFF);
    return ($ipLong & $mask) === ($netLong & $mask);
}

function yealink_phonebook_client_allowed(?string $clientIp = null): bool
{
    if (filter_var(astera_env('ASTERA_PHONEBOOK_ALLOW_PUBLIC', ''), FILTER_VALIDATE_BOOL)) {
        return true;
    }
    $clientIp ??= (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($clientIp === '' || !filter_var($clientIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return false;
    }
    foreach (yealink_phonebook_network_allowlist() as $network) {
        if (yealink_phonebook_ipv4_in_cidr($clientIp, $network)) {
            return true;
        }
    }
    return false;
}

function yealink_phonebook_resolve_scope(?string $scope): ?string
{
    $scope = yealink_phonebook_sanitize_id((string) $scope);
    if ($scope === '') {
        return null;
    }
    foreach (departments() as $department) {
        $deptId = (string) ($department['id'] ?? '');
        if ($deptId === $scope) {
            return $deptId;
        }
        if (dept_code_of($deptId) === $scope) {
            return $deptId;
        }
    }
    return null;
}

function yealink_phonebook_scope_from_request(): ?string
{
    $dept = yealink_phonebook_resolve_scope((string) ($_GET['dept'] ?? ''));
    if ($dept !== null) {
        return $dept;
    }
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if (preg_match('#/rehber/([A-Za-z0-9_-]+)/rehber\.xml#i', $uri, $match) === 1) {
        return yealink_phonebook_resolve_scope($match[1]);
    }
    return null;
}

function yealink_phonebook_display_name(array $extension): string
{
    $name = trim((string) ($extension['name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($extension['callerid'] ?? ''));
    }
    if ($name === '') {
        $name = (string) ($extension['exten'] ?? '');
    }
    return $name;
}

function yealink_phonebook_included(array $extension): bool
{
    $exten = preg_replace('/\D/', '', (string) ($extension['exten'] ?? '')) ?? '';
    if ($exten === '' || strlen($exten) < 2 || strlen($exten) > 8) {
        return false;
    }
    $technology = strtolower((string) ($extension['technology'] ?? 'pjsip'));
    if ($technology === 'custom') {
        return false;
    }
    return true;
}

/**
 * @return list<array{name:string,telephone:string,sort_dept:string,sort_name:string,sort_exten:string}>
 */
function yealink_phonebook_entries(?string $deptId = null): array
{
    $entries = [];
    foreach (store_read('extensions') as $extension) {
        if (!yealink_phonebook_included($extension)) {
            continue;
        }
        $rowDept = (string) ($extension['dept'] ?? '');
        if ($deptId !== null && $deptId !== '' && $rowDept !== $deptId) {
            continue;
        }
        $telephone = preg_replace('/\D/', '', (string) ($extension['exten'] ?? '')) ?? '';
        $name = yealink_phonebook_display_name($extension);
        $deptCode = $rowDept !== '' ? dept_code_of($rowDept) : '';
        $entries[] = [
            'name' => $name,
            'telephone' => $telephone,
            'sort_dept' => $deptCode,
            'sort_name' => mb_strtolower($name, 'UTF-8'),
            'sort_exten' => $telephone,
        ];
    }
    usort(
        $entries,
        static function (array $left, array $right): int {
            return [$left['sort_dept'], $left['sort_name'], $left['sort_exten']]
                <=> [$right['sort_dept'], $right['sort_name'], $right['sort_exten']];
        }
    );
    return $entries;
}

function yealink_phonebook_xml(?string $deptId = null): string
{
    $lines = [
        '<?xml version="1.0" encoding="UTF-8"?>',
        '<YealinkIPPhoneDirectory>',
    ];
    foreach (yealink_phonebook_entries($deptId) as $entry) {
        $lines[] = '  <DirectoryEntry>'
            . '<Name>' . yealink_phonebook_xml_text($entry['name']) . '</Name>'
            . '<Telephone>' . yealink_phonebook_xml_text($entry['telephone']) . '</Telephone>'
            . '</DirectoryEntry>';
    }
    $lines[] = '</YealinkIPPhoneDirectory>';
    return implode("\n", $lines) . "\n";
}

function yealink_phonebook_xml_text(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function yealink_phonebook_publish_file(string $relativePath, string $xml): void
{
    $directory = yealink_phonebook_directory();
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('Rehber dizini oluşturulamadı: ' . $directory);
    }
    $path = $directory . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($relativePath, '/'));
    $parent = dirname($path);
    if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
        throw new RuntimeException('Rehber alt dizini oluşturulamadı: ' . $parent);
    }
    $temp = $path . '.tmp-' . bin2hex(random_bytes(6));
    if (file_put_contents($temp, $xml, LOCK_EX) === false || !rename($temp, $path)) {
        @unlink($temp);
        throw new RuntimeException('Rehber dosyası yazılamadı: ' . $path);
    }
    @chmod($path, 0644);
}

function yealink_phonebook_publish_files(): void
{
    yealink_phonebook_publish_file('rehber.xml', yealink_phonebook_xml(null));
    foreach (departments() as $department) {
        $deptId = (string) ($department['id'] ?? '');
        if ($deptId === '') {
            continue;
        }
        $code = dept_code_of($deptId);
        if ($code === '') {
            continue;
        }
        yealink_phonebook_publish_file($code . DIRECTORY_SEPARATOR . 'rehber.xml', yealink_phonebook_xml($deptId));
    }
}

function yealink_phonebook_serve(): void
{
    if (!yealink_phonebook_client_allowed()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Forbidden';
        exit;
    }
    $scopeQuery = yealink_phonebook_sanitize_id((string) ($_GET['dept'] ?? ''));
    $scopePath = '';
    if (preg_match('#/rehber/([A-Za-z0-9_-]+)/rehber\.xml#i', (string) ($_SERVER['REQUEST_URI'] ?? ''), $match) === 1) {
        $scopePath = yealink_phonebook_sanitize_id($match[1]);
    }
    $deptId = yealink_phonebook_scope_from_request();
    if (($scopeQuery !== '' || $scopePath !== '') && $deptId === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Department not found';
        exit;
    }
    header('Content-Type: application/xml; charset=UTF-8');
    header('Cache-Control: public, max-age=60');
    echo yealink_phonebook_xml($deptId);
}