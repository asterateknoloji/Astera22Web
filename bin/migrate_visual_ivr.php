<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$migration = dirname(__DIR__) . '/migrations/060_visual_ivr_designer.sql';
$sql = file_get_contents($migration);
if ($sql === false || trim($sql) === '') {
    throw new RuntimeException('Visual IVR migration dosyası okunamadı');
}
$result = pbx_pg_admin($sql);
if (empty($result['ok'])) {
    throw new RuntimeException('Visual IVR şeması uygulanamadı: ' . ($result['output'] ?? ''));
}
$ok = false;
$rows = pbx_odbc_rows(
    "SELECT count(*)::integer AS table_count FROM information_schema.tables "
    . "WHERE table_schema='public' AND table_name IN ("
    . "'ivr_projects','ivr_versions','ivr_nodes','ivr_edges','ivr_node_audio',"
    . "'ivr_node_dtmf_menus','ivr_node_dtmf_options','ivr_node_routes')",
    $ok
);
if (!$ok || (int) ($rows[0]['table_count'] ?? 0) !== 8) {
    throw new RuntimeException('Visual IVR tabloları doğrulanamadı');
}
echo json_encode(
    ['ok' => true, 'migration' => '060_visual_ivr_designer', 'tables' => 8],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) . PHP_EOL;
