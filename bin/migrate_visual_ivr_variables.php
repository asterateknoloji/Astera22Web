<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$migration = dirname(__DIR__) . '/migrations/062_visual_ivr_variables.sql';
$sql = file_get_contents($migration);
if ($sql === false || trim($sql) === '') {
    throw new RuntimeException('Visual IVR variable migration dosyası okunamadı');
}
$result = pbx_pg_admin($sql);
if (empty($result['ok'])) {
    throw new RuntimeException('Visual IVR variable şeması uygulanamadı: ' . ($result['output'] ?? ''));
}
$ok = false;
$rows = pbx_odbc_rows(
    "SELECT count(*)::integer AS table_count FROM information_schema.tables "
    . "WHERE table_schema='public' "
    . "AND table_name IN ('ivr_node_variable_sets','ivr_node_variable_operands')",
    $ok
);
if (!$ok || (int) ($rows[0]['table_count'] ?? 0) !== 2) {
    throw new RuntimeException('Visual IVR variable tabloları doğrulanamadı');
}
echo json_encode(
    ['ok' => true, 'migration' => '062_visual_ivr_variables', 'tables' => 2],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) . PHP_EOL;
