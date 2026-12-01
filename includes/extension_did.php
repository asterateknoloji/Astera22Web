<?php
declare(strict_types=1);

function extension_did_route_id(string $deptId, string $extension): string
{
    return ast_sanitize_id($deptId . '-extdid-' . $extension);
}

function extension_managed_did(array $routes, string $deptId, string $extension): string
{
    $routeId = extension_did_route_id($deptId, $extension);
    foreach ($routes as $route) {
        if (
            (string) ($route['id'] ?? '') === $routeId
            && (string) ($route['dept'] ?? '') === $deptId
            && (string) ($route['managed_by'] ?? '') === 'extension_did'
        ) {
            return (string) ($route['did'] ?? '');
        }
    }
    return '';
}

function extension_normalize_did_input(string $value): string
{
    $value = trim($value);
    if (strlen($value) > 1 && $value[0] === "'" && str_contains('=+-@', $value[1])) {
        $value = substr($value, 1);
    }
    return $value === '' ? '' : ast_dial_pattern($value);
}

/**
 * @param list<array<string,mixed>> $routes
 * @return list<array<string,mixed>>
 */
function extension_sync_managed_did_rows(
    array $routes,
    string $deptId,
    string $extension,
    string $rawDid,
    string $extensionName = ''
): array {
    $routeId = extension_did_route_id($deptId, $extension);
    $did = extension_normalize_did_input($rawDid);
    if (trim($rawDid) !== '' && $did === '') {
        throw new InvalidArgumentException('DID numarası veya kalıbı geçersiz');
    }

    $routes = array_values(array_filter(
        $routes,
        static fn(array $route): bool => (string) ($route['id'] ?? '') !== $routeId
    ));
    if ($did === '') {
        return $routes;
    }

    foreach ($routes as $route) {
        if (
            (string) ($route['dept'] ?? '') === $deptId
            && (string) ($route['did'] ?? '') === $did
            && (string) ($route['caller_id'] ?? '') === ''
        ) {
            throw new InvalidArgumentException("{$did} DID numarası başka bir gelen çağrı kuralında kullanılıyor");
        }
    }

    $routes[] = [
        'id' => $routeId,
        'dept' => $deptId,
        'name' => 'Abone ' . $extension . ' DID' . ($extensionName !== '' ? ' - ' . $extensionName : ''),
        'did' => $did,
        'caller_id' => '',
        'priority' => 100,
        'cid_prefix' => '',
        'alert_info' => '',
        'musicclass' => 'default',
        'language' => 'tr',
        'signal_ringing' => false,
        'pause_before_answer' => 0,
        'privacy_manager' => false,
        'record_mode' => 'inherit',
        'dest_type' => 'extension',
        'dest' => $extension,
        'managed_by' => 'extension_did',
        'managed_extension_id' => ext_id($deptId, $extension),
    ];
    return array_values($routes);
}
