<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/generator.php';
require_once dirname(__DIR__) . '/includes/tenant.php';
require_once dirname(__DIR__) . '/includes/extension_did.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$routes = extension_sync_managed_did_rows([], '120', '2000', '+902001', 'Test');
$assert(count($routes) === 1, 'Managed DID route was not created');
$assert($routes[0]['id'] === '120-extdid-2000', 'Managed DID route id is not deterministic');
$assert($routes[0]['did'] === '+902001', 'DID value was not preserved');
$assert($routes[0]['dest_type'] === 'extension' && $routes[0]['dest'] === '2000', 'DID target is incorrect');
$assert(extension_managed_did($routes, '120', '2000') === '+902001', 'Managed DID lookup failed');

$routes = extension_sync_managed_did_rows($routes, '120', '2000', "'+902002", 'Test');
$assert(count($routes) === 1 && $routes[0]['did'] === '+902002', 'Excel-safe DID was not normalized');

$collision = false;
try {
    extension_sync_managed_did_rows($routes, '120', '2001', '+902002', 'Other');
} catch (InvalidArgumentException) {
    $collision = true;
}
$assert($collision, 'Duplicate DID must be rejected');

$routes = extension_sync_managed_did_rows($routes, '120', '2000', '');
$assert($routes === [], 'Clearing DID must remove only the managed route');

echo "extension DID tests passed\n";
