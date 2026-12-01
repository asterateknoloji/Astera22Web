<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$migration = dirname(__DIR__) . '/migrations/066_visual_ivr_database_operations.sql';
$sql = file_get_contents($migration);
if ($sql === false || trim($sql) === '') {
    throw new RuntimeException('Visual IVR DB migration dosyası okunamadı');
}
$result = pbx_pg_admin($sql);
if (empty($result['ok'])) {
    throw new RuntimeException('Visual IVR DB şeması uygulanamadı: ' . ($result['output'] ?? ''));
}
$ok = false;
$rows = pbx_odbc_rows(
    "SELECT count(*)::integer AS table_count FROM information_schema.tables "
    . "WHERE table_schema='public' AND table_name IN ("
    . "'ivr_db_connections','ivr_db_operations','ivr_db_operation_parameters',"
    . "'ivr_db_operation_outputs','ivr_node_db_operations','ivr_node_db_parameters',"
    . "'ivr_node_db_outputs')",
    $ok
);
if (!$ok || (int) ($rows[0]['table_count'] ?? 0) !== 7) {
    throw new RuntimeException('Visual IVR DB tabloları doğrulanamadı');
}
echo json_encode(
    ['ok' => true, 'migration' => '066_visual_ivr_database_operations', 'tables' => 7],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) . PHP_EOL;
