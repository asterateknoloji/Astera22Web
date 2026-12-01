<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$migration = dirname(__DIR__) . '/migrations/068_visual_ivr_publish_artifacts.sql';
$sql = file_get_contents($migration);
if ($sql === false || trim($sql) === '') {
    throw new RuntimeException('Visual IVR publish migration dosyası okunamadı');
}
$result = pbx_pg_admin($sql);
if (empty($result['ok'])) {
    throw new RuntimeException('Visual IVR publish şeması uygulanamadı: ' . ($result['output'] ?? ''));
}
$ok = false;
pbx_odbc_rows('SELECT publish_id,artifact_checksum FROM ivr_publish_records WHERE FALSE', $ok);
if (!$ok) {
    throw new RuntimeException('Visual IVR publish tablosu doğrulanamadı');
}
echo json_encode(
    ['ok' => true, 'migration' => '068_visual_ivr_publish_artifacts'],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) . PHP_EOL;
