#!/usr/bin/php
<?php
declare(strict_types=1);

require_once getenv('ASTERA_IVR_DB_LIBRARY')
    ?: '/usr/share/astera/agi/visual_ivr_db_runtime.php';

$secretFile = '/etc/astera/ivr-db.env';
if (is_readable($secretFile)) {
    $secrets = parse_ini_file($secretFile, false, INI_SCANNER_RAW);
    foreach (is_array($secrets) ? $secrets : [] as $name => $value) {
        if (preg_match('/^ASTERA_IVR_DB_[A-Z0-9_]{1,110}$/D', (string) $name) === 1) {
            putenv((string) $name . '=' . (string) $value);
        }
    }
}

final class AsteraDbAgiChannel implements AsteraIvrDbChannel
{
    public function get(string $name): string
    {
        $response = $this->command('GET VARIABLE ' . $name);
        return preg_match('/^200 result=1 \((.*)\)\s*$/D', $response, $match) === 1
            ? $match[1] : '';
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
            throw new AsteraIvrDbRuntimeException('agi_disconnected', 'Asterisk closed the AGI session');
        }
        return rtrim($line, "\r\n");
    }
}

while (($line = fgets(STDIN)) !== false && rtrim($line, "\r\n") !== '') {
}

$channel = new AsteraDbAgiChannel();
try {
    $panelDsn = getenv('ASTERA_DB_DSN') ?: 'pgsql:dbname=' . (getenv('ASTERA_DB_NAME') ?: 'asterisk');
    $panel = new PDO(
        $panelDsn,
        getenv('ASTERA_DB_USER') ?: null,
        getenv('ASTERA_DB_PASSWORD') ?: null,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    (new AsteraIvrDbRuntime(
        new AsteraIvrDbPdoStore($panel),
        new AsteraIvrDbPdoConnector()
    ))->execute(
        (string) ($argv[1] ?? ''),
        (int) ($argv[2] ?? 0),
        (int) ($argv[3] ?? 0),
        (string) ($argv[4] ?? ''),
        $channel
    );
} catch (Throwable) {
    try {
        $channel->set('ASTERA_DB_STATUS', 'ERROR');
        $channel->set('ASTERA_DB_ERROR', 'runtime_bootstrap');
    } catch (Throwable) {
    }
    openlog('astera-ivr-db', LOG_PID, LOG_LOCAL0);
    syslog(LOG_ERR, 'result=error error=runtime_bootstrap');
    closelog();
}

exit(0);
