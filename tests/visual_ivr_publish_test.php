<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/visual_ivr_contexts.php';
require_once dirname(__DIR__) . '/includes/visual_ivr_publish.php';

function publish_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$compiled = [
    'target' => 'asterisk-22',
    'entry_context' => 'astera-vivr-tenant-a-p1v3-main-a1b2c3d4',
    'ir' => [
        'entryContextKey' => 'main',
        'contexts' => [[
            'key' => 'main',
            'entries' => [
                ['pattern' => '_2000', 'primary' => true, 'callerIdMatch' => null],
            ],
        ]],
    ],
    'dialplan' => "; preview header\n[astera-vivr-tenant-a-p1v3-main-a1b2c3d4]\n"
        . "exten => s,1,NoOp(test)\n same => n,Hangup()\n",
];
$artifact = visual_ivr_publish_render_artifact($compiled, 'tenant-a', 'welcome', 12, 3);
$second = visual_ivr_publish_render_artifact($compiled, 'tenant-a', 'welcome', 12, 3);
publish_assert($artifact === $second, 'Artifact üretimi idempotent değil');

$preflight = visual_ivr_publish_preflight($artifact);
publish_assert($preflight['ok'], 'Geçerli artifact preflight tarafından reddedildi');
publish_assert(count($preflight['contexts']) === 1, 'Context listesi yanlış');
publish_assert(
    !visual_ivr_publish_preflight($artifact . "\n[astera-vivr-tenant-a-p1v3-main-a1b2c3d4]\n")['ok'],
    'Tekrarlı context kabul edildi'
);

$projectOne = visual_ivr_publish_artifact_name('tenant-a', 'welcome', 3, 22);
$projectTwo = visual_ivr_publish_artifact_name('tenant-a', 'support', 3, 22);
publish_assert($projectOne !== $projectTwo, 'Çoklu proje artifact adları çakışıyor');

$tenantOne = visual_ivr_context_compiled_name('tenant-a', 1, 3, 'main', 'main');
$tenantTwo = visual_ivr_context_compiled_name('tenant-b', 1, 3, 'main', 'main');
publish_assert($tenantOne !== $tenantTwo, 'Tenant context adları çakışıyor');

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'astera-vivr-publish-' . bin2hex(random_bytes(5));
$firstWrite = visual_ivr_publish_atomic_write($directory, $projectOne, $artifact);
$secondWrite = visual_ivr_publish_atomic_write($directory, $projectOne, $artifact);
publish_assert($firstWrite['created'], 'İlk atomik yazma oluşturulmadı');
publish_assert(!$secondWrite['created'], 'Aynı artifact yeniden yazıldı');
publish_assert(hash('sha256', $artifact) === $firstWrite['checksum'], 'Checksum yanlış');

$routes = visual_ivr_publish_entry_routes($compiled);
publish_assert(count($routes) === 1 && $routes[0]['pattern'] === '_2000', 'Entry route çıkarılamadı');
publish_assert(
    visual_ivr_route_patterns_overlap('_2000', '2000'),
    'Eşdeğer exact/pattern route çakışması bulunamadı'
);
$routeContent = visual_ivr_render_department_routes('tenant-a', [[
    'extension_pattern' => '_2000',
    'target_context' => $compiled['entry_context'],
    'target_extension' => '_2000',
]]);
publish_assert(
    str_contains(
        $routeContent,
        'exten => _2000,1,Goto(astera-vivr-tenant-a-p1v3-main-a1b2c3d4,_2000,1)'
    ),
    'Departman route stub yanlış üretildi'
);
$routeWrite = visual_ivr_route_atomic_replace($directory, 'dept_tenant-a.conf', $routeContent);
publish_assert($routeWrite['changed'], 'İlk route yazımı değişiklik olarak işaretlenmedi');
$routeSecond = visual_ivr_route_atomic_replace($directory, 'dept_tenant-a.conf', $routeContent);
publish_assert(!$routeSecond['changed'], 'Aynı route dosyası yeniden yazıldı');

@unlink($firstWrite['path']);
@unlink($routeWrite['path']);
@unlink($directory . DIRECTORY_SEPARATOR . '.publish.lock');
@unlink($directory . DIRECTORY_SEPARATOR . '.routes.lock');
@rmdir($directory);

echo "Visual IVR publish tests: OK\n";
