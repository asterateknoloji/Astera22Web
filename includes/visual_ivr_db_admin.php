<?php
declare(strict_types=1);

require_once __DIR__ . '/visual_ivr_db_runtime.php';

function visual_ivr_db_driver_catalog(): array
{
    $drivers = [];
    foreach (AsteraIvrDbAdapters::all() as $adapter) {
        $available = extension_loaded($adapter->extension());
        $drivers[] = [
            'key' => $adapter->key(),
            'label' => $adapter->label(),
            'extension' => $adapter->extension(),
            'available' => $available,
            'default_port' => $adapter->defaultPort(),
            'install_requirement' => $available
                ? null : 'PHP extension required: ' . $adapter->extension(),
            'capabilities' => $adapter->capabilities(),
        ];
    }
    return $drivers;
}

function visual_ivr_db_catalog(string $deptId): array
{
    $pdo = visual_ivr_pdo();
    $connections = $pdo->prepare(
        'SELECT c.connection_id,c.connection_key,c.display_name,c.driver,c.host,c.port,'
        . 'c.database_name,c.schema_name,c.dsn_name,c.read_only,c.tls_mode,c.tls_ca_provider_ref,'
        . 'c.username_provider_ref,c.password_provider_ref,c.allow_private,c.enabled,c.updated_at,'
        . 'count(o.operation_id) FILTER (WHERE o.enabled)::integer AS operation_count '
        . 'FROM ivr_db_connections c LEFT JOIN ivr_db_operations o '
        . 'ON o.connection_id=c.connection_id AND o.dept_id=c.dept_id '
        . 'WHERE c.dept_id=:dept GROUP BY c.connection_id '
        . 'ORDER BY c.display_name,c.connection_key'
    );
    $connections->execute(['dept' => $deptId]);
    $operations = $pdo->prepare(
        'SELECT o.operation_id,o.operation_key,o.display_name,o.revision,o.operation_kind,'
        . 'o.sql_statement,o.timeout_ms,o.max_rows,o.max_output_bytes,o.enabled,'
        . 'c.connection_key,c.display_name AS connection_name '
        . 'FROM ivr_db_operations o JOIN ivr_db_connections c '
        . 'ON c.connection_id=o.connection_id AND c.dept_id=o.dept_id '
        . 'WHERE o.dept_id=:dept ORDER BY o.operation_key,o.revision DESC'
    );
    $operations->execute(['dept' => $deptId]);
    $parameterQuery = $pdo->prepare(
        'SELECT parameter_name,value_type,required,max_length FROM ivr_db_operation_parameters '
        . 'WHERE dept_id=:dept AND operation_id=:operation ORDER BY parameter_index'
    );
    $outputQuery = $pdo->prepare(
        'SELECT field_name,value_type,required FROM ivr_db_operation_outputs '
        . 'WHERE dept_id=:dept AND operation_id=:operation ORDER BY output_index'
    );
    $operationRows = [];
    foreach ($operations->fetchAll() ?: [] as $row) {
        $parameterQuery->execute(['dept' => $deptId, 'operation' => $row['operation_id']]);
        $outputQuery->execute(['dept' => $deptId, 'operation' => $row['operation_id']]);
        $row['parameters'] = $parameterQuery->fetchAll() ?: [];
        $row['outputs'] = $outputQuery->fetchAll() ?: [];
        $operationRows[] = $row;
    }
    $runtimePath = getenv('ASTERA_IVR_DB_AGI_PATH')
        ?: '/var/lib/asterisk/agi-bin/astera_db_operation.php';
    return [
        'drivers' => visual_ivr_db_driver_catalog(),
        'connections' => $connections->fetchAll() ?: [],
        'operations' => $operationRows,
        'runtime' => [
            'configured' => getenv('ASTERA_IVR_DB_RUNTIME_ENABLED') === '1',
            'available' => is_file($runtimePath)
                && (PHP_OS_FAMILY === 'Windows' || is_executable($runtimePath)),
            'mode' => 'server-side-agi',
        ],
    ];
}

function visual_ivr_db_connection_save(string $deptId, array $input): array
{
    $id = max(0, (int) ($input['connection_id'] ?? 0));
    $key = trim((string) ($input['connection_key'] ?? ''));
    $name = trim((string) ($input['display_name'] ?? ''));
    $driver = trim((string) ($input['driver'] ?? ''));
    $adapters = AsteraIvrDbAdapters::all();
    $adapter = $adapters[$driver] ?? null;
    if (!$adapter) {
        throw new InvalidArgumentException('DB driver desteklenmiyor');
    }
    if (!extension_loaded($adapter->extension())) {
        throw new InvalidArgumentException(
            $adapter->label() . ' kullanılamıyor; gerekli PHP eklentisi: ' . $adapter->extension()
        );
    }
    $host = strtolower(rtrim(trim((string) ($input['host'] ?? '')), '.'));
    $portInput = trim((string) ($input['port'] ?? ''));
    $port = $driver === 'odbc' ? null
        : ($portInput !== '' ? (int) $portInput : $adapter->defaultPort());
    $database = trim((string) ($input['database_name'] ?? ''));
    $schema = trim((string) ($input['schema_name'] ?? ''));
    $dsnName = trim((string) ($input['dsn_name'] ?? ''));
    $tlsMode = $driver === 'odbc'
        ? 'driver_managed' : trim((string) ($input['tls_mode'] ?? 'require'));
    $tlsCa = trim((string) ($input['tls_ca_provider_ref'] ?? ''));
    $userRef = trim((string) ($input['username_provider_ref'] ?? ''));
    $passwordRef = trim((string) ($input['password_provider_ref'] ?? ''));
    $allowPrivate = !empty($input['allow_private']);
    $enabled = !array_key_exists('enabled', $input) || !empty($input['enabled']);
    if (preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $key) !== 1
        || $name === '' || mb_strlen($name) > 160
        || ($driver !== 'odbc' && preg_match('/^[A-Za-z0-9.-]{1,253}$/D', $host) !== 1)
        || ($driver !== 'odbc' && ($port === null || $port < 1 || $port > 65535))
        || ($driver !== 'odbc' && preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $database) !== 1)
        || ($driver === 'odbc' && preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $dsnName) !== 1)
        || ($schema !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $schema) !== 1)
        || !in_array($tlsMode, [
            'disable', 'prefer', 'require', 'verify_ca', 'verify_full', 'driver_managed',
        ], true)
        || preg_match('/^env:ASTERA_IVR_DB_[A-Z0-9_]{1,96}_USER$/D', $userRef) !== 1
        || preg_match('/^env:ASTERA_IVR_DB_[A-Z0-9_]{1,96}_PASSWORD$/D', $passwordRef) !== 1
        || ($tlsCa !== '' && preg_match('/^env:ASTERA_IVR_DB_[A-Z0-9_]{1,96}_TLS_CA$/D', $tlsCa) !== 1)) {
        throw new InvalidArgumentException('DB bağlantı profili alanları geçersiz');
    }
    if ($driver === 'odbc') {
        visual_ivr_db_assert_admin_dsn($dsnName);
        $host = '';
        $database = '';
        $schema = '';
    } else {
        visual_ivr_db_assert_admin_host($host, $allowPrivate);
        $dsnName = '';
    }
    $pdo = visual_ivr_pdo();
    if ($id > 0) {
        $query = $pdo->prepare(
            'UPDATE ivr_db_connections SET connection_key=:key,display_name=:name,driver=:driver,'
            . 'host=:host,port=:port,database_name=:database,schema_name=:schema,dsn_name=:dsn,read_only=TRUE,'
            . 'tls_mode=:tls_mode,tls_ca_provider_ref=:tls_ca,username_provider_ref=:user_ref,'
            . 'password_provider_ref=:password_ref,allow_private=:allow_private,enabled=:enabled,'
            . 'updated_at=now() WHERE dept_id=:dept AND connection_id=:id RETURNING connection_id'
        );
    } else {
        $query = $pdo->prepare(
            'INSERT INTO ivr_db_connections '
            . '(dept_id,connection_key,display_name,driver,host,port,database_name,schema_name,dsn_name,'
            . 'read_only,tls_mode,tls_ca_provider_ref,username_provider_ref,password_provider_ref,'
            . 'allow_private,enabled) VALUES '
            . '(:dept,:key,:name,:driver,:host,:port,:database,:schema,:dsn,TRUE,:tls_mode,:tls_ca,'
            . ':user_ref,:password_ref,:allow_private,:enabled) RETURNING connection_id'
        );
    }
    $query->execute([
        'dept' => $deptId, 'id' => $id, 'key' => $key, 'name' => $name,
        'driver' => $driver, 'host' => $host, 'port' => $port, 'database' => $database,
        'schema' => $schema === '' ? null : $schema, 'tls_mode' => $tlsMode,
        'dsn' => $dsnName === '' ? null : $dsnName,
        'tls_ca' => $tlsCa === '' ? null : $tlsCa, 'user_ref' => $userRef,
        'password_ref' => $passwordRef, 'allow_private' => $allowPrivate,
        'enabled' => $enabled,
    ]);
    $savedId = (int) $query->fetchColumn();
    if ($savedId < 1) {
        throw new RuntimeException('DB bağlantı profili bulunamadı');
    }
    return ['connection_id' => $savedId, 'connection_key' => $key];
}

function visual_ivr_db_operation_save(string $deptId, array $input): array
{
    $key = trim((string) ($input['operation_key'] ?? ''));
    $name = trim((string) ($input['display_name'] ?? ''));
    $connectionKey = trim((string) ($input['connection_key'] ?? ''));
    $kind = trim((string) ($input['operation_kind'] ?? 'select_one'));
    $sql = trim((string) ($input['sql_statement'] ?? ''));
    $timeout = (int) ($input['timeout_ms'] ?? 3000);
    $maxBytes = (int) ($input['max_output_bytes'] ?? 4096);
    if (preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $key) !== 1
        || $name === '' || mb_strlen($name) > 160
        || !in_array($kind, ['select_one', 'select_value'], true)
        || $timeout < 100 || $timeout > 30000
        || $maxBytes < 1 || $maxBytes > 65536) {
        throw new InvalidArgumentException('DB operasyon alanları geçersiz');
    }
    AsteraIvrDbRuntime::validateSql($sql);
    $parameters = visual_ivr_db_decode_rows($input['parameters'] ?? []);
    $outputs = visual_ivr_db_decode_rows($input['outputs'] ?? []);
    preg_match_all('/(?<!:):([A-Za-z][A-Za-z0-9_]{0,63})\b/', $sql, $matches);
    $sqlNames = array_values(array_unique($matches[1] ?? []));
    $parameterNames = [];
    foreach ($parameters as $parameter) {
        $parameterName = trim((string) ($parameter['name'] ?? $parameter['parameter_name'] ?? ''));
        $type = trim((string) ($parameter['type'] ?? $parameter['value_type'] ?? 'string'));
        $maxLength = (int) ($parameter['maxLength'] ?? $parameter['max_length'] ?? 1024);
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $parameterName) !== 1
            || isset($parameterNames[$parameterName])
            || !in_array($type, ['string', 'integer', 'number', 'boolean'], true)
            || $maxLength < 1 || $maxLength > 4096) {
            throw new InvalidArgumentException('DB operasyon parametresi geçersiz');
        }
        $parameterNames[$parameterName] = true;
    }
    if (array_diff($sqlNames, array_keys($parameterNames))
        || array_diff(array_keys($parameterNames), $sqlNames)) {
        throw new InvalidArgumentException('SQL placeholderları parametre tanımlarıyla birebir eşleşmelidir');
    }
    if (!$outputs || ($kind === 'select_value' && count($outputs) !== 1)) {
        throw new InvalidArgumentException('DB operasyon çıktıları geçersiz');
    }
    $outputNames = [];
    foreach ($outputs as $output) {
        $field = trim((string) ($output['field'] ?? $output['field_name'] ?? ''));
        $type = trim((string) ($output['type'] ?? $output['value_type'] ?? 'string'));
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $field) !== 1
            || isset($outputNames[$field])
            || !in_array($type, ['string', 'integer', 'number', 'boolean'], true)) {
            throw new InvalidArgumentException('DB operasyon çıktısı geçersiz');
        }
        $outputNames[$field] = true;
    }
    $pdo = visual_ivr_pdo();
    $pdo->beginTransaction();
    try {
        $connection = $pdo->prepare(
            'SELECT connection_id FROM ivr_db_connections '
            . 'WHERE dept_id=:dept AND connection_key=:key AND enabled=TRUE'
        );
        $connection->execute(['dept' => $deptId, 'key' => $connectionKey]);
        $connectionId = (int) $connection->fetchColumn();
        if ($connectionId < 1) {
            throw new InvalidArgumentException('Etkin DB bağlantı profili bulunamadı');
        }
        $revisionQuery = $pdo->prepare(
            'SELECT COALESCE(max(revision),0)+1 FROM ivr_db_operations '
            . 'WHERE dept_id=:dept AND operation_key=:key'
        );
        $revisionQuery->execute(['dept' => $deptId, 'key' => $key]);
        $revision = (int) $revisionQuery->fetchColumn();
        $disable = $pdo->prepare(
            'UPDATE ivr_db_operations SET enabled=FALSE '
            . 'WHERE dept_id=:dept AND operation_key=:key AND enabled=TRUE'
        );
        $disable->execute(['dept' => $deptId, 'key' => $key]);
        $insert = $pdo->prepare(
            'INSERT INTO ivr_db_operations '
            . '(dept_id,connection_id,operation_key,display_name,revision,operation_kind,'
            . 'sql_statement,timeout_ms,max_rows,max_output_bytes,enabled,created_by) '
            . 'VALUES (:dept,:connection,:key,:name,:revision,:kind,:sql,:timeout,1,:max_bytes,TRUE,:actor) '
            . 'RETURNING operation_id'
        );
        $insert->execute([
            'dept' => $deptId, 'connection' => $connectionId, 'key' => $key,
            'name' => $name, 'revision' => $revision, 'kind' => $kind, 'sql' => $sql,
            'timeout' => $timeout, 'max_bytes' => $maxBytes, 'actor' => visual_ivr_actor(),
        ]);
        $operationId = (int) $insert->fetchColumn();
        $parameterInsert = $pdo->prepare(
            'INSERT INTO ivr_db_operation_parameters '
            . '(operation_id,dept_id,parameter_index,parameter_name,value_type,required,max_length) '
            . 'VALUES (:operation,:dept,:index,:name,:type,:required,:max_length)'
        );
        foreach ($parameters as $index => $parameter) {
            $parameterInsert->execute([
                'operation' => $operationId, 'dept' => $deptId, 'index' => $index,
                'name' => trim((string) ($parameter['name'] ?? $parameter['parameter_name'])),
                'type' => trim((string) ($parameter['type'] ?? $parameter['value_type'] ?? 'string')),
                'required' => !array_key_exists('required', $parameter) || !empty($parameter['required']),
                'max_length' => (int) ($parameter['maxLength'] ?? $parameter['max_length'] ?? 1024),
            ]);
        }
        $outputInsert = $pdo->prepare(
            'INSERT INTO ivr_db_operation_outputs '
            . '(operation_id,dept_id,output_index,field_name,value_type,required) '
            . 'VALUES (:operation,:dept,:index,:field,:type,:required)'
        );
        foreach ($outputs as $index => $output) {
            $outputInsert->execute([
                'operation' => $operationId, 'dept' => $deptId, 'index' => $index,
                'field' => trim((string) ($output['field'] ?? $output['field_name'])),
                'type' => trim((string) ($output['type'] ?? $output['value_type'] ?? 'string')),
                'required' => !empty($output['required']),
            ]);
        }
        $pdo->commit();
        return ['operation_id' => $operationId, 'operation_key' => $key, 'revision' => $revision];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function visual_ivr_db_operation_disable(string $deptId, int $operationId): void
{
    $query = visual_ivr_pdo()->prepare(
        'UPDATE ivr_db_operations SET enabled=FALSE '
        . 'WHERE dept_id=:dept AND operation_id=:operation AND enabled=TRUE'
    );
    $query->execute(['dept' => $deptId, 'operation' => $operationId]);
    if ($query->rowCount() !== 1) {
        throw new InvalidArgumentException('Etkin DB operasyonu bulunamadı');
    }
}

function visual_ivr_db_connection_test(string $deptId, int $connectionId): array
{
    $started = microtime(true);
    try {
    $query = visual_ivr_pdo()->prepare(
        'SELECT c.*,1000 AS timeout_ms FROM ivr_db_connections c '
        . 'WHERE c.dept_id=:dept AND c.connection_id=:id AND c.enabled=TRUE'
    );
    $query->execute(['dept' => $deptId, 'id' => $connectionId]);
    $profile = $query->fetch();
    if (!$profile) {
        throw new InvalidArgumentException('DB bağlantı profili bulunamadı');
    }
    if ((string) $profile['driver'] === 'odbc') {
        visual_ivr_db_assert_admin_dsn((string) $profile['dsn_name']);
    } else {
        visual_ivr_db_assert_admin_host((string) $profile['host'], (bool) $profile['allow_private']);
    }
    $secret = static function (string $reference): string {
        if (preg_match('/^env:(ASTERA_IVR_DB_[A-Z0-9_]{1,110})$/D', $reference, $match) !== 1) {
            throw new InvalidArgumentException('Secret referansı geçersiz');
        }
        $value = getenv($match[1]);
        if ($value === false || $value === '') {
            throw new RuntimeException('Gerekli secret ortamda bulunamadı');
        }
        return $value;
    };
    $pdo = (new AsteraIvrDbPdoConnector())->connect(
        $profile,
        $secret((string) $profile['username_provider_ref']),
        $secret((string) $profile['password_provider_ref']),
        $profile['tls_ca_provider_ref'] ? $secret((string) $profile['tls_ca_provider_ref']) : null
    );
    $pdo->query('SELECT 1')->fetchColumn();
    return [
        'status' => 'success',
        'latency_ms' => (int) round((microtime(true) - $started) * 1000),
    ];
    } catch (Throwable $exception) {
        $error = 'connection_failed';
        if ($exception instanceof AsteraIvrDbRuntimeException
            && $exception->errorCode === 'driver_unavailable') {
            $error = 'driver_unavailable';
        } elseif ($exception instanceof PDOException) {
            $state = strtoupper((string) $exception->getCode());
            $message = strtolower($exception->getMessage());
            if (str_starts_with($state, '28') || str_contains($message, 'authentication')
                || str_contains($message, 'access denied') || str_contains($message, 'login failed')) {
                $error = 'authentication_failed';
            } elseif (str_starts_with($state, '08') || str_contains($message, 'connect')
                || str_contains($message, 'network') || str_contains($message, 'timeout')) {
                $error = 'network_failure';
            }
        }
        return [
            'status' => 'error',
            'error' => $error,
            'latency_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }
}

function visual_ivr_db_assert_admin_host(string $host, bool $allowPrivate): void
{
    $allowed = array_filter(array_map(
        static fn(string $item): string => strtolower(rtrim(trim($item), '.')),
        explode(',', (string) getenv('ASTERA_IVR_DB_HOST_ALLOWLIST'))
    ));
    if (!in_array(strtolower(rtrim($host, '.')), $allowed, true)) {
        throw new InvalidArgumentException('DB host yönetici allowlist kaydında değil');
    }
    $addresses = [];
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $addresses[] = $host;
    } else {
        foreach (dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $address = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
            if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $addresses[] = $address;
            }
        }
    }
    if (!$addresses) {
        throw new InvalidArgumentException('DB host DNS çözümlemesi başarısız');
    }
    foreach (array_unique($addresses) as $address) {
        $public = filter_var(
            $address,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
        if (!$public && !$allowPrivate) {
            throw new InvalidArgumentException('Özel ağ DB hostu açıkça onaylanmalıdır');
        }
    }
}

function visual_ivr_db_assert_admin_dsn(string $dsn): void
{
    $allowed = array_filter(array_map(
        'trim',
        explode(',', (string) getenv('ASTERA_IVR_DB_ODBC_DSN_ALLOWLIST'))
    ));
    if (!in_array($dsn, $allowed, true)) {
        throw new InvalidArgumentException('ODBC system DSN yönetici allowlist kaydında değil');
    }
}

function visual_ivr_db_decode_rows(mixed $value): array
{
    if (is_string($value)) {
        $decoded = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? array_values($decoded) : [];
    }
    return is_array($value) ? array_values($value) : [];
}
