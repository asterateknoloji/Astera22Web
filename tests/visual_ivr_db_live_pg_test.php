<?php
declare(strict_types=1);

$library = (string) ($argv[1] ?? '');
if ($library === '' || !is_readable($library)) {
    throw new RuntimeException('Runtime library path is required');
}
require_once $library;

if (!extension_loaded('pdo_pgsql')) {
    throw new RuntimeException('pdo_pgsql is unavailable');
}
$profile = [
    'driver' => 'pgsql',
    'host' => '/var/run/postgresql',
    'port' => 5432,
    'database_name' => 'asterisk',
    'schema_name' => 'public',
    'dsn_name' => null,
    'tls_mode' => 'disable',
    'timeout_ms' => 1500,
];
$adapter = AsteraIvrDbAdapters::get('pgsql');
$pdo = (new AsteraIvrDbPdoConnector())->connect($profile, 'postgres', '', null);
$adapter->beginReadOnly($pdo, $profile);
$statement = $pdo->prepare($adapter->limitSql(
    'SELECT version FROM astera_schema_migrations ORDER BY version DESC',
    1
));
$statement->execute();
$version = $statement->fetchColumn();
if (!is_string($version) || $version === '') {
    throw new RuntimeException('Live PostgreSQL adapter returned no migration');
}
$pdo->rollBack();
echo "Live PostgreSQL adapter test: OK ({$version})\n";
