<?php
declare(strict_types=1);

final class AsteraIvrDbRuntimeException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}

interface AsteraIvrDbChannel
{
    public function get(string $name): string;
    public function set(string $name, string $value): void;
}

interface AsteraIvrDbOperationStore
{
    public function load(string $deptId, int $projectId, int $versionNumber, string $nodeKey): array;
}

interface AsteraIvrDbConnector
{
    public function connect(array $profile, string $username, string $password, ?string $tlsCa): PDO;
}

interface AsteraIvrDbDriverAdapter
{
    public function key(): string;
    public function label(): string;
    public function extension(): string;
    public function defaultPort(): ?int;
    public function quoteIdentifier(string $identifier): string;
    public function buildDsn(array $profile, ?string $tlsCa): string;
    public function options(array $profile, ?string $tlsCa): array;
    public function beginReadOnly(PDO $pdo, array $profile): void;
    public function limitSql(string $sql, int $maxRows): string;
    public function positionalParameters(): bool;
    public function capabilities(): array;
}

abstract class AsteraIvrDbAbstractAdapter implements AsteraIvrDbDriverAdapter
{
    public function positionalParameters(): bool
    {
        return false;
    }

    public function options(array $profile, ?string $tlsCa): array
    {
        return [];
    }

    public function quoteIdentifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $identifier) !== 1) {
            throw new AsteraIvrDbRuntimeException('identifier_rejected', 'Identifier is invalid');
        }
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function capabilities(): array
    {
        return [
            'named_parameters' => !$this->positionalParameters(),
            'read_only_session' => true,
            'server_limit' => true,
            'tls' => true,
        ];
    }
}

final class AsteraIvrDbPgsqlAdapter extends AsteraIvrDbAbstractAdapter
{
    public function key(): string { return 'pgsql'; }
    public function label(): string { return 'PostgreSQL'; }
    public function extension(): string { return 'pdo_pgsql'; }
    public function defaultPort(): ?int { return 5432; }

    public function buildDsn(array $profile, ?string $tlsCa): string
    {
        $mode = match ((string) $profile['tls_mode']) {
            'disable', 'prefer', 'require' => (string) $profile['tls_mode'],
            'verify_ca' => 'verify-ca', 'verify_full' => 'verify-full',
            default => throw new AsteraIvrDbRuntimeException('tls_mode_rejected', 'TLS mode is invalid'),
        };
        $dsn = 'pgsql:host=' . $profile['host'] . ';port=' . (int) $profile['port']
            . ';dbname=' . $profile['database_name'] . ';connect_timeout='
            . $this->timeoutSeconds($profile) . ';sslmode=' . $mode;
        return $tlsCa === null ? $dsn : $dsn . ';sslrootcert=' . $tlsCa;
    }

    public function beginReadOnly(PDO $pdo, array $profile): void
    {
        $pdo->beginTransaction();
        $pdo->exec('SET TRANSACTION READ ONLY');
        $pdo->exec('SET LOCAL statement_timeout = ' . (int) $profile['timeout_ms']);
        if ((string) ($profile['schema_name'] ?? '') !== '') {
            $pdo->exec('SET LOCAL search_path TO ' . $this->quoteIdentifier((string) $profile['schema_name']));
        }
    }

    public function limitSql(string $sql, int $maxRows): string
    {
        return $sql . ' LIMIT ' . max(1, $maxRows);
    }

    private function timeoutSeconds(array $profile): int
    {
        return max(1, (int) ceil(((int) $profile['timeout_ms']) / 1000));
    }
}

final class AsteraIvrDbMysqlAdapter extends AsteraIvrDbAbstractAdapter
{
    public function key(): string { return 'mysql'; }
    public function label(): string { return 'MySQL / MariaDB'; }
    public function extension(): string { return 'pdo_mysql'; }
    public function defaultPort(): ?int { return 3306; }

    public function quoteIdentifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $identifier) !== 1) {
            throw new AsteraIvrDbRuntimeException('identifier_rejected', 'Identifier is invalid');
        }
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    public function buildDsn(array $profile, ?string $tlsCa): string
    {
        return 'mysql:host=' . $profile['host'] . ';port=' . (int) $profile['port']
            . ';dbname=' . $profile['database_name'] . ';charset=utf8mb4';
    }

    public function options(array $profile, ?string $tlsCa): array
    {
        $options = [];
        if ((string) $profile['tls_mode'] !== 'disable') {
            if (defined('PDO::MYSQL_ATTR_SSL_CIPHER')) {
                $options[PDO::MYSQL_ATTR_SSL_CIPHER] = 'DEFAULT';
            }
            if ($tlsCa !== null && defined('PDO::MYSQL_ATTR_SSL_CA')) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $tlsCa;
            }
            if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] =
                    in_array((string) $profile['tls_mode'], ['verify_ca', 'verify_full'], true);
            }
        }
        return $options;
    }

    public function beginReadOnly(PDO $pdo, array $profile): void
    {
        $pdo->exec('SET SESSION MAX_EXECUTION_TIME=' . (int) $profile['timeout_ms']);
        $pdo->exec('SET TRANSACTION READ ONLY');
        $pdo->beginTransaction();
    }

    public function limitSql(string $sql, int $maxRows): string
    {
        return $sql . ' LIMIT ' . max(1, $maxRows);
    }
}

final class AsteraIvrDbSqlsrvAdapter extends AsteraIvrDbAbstractAdapter
{
    public function key(): string { return 'sqlsrv'; }
    public function label(): string { return 'Microsoft SQL Server'; }
    public function extension(): string { return 'pdo_sqlsrv'; }
    public function defaultPort(): ?int { return 1433; }

    public function quoteIdentifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $identifier) !== 1) {
            throw new AsteraIvrDbRuntimeException('identifier_rejected', 'Identifier is invalid');
        }
        return '[' . str_replace(']', ']]', $identifier) . ']';
    }

    public function buildDsn(array $profile, ?string $tlsCa): string
    {
        $verify = in_array((string) $profile['tls_mode'], ['verify_ca', 'verify_full'], true);
        return 'sqlsrv:Server=' . $profile['host'] . ',' . (int) $profile['port']
            . ';Database=' . $profile['database_name']
            . ';Encrypt=' . ((string) $profile['tls_mode'] === 'disable' ? '0' : '1')
            . ';TrustServerCertificate=' . ($verify ? '0' : '1')
            . ';LoginTimeout=' . max(1, (int) ceil(((int) $profile['timeout_ms']) / 1000));
    }

    public function beginReadOnly(PDO $pdo, array $profile): void
    {
        $pdo->exec('SET LOCK_TIMEOUT ' . (int) $profile['timeout_ms']);
        $pdo->beginTransaction();
    }

    public function limitSql(string $sql, int $maxRows): string
    {
        return preg_replace('/^\s*SELECT\s+/i', 'SELECT TOP (' . max(1, $maxRows) . ') ', $sql, 1) ?? $sql;
    }

    public function capabilities(): array
    {
        return array_replace(parent::capabilities(), [
            'read_only_session' => false,
            'read_only_requirement' => 'login_must_be_read_only',
        ]);
    }
}

final class AsteraIvrDbOdbcAdapter extends AsteraIvrDbAbstractAdapter
{
    public function key(): string { return 'odbc'; }
    public function label(): string { return 'ODBC (Oracle / SQL Server / Enterprise)'; }
    public function extension(): string { return 'pdo_odbc'; }
    public function defaultPort(): ?int { return null; }
    public function positionalParameters(): bool { return true; }

    public function buildDsn(array $profile, ?string $tlsCa): string
    {
        return 'odbc:' . (string) $profile['dsn_name'];
    }

    public function beginReadOnly(PDO $pdo, array $profile): void
    {
        $pdo->beginTransaction();
    }

    public function limitSql(string $sql, int $maxRows): string
    {
        return $sql;
    }

    public function capabilities(): array
    {
        return array_replace(parent::capabilities(), [
            'read_only_session' => false,
            'read_only_requirement' => 'system_dsn_login_must_be_read_only',
            'server_limit' => false,
            'tls' => 'system_dsn',
        ]);
    }
}

final class AsteraIvrDbOracleAdapter extends AsteraIvrDbAbstractAdapter
{
    public function key(): string { return 'oracle'; }
    public function label(): string { return 'Oracle (native PDO OCI)'; }
    public function extension(): string { return 'pdo_oci'; }
    public function defaultPort(): ?int { return 1521; }

    public function buildDsn(array $profile, ?string $tlsCa): string
    {
        return 'oci:dbname=//' . $profile['host'] . ':' . (int) $profile['port']
            . '/' . $profile['database_name'] . ';charset=AL32UTF8';
    }

    public function beginReadOnly(PDO $pdo, array $profile): void
    {
        $pdo->beginTransaction();
        $pdo->exec('SET TRANSACTION READ ONLY');
    }

    public function limitSql(string $sql, int $maxRows): string
    {
        return 'SELECT * FROM (' . $sql . ') WHERE ROWNUM <= ' . max(1, $maxRows);
    }
}

final class AsteraIvrDbAdapters
{
    /** @return array<string,AsteraIvrDbDriverAdapter> */
    public static function all(): array
    {
        $adapters = [
            new AsteraIvrDbPgsqlAdapter(),
            new AsteraIvrDbMysqlAdapter(),
            new AsteraIvrDbSqlsrvAdapter(),
            new AsteraIvrDbOdbcAdapter(),
            new AsteraIvrDbOracleAdapter(),
        ];
        $result = [];
        foreach ($adapters as $adapter) {
            $result[$adapter->key()] = $adapter;
        }
        return $result;
    }

    public static function get(string $driver): AsteraIvrDbDriverAdapter
    {
        $adapter = self::all()[$driver] ?? null;
        if (!$adapter) {
            throw new AsteraIvrDbRuntimeException('driver_rejected', 'Database driver is not allowed');
        }
        if (!extension_loaded($adapter->extension())) {
            throw new AsteraIvrDbRuntimeException('driver_unavailable', 'Required PDO driver is unavailable');
        }
        return $adapter;
    }
}

final class AsteraIvrDbPdoStore implements AsteraIvrDbOperationStore
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function load(string $deptId, int $projectId, int $versionNumber, string $nodeKey): array
    {
        $query = $this->pdo->prepare(
            'SELECT n.node_id,o.operation_id,o.operation_key,o.operation_kind,o.sql_statement,'
            . 'o.timeout_ms,o.max_rows,o.max_output_bytes,c.connection_key,c.driver,c.host,c.port,'
            . 'c.database_name,c.schema_name,c.dsn_name,c.read_only,c.tls_mode,c.tls_ca_provider_ref,'
            . 'c.username_provider_ref,c.password_provider_ref,c.allow_private '
            . 'FROM ivr_projects p '
            . 'JOIN ivr_versions v ON v.project_id=p.project_id AND v.dept_id=p.dept_id '
            . 'JOIN ivr_nodes n ON n.version_id=v.version_id AND n.dept_id=v.dept_id '
            . 'JOIN ivr_node_db_operations nd ON nd.node_id=n.node_id '
            . 'AND nd.version_id=n.version_id AND nd.dept_id=n.dept_id '
            . 'JOIN ivr_db_operations o ON o.operation_id=nd.operation_id '
            . 'AND o.dept_id=nd.dept_id '
            . 'JOIN ivr_db_connections c ON c.connection_id=o.connection_id '
            . 'AND c.dept_id=o.dept_id AND c.enabled=TRUE '
            . 'WHERE p.dept_id=:dept AND p.project_id=:project '
            . 'AND v.version_number=:version AND n.node_key=:node'
        );
        $query->execute([
            'dept' => $deptId, 'project' => $projectId,
            'version' => $versionNumber, 'node' => $nodeKey,
        ]);
        $operation = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($operation)) {
            throw new AsteraIvrDbRuntimeException('operation_not_found', 'Database operation was not found');
        }

        $parameters = $this->pdo->prepare(
            'SELECT d.parameter_name,d.value_type,d.required,d.max_length,b.source_type,'
            . 'b.variable_name,b.literal_value,b.secret_provider_ref '
            . 'FROM ivr_node_db_parameters b '
            . 'JOIN ivr_db_operation_parameters d '
            . 'ON d.operation_parameter_id=b.operation_parameter_id AND d.dept_id=b.dept_id '
            . 'WHERE b.dept_id=:dept AND b.version_id=:version AND b.node_id=:node '
            . 'ORDER BY d.parameter_index'
        );
        $parameters->execute([
            'dept' => $deptId, 'version' => $this->versionId($deptId, $projectId, $versionNumber),
            'node' => $operation['node_id'],
        ]);
        $operation['parameters'] = $parameters->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $outputs = $this->pdo->prepare(
            'SELECT d.field_name,d.value_type,d.required,b.variable_name,b.variable_scope,b.inheritance '
            . 'FROM ivr_node_db_outputs b JOIN ivr_db_operation_outputs d '
            . 'ON d.operation_output_id=b.operation_output_id AND d.dept_id=b.dept_id '
            . 'WHERE b.dept_id=:dept AND b.version_id=:version AND b.node_id=:node '
            . 'ORDER BY d.output_index'
        );
        $outputs->execute([
            'dept' => $deptId, 'version' => $this->versionId($deptId, $projectId, $versionNumber),
            'node' => $operation['node_id'],
        ]);
        $operation['outputs'] = $outputs->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return $operation;
    }

    private function versionId(string $deptId, int $projectId, int $versionNumber): int
    {
        $query = $this->pdo->prepare(
            'SELECT version_id FROM ivr_versions '
            . 'WHERE dept_id=:dept AND project_id=:project AND version_number=:version'
        );
        $query->execute(['dept' => $deptId, 'project' => $projectId, 'version' => $versionNumber]);
        return (int) $query->fetchColumn();
    }
}

final class AsteraIvrDbPdoConnector implements AsteraIvrDbConnector
{
    public function connect(array $profile, string $username, string $password, ?string $tlsCa): PDO
    {
        $adapter = AsteraIvrDbAdapters::get((string) $profile['driver']);
        $timeout = max(1, (int) ceil(((int) $profile['timeout_ms']) / 1000));
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => $timeout,
        ];
        return new PDO(
            $adapter->buildDsn($profile, $tlsCa),
            $username,
            $password,
            array_replace($options, $adapter->options($profile, $tlsCa))
        );
    }
}

final class AsteraIvrDbRuntime
{
    public function __construct(
        private readonly AsteraIvrDbOperationStore $store,
        private readonly AsteraIvrDbConnector $connector,
        private readonly ?Closure $resolver = null,
        private readonly ?Closure $hostAuthorizer = null
    ) {
    }

    public function execute(
        string $deptId,
        int $projectId,
        int $versionNumber,
        string $nodeKey,
        AsteraIvrDbChannel $channel
    ): array {
        $started = microtime(true);
        try {
            $this->validateInvocation($deptId, $projectId, $versionNumber, $nodeKey);
            $operation = $this->store->load($deptId, $projectId, $versionNumber, $nodeKey);
            self::validateSql((string) $operation['sql_statement']);
            $adapter = AsteraIvrDbAdapters::get((string) $operation['driver']);
            $this->authorizeHost($operation);
            $username = $this->secret((string) $operation['username_provider_ref']);
            $password = $this->secret((string) $operation['password_provider_ref']);
            $tlsCa = (string) ($operation['tls_ca_provider_ref'] ?? '') !== ''
                ? $this->secret((string) $operation['tls_ca_provider_ref']) : null;
            $pdo = $this->connector->connect($operation, $username, $password, $tlsCa);
            $adapter->beginReadOnly($pdo, $operation);
            $bindings = $this->bindings($operation, $channel);
            $sql = $adapter->limitSql((string) $operation['sql_statement'], (int) $operation['max_rows']);
            if ($adapter->positionalParameters()) {
                [$sql, $ordered] = $this->positionalSql($sql, $bindings);
                $statement = $pdo->prepare($sql);
                foreach ($ordered as $index => [$value, $pdoType]) {
                    $statement->bindValue($index + 1, $value, $pdoType);
                }
            } else {
                $statement = $pdo->prepare($sql);
                foreach ($bindings as $name => [$value, $pdoType]) {
                    $statement->bindValue(':' . $name, $value, $pdoType);
                }
            }
            $statement->execute();
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            $pdo->rollBack();
            if (!is_array($row)) {
                $this->setStatus($channel, 'NOT_FOUND', '');
                $this->audit($deptId, $projectId, $versionNumber, $nodeKey, 'not_found', '', $started);
                return ['ok' => true, 'status' => 'not_found'];
            }
            $this->mapOutputs($operation, $row, $channel);
            $this->setStatus($channel, 'SUCCESS', '');
            $this->audit($deptId, $projectId, $versionNumber, $nodeKey, 'success', '', $started);
            return ['ok' => true, 'status' => 'success'];
        } catch (Throwable $exception) {
            $code = $exception instanceof AsteraIvrDbRuntimeException
                ? $exception->errorCode : $this->pdoErrorCode($exception);
            $status = $code === 'timeout' ? 'TIMEOUT' : 'ERROR';
            $this->setStatus($channel, $status, $code);
            $this->audit($deptId, $projectId, $versionNumber, $nodeKey, strtolower($status), $code, $started);
            return ['ok' => false, 'status' => strtolower($status), 'error' => $code];
        }
    }

    public static function validateSql(string $sql): void
    {
        $trimmed = trim($sql);
        if ($trimmed === '' || strlen($trimmed) > 65535
            || preg_match('/(?:--|\/\*|\*\/|#)/', $trimmed) === 1
            || str_contains($trimmed, ';')
            || preg_match('/^\s*SELECT\b/is', $trimmed) !== 1
            || preg_match('/\b(?:INSERT|UPDATE|DELETE|MERGE|UPSERT|ALTER|CREATE|DROP|TRUNCATE|GRANT|REVOKE|'
                . 'COPY|LOAD|CALL|DO|EXECUTE|VACUUM|ANALYZE|ATTACH|DETACH|INTO|BULK|WAITFOR|'
                . 'PG_SLEEP|SLEEP|BENCHMARK|DBLINK|LO_IMPORT|LO_EXPORT|OPENROWSET|OPENQUERY|'
                . 'OPENDATASOURCE|XP_[A-Z0-9_]*|SP_[A-Z0-9_]*|DBMS_[A-Z0-9_]*|UTL_[A-Z0-9_]*|'
                . 'SET_CONFIG|PG_TERMINATE_BACKEND|PG_CANCEL_BACKEND|GET_LOCK|RELEASE_LOCK)\b/i', $trimmed) === 1) {
            throw new AsteraIvrDbRuntimeException('sql_rejected', 'Only one read-only SELECT statement is allowed');
        }
        preg_match_all('/(?<!:):([A-Za-z][A-Za-z0-9_]{0,63})\b/', $trimmed, $matches);
        if (count($matches[1] ?? []) !== count(array_unique($matches[1] ?? []))) {
            throw new AsteraIvrDbRuntimeException(
                'sql_rejected',
                'Each named placeholder may appear only once'
            );
        }
    }

    private function bindings(array $operation, AsteraIvrDbChannel $channel): array
    {
        $sql = (string) $operation['sql_statement'];
        preg_match_all('/(?<!:):([A-Za-z][A-Za-z0-9_]{0,63})\b/', $sql, $matches);
        $placeholders = array_values(array_unique($matches[1] ?? []));
        $bindings = [];
        foreach ((array) $operation['parameters'] as $parameter) {
            $name = (string) $parameter['parameter_name'];
            $source = (string) $parameter['source_type'];
            $value = match ($source) {
                'variable' => $channel->get((string) $parameter['variable_name']),
                'literal' => (string) $parameter['literal_value'],
                'secret_ref' => $this->secret((string) $parameter['secret_provider_ref']),
                default => throw new AsteraIvrDbRuntimeException('parameter_source_rejected', 'Parameter source is invalid'),
            };
            if ($value === '' && !(bool) $parameter['required']) {
                $bindings[$name] = [null, PDO::PARAM_NULL];
                continue;
            }
            if (strlen($value) > (int) $parameter['max_length']
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
                throw new AsteraIvrDbRuntimeException('invalid_parameter', 'Parameter value is invalid');
            }
            $bindings[$name] = $this->typedValue($value, (string) $parameter['value_type']);
        }
        if (array_diff($placeholders, array_keys($bindings)) || array_diff(array_keys($bindings), $placeholders)) {
            throw new AsteraIvrDbRuntimeException('invalid_parameter', 'Parameter definitions do not match SQL placeholders');
        }
        return $bindings;
    }

    private function positionalSql(string $sql, array $bindings): array
    {
        $ordered = [];
        $rewritten = preg_replace_callback(
            '/(?<!:):([A-Za-z][A-Za-z0-9_]{0,63})\b/',
            static function (array $match) use (&$ordered, $bindings): string {
                if (!isset($bindings[$match[1]])) {
                    throw new AsteraIvrDbRuntimeException(
                        'invalid_parameter',
                        'SQL placeholder has no binding'
                    );
                }
                $ordered[] = $bindings[$match[1]];
                return '?';
            },
            $sql
        );
        if (!is_string($rewritten)) {
            throw new AsteraIvrDbRuntimeException('sql_rejected', 'SQL parameter rewrite failed');
        }
        return [$rewritten, $ordered];
    }

    private function typedValue(string $value, string $type): array
    {
        return match ($type) {
            'string' => [$value, PDO::PARAM_STR],
            'integer' => preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) === 1
                ? [(int) $value, PDO::PARAM_INT]
                : throw new AsteraIvrDbRuntimeException('invalid_parameter', 'Integer parameter is invalid'),
            'number' => is_numeric($value)
                ? [$value, PDO::PARAM_STR]
                : throw new AsteraIvrDbRuntimeException('invalid_parameter', 'Number parameter is invalid'),
            'boolean' => in_array(strtolower($value), ['1', '0', 'true', 'false'], true)
                ? [in_array(strtolower($value), ['1', 'true'], true), PDO::PARAM_BOOL]
                : throw new AsteraIvrDbRuntimeException('invalid_parameter', 'Boolean parameter is invalid'),
            default => throw new AsteraIvrDbRuntimeException('invalid_parameter', 'Parameter type is invalid'),
        };
    }

    private function mapOutputs(array $operation, array $row, AsteraIvrDbChannel $channel): void
    {
        $total = 0;
        foreach ((array) $operation['outputs'] as $output) {
            $field = (string) $output['field_name'];
            if (!array_key_exists($field, $row)) {
                if ((bool) $output['required']) {
                    throw new AsteraIvrDbRuntimeException('output_missing', 'Required result field is missing');
                }
                $value = '';
            } else {
                $value = $this->normalizeOutput($row[$field], (string) $output['value_type']);
            }
            $total += strlen($value);
            if ($total > (int) $operation['max_output_bytes'] || strlen($value) > 4096) {
                throw new AsteraIvrDbRuntimeException('output_oversize', 'Database output exceeded configured limit');
            }
            $channel->set($this->outputVariable($output), $value);
        }
    }

    private function normalizeOutput(mixed $value, string $type): string
    {
        if ($value === null) {
            return '';
        }
        $text = (string) $value;
        if ($type === 'integer' && preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $text) !== 1) {
            throw new AsteraIvrDbRuntimeException('output_type', 'Result is not an integer');
        }
        if ($type === 'number' && !is_numeric($text)) {
            throw new AsteraIvrDbRuntimeException('output_type', 'Result is not a number');
        }
        if ($type === 'boolean') {
            $normalized = strtolower($text);
            if (!in_array($normalized, ['1', '0', 'true', 'false', 't', 'f'], true)) {
                throw new AsteraIvrDbRuntimeException('output_type', 'Result is not a boolean');
            }
            $text = in_array($normalized, ['1', 'true', 't'], true) ? '1' : '0';
        } elseif (!in_array($type, ['string', 'integer', 'number'], true)) {
            throw new AsteraIvrDbRuntimeException('output_type', 'Result type is invalid');
        }
        return preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text) ?? '';
    }

    private function authorizeHost(array $operation): void
    {
        if ((string) $operation['driver'] === 'odbc') {
            $dsn = (string) ($operation['dsn_name'] ?? '');
            $allowedDsns = array_filter(array_map(
                'trim',
                explode(',', (string) getenv('ASTERA_IVR_DB_ODBC_DSN_ALLOWLIST'))
            ));
            if (preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $dsn) !== 1
                || !in_array($dsn, $allowedDsns, true)) {
                throw new AsteraIvrDbRuntimeException(
                    'dsn_not_allowlisted',
                    'ODBC system DSN is not allowlisted'
                );
            }
            return;
        }
        $host = strtolower(rtrim((string) $operation['host'], '.'));
        if (preg_match('/^[a-z0-9.-]{1,253}$/D', $host) !== 1
            || in_array($host, ['localhost', 'localhost.localdomain'], true)
            || str_ends_with($host, '.localhost')) {
            throw new AsteraIvrDbRuntimeException('host_rejected', 'Database host is invalid');
        }
        if ($this->hostAuthorizer !== null && !($this->hostAuthorizer)($host, $operation)) {
            throw new AsteraIvrDbRuntimeException('host_not_allowlisted', 'Database host is not allowlisted');
        }
        if ($this->hostAuthorizer === null) {
            $allowed = array_filter(array_map('trim', explode(',', (string) getenv('ASTERA_IVR_DB_HOST_ALLOWLIST'))));
            if (!in_array($host, $allowed, true)) {
                throw new AsteraIvrDbRuntimeException('host_not_allowlisted', 'Database host is not allowlisted');
            }
        }
        $addresses = ($this->resolver ?? Closure::fromCallable([$this, 'resolveHost']))($host);
        if (!is_array($addresses) || !$addresses) {
            throw new AsteraIvrDbRuntimeException('dns_failed', 'Database host did not resolve');
        }
        foreach ($addresses as $address) {
            $isPublic = filter_var(
                $address,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;
            if (!$isPublic && !(bool) $operation['allow_private']) {
                throw new AsteraIvrDbRuntimeException('private_host_rejected', 'Private database host is not approved');
            }
        }
    }

    private function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $address = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
            if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $addresses[] = $address;
            }
        }
        return array_values(array_unique($addresses));
    }

    private function secret(string $reference): string
    {
        if (preg_match('/^env:(ASTERA_IVR_DB_[A-Z0-9_]{1,96}(?:_USER|_PASSWORD|_TLS_CA)?)$/D', $reference, $match) !== 1) {
            throw new AsteraIvrDbRuntimeException('secret_ref_rejected', 'Secret provider reference is invalid');
        }
        $value = getenv($match[1]);
        if ($value === false || $value === '') {
            throw new AsteraIvrDbRuntimeException('missing_secret', 'Required database secret is unavailable');
        }
        return $value;
    }

    private function outputVariable(array $output): string
    {
        $name = (string) $output['variable_name'];
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $name) !== 1) {
            throw new AsteraIvrDbRuntimeException('output_rejected', 'Output variable is invalid');
        }
        if ((string) $output['variable_scope'] === 'local') {
            return 'LOCAL(' . $name . ')';
        }
        return match ((string) $output['inheritance']) {
            'none' => $name, 'single' => '_' . $name, 'recursive' => '__' . $name,
            default => throw new AsteraIvrDbRuntimeException('output_rejected', 'Output inheritance is invalid'),
        };
    }

    private function validateInvocation(string $deptId, int $projectId, int $versionNumber, string $nodeKey): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $deptId) !== 1
            || $projectId < 1 || $versionNumber < 1
            || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $nodeKey) !== 1) {
            throw new AsteraIvrDbRuntimeException('invalid_operation_id', 'Database operation identifier is invalid');
        }
    }

    private function setStatus(AsteraIvrDbChannel $channel, string $status, string $error): void
    {
        $channel->set('ASTERA_DB_STATUS', $status);
        $channel->set('ASTERA_DB_ERROR', $error);
    }

    private function pdoErrorCode(Throwable $exception): string
    {
        if ($exception instanceof PDOException
            && (str_contains(strtolower($exception->getMessage()), 'timeout')
                || in_array((string) $exception->getCode(), ['57014', 'HYT00', 'HYT01'], true))) {
            return 'timeout';
        }
        return 'runtime_error';
    }

    private function audit(
        string $deptId,
        int $projectId,
        int $versionNumber,
        string $nodeKey,
        string $result,
        string $error,
        float $started
    ): void {
        if (!function_exists('openlog') || !defined('LOG_LOCAL0')) {
            return;
        }
        openlog('astera-ivr-db', LOG_PID, LOG_LOCAL0);
        syslog(
            $result === 'success' || $result === 'not_found' ? LOG_INFO : LOG_WARNING,
            sprintf(
                'dept=%s project=%d version=%d node=%s result=%s error=%s duration_ms=%d',
                $deptId, $projectId, $versionNumber, $nodeKey, $result,
                $error === '' ? '-' : $error,
                (int) round((microtime(true) - $started) * 1000)
            )
        );
        closelog();
    }
}
