<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$migration = dirname(__DIR__) . '/migrations/065_visual_ivr_context_designer.sql';
$sql = file_get_contents($migration);
if ($sql === false || trim($sql) === '') {
    throw new RuntimeException('Visual IVR context designer migration dosyası okunamadı');
}
$result = pbx_pg_admin($sql);
if (empty($result['ok'])) {
    throw new RuntimeException('Visual IVR context designer şeması uygulanamadı: ' . ($result['output'] ?? ''));
}
$ok = false;
$rows = pbx_odbc_rows(
    "SELECT count(*)::integer AS table_count FROM information_schema.tables "
    . "WHERE table_schema='public' AND table_name IN "
    . "('ivr_context_entries','ivr_node_time_conditions','ivr_node_reads')",
    $ok
);
if (!$ok || (int) ($rows[0]['table_count'] ?? 0) !== 3) {
    throw new RuntimeException('Visual IVR context designer tabloları doğrulanamadı');
}
echo json_encode(
    ['ok' => true, 'migration' => '065_visual_ivr_context_designer', 'tables' => 3],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) . PHP_EOL;
