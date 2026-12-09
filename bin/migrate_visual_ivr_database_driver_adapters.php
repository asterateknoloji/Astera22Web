<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$migration = dirname(__DIR__) . '/migrations/067_visual_ivr_database_driver_adapters.sql';
$sql = file_get_contents($migration);
if ($sql === false || trim($sql) === '') {
    throw new RuntimeException('Visual IVR DB driver adapter migration dosyası okunamadı');
}
$result = pbx_pg_admin($sql);
if (empty($result['ok'])) {
    throw new RuntimeException('Visual IVR DB driver adapter şeması uygulanamadı: ' . ($result['output'] ?? ''));
}
$ok = false;
$rows = pbx_odbc_rows(
    "SELECT driver,dsn_name FROM ivr_db_connections WHERE FALSE",
    $ok
);
if (!$ok) {
    throw new RuntimeException('Visual IVR DB driver adapter kolonları doğrulanamadı');
}
echo json_encode(
    ['ok' => true, 'migration' => '067_visual_ivr_database_driver_adapters'],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) . PHP_EOL;
