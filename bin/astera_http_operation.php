#!/usr/bin/php
<?php
declare(strict_types=1);

$runtimeLibrary = getenv('ASTERA_IVR_HTTP_LIBRARY')
    ?: '/usr/share/astera/agi/visual_ivr_http_runtime.php';
require_once $runtimeLibrary;

$secretFile = '/etc/astera/ivr-http.env';
if (is_readable($secretFile)) {
    $secrets = parse_ini_file($secretFile, false, INI_SCANNER_RAW);
    foreach (is_array($secrets) ? $secrets : [] as $name => $value) {
        if (preg_match('/^ASTERA_IVR_SECRET_[A-Z0-9_]{1,96}$/D', (string) $name) === 1) {
            putenv((string) $name . '=' . (string) $value);
        }
    }
}

final class AsteraAgiChannel implements AsteraIvrHttpChannel
{
    public function get(string $name): string
    {
        $response = $this->command('GET VARIABLE ' . $name);
        if (preg_match('/^200 result=1 \((.*)\)\s*$/D', $response, $match) === 1) {
            return $match[1];
        }
        return '';
    }

    public function set(string $name, string $value): void
    {
        $safeName = preg_replace('/[^A-Za-z0-9_()]/', '', $name) ?? '';
        $safeValue = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', ' ', ' '], $value);
        $this->command('SET VARIABLE ' . $safeName . ' "' . $safeValue . '"');
    }

    private function command(string $command): string
    {
        fwrite(STDOUT, $command . "\n");
        fflush(STDOUT);
        $line = fgets(STDIN);
        if ($line === false) {
            throw new AsteraIvrHttpRuntimeException('agi_disconnected', 'Asterisk closed the AGI session');
        }
        return rtrim($line, "\r\n");
    }
}

while (($line = fgets(STDIN)) !== false) {
    if (rtrim($line, "\r\n") === '') {
        break;
    }
}

$deptId = (string) ($argv[1] ?? '');
$projectId = (int) ($argv[2] ?? 0);
$versionNumber = (int) ($argv[3] ?? 0);
$nodeKey = (string) ($argv[4] ?? '');
$channel = new AsteraAgiChannel();

try {
    $database = getenv('ASTERA_DB_NAME') ?: 'asterisk';
    $dsn = getenv('ASTERA_DB_DSN') ?: 'pgsql:dbname=' . $database;
    $user = getenv('ASTERA_DB_USER') ?: '';
    $password = getenv('ASTERA_DB_PASSWORD') ?: '';
    $pdo = new PDO(
        $dsn,
        $user !== '' ? $user : null,
        $password !== '' ? $password : null,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_PERSISTENT => false,
        ]
    );
    $runtime = new AsteraIvrHttpRuntime(
        new AsteraIvrHttpPdoStore($pdo),
        new AsteraIvrHttpCurlTransport()
    );
    $runtime->execute($deptId, $projectId, $versionNumber, $nodeKey, $channel);
} catch (Throwable $exception) {
    try {
        $channel->set('ASTERA_HTTP_STATUS', 'ERROR');
        $channel->set('ASTERA_HTTP_ERROR', 'runtime_bootstrap');
        $channel->set('ASTERA_HTTP_CODE', '0');
        $channel->set('ASTERA_HTTP_TRUNCATED', '0');
    } catch (Throwable) {
    }
    openlog('astera-ivr-http', LOG_PID, LOG_LOCAL0);
    syslog(LOG_ERR, 'result=error error=runtime_bootstrap');
    closelog();
}

exit(0);
