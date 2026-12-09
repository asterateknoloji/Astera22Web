<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$migration = dirname(__DIR__) . '/migrations/069_visual_ivr_department_routes.sql';
$sql = file_get_contents($migration);
if ($sql === false || trim($sql) === '') {
    throw new RuntimeException('Visual IVR department route migration dosyası okunamadı');
}
$result = pbx_pg_admin($sql);
if (empty($result['ok'])) {
    throw new RuntimeException('Visual IVR department route şeması uygulanamadı: ' . ($result['output'] ?? ''));
}
$ok = false;
$rows = pbx_odbc_rows(
    "SELECT count(*)::integer AS table_count FROM information_schema.tables "
    . "WHERE table_schema='public' AND table_name='ivr_published_entries'",
    $ok
);
if (!$ok || (int) ($rows[0]['table_count'] ?? 0) !== 1) {
    throw new RuntimeException('Visual IVR published entry tablosu doğrulanamadı');
}
echo json_encode(
    ['ok' => true, 'migration' => '069_visual_ivr_department_routes'],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) . PHP_EOL;
