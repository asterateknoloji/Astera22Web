<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$migration = dirname(__DIR__) . '/migrations/063_visual_ivr_http_operations.sql';
$sql = file_get_contents($migration);
if ($sql === false || trim($sql) === '') {
    throw new RuntimeException('Visual IVR HTTP migration dosyası okunamadı');
}
$result = pbx_pg_admin($sql);
if (empty($result['ok'])) {
    throw new RuntimeException('Visual IVR HTTP şeması uygulanamadı: ' . ($result['output'] ?? ''));
}
$ok = false;
$rows = pbx_odbc_rows(
    "SELECT count(*)::integer AS table_count FROM information_schema.tables "
    . "WHERE table_schema='public' AND table_name IN ("
    . "'ivr_http_endpoints','ivr_http_secret_refs','ivr_node_http_operations',"
    . "'ivr_node_http_parameters','ivr_node_http_outputs')",
    $ok
);
if (!$ok || (int) ($rows[0]['table_count'] ?? 0) !== 5) {
    throw new RuntimeException('Visual IVR HTTP tabloları doğrulanamadı');
}
echo json_encode(
    ['ok' => true, 'migration' => '063_visual_ivr_http_operations', 'tables' => 5],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) . PHP_EOL;
