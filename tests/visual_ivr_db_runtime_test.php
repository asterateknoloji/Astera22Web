<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/visual_ivr_db_runtime.php';
require_once dirname(__DIR__) . '/includes/visual_ivr.php';
require_once dirname(__DIR__) . '/includes/visual_ivr_contexts.php';
require_once dirname(__DIR__) . '/includes/visual_ivr_db_admin.php';

function db_runtime_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class DbRuntimeTestStore implements AsteraIvrDbOperationStore
{
    public function __construct(private readonly array|Throwable $operation)
    {
    }

    public function load(string $deptId, int $projectId, int $versionNumber, string $nodeKey): array
    {
        if ($this->operation instanceof Throwable) {
            throw $this->operation;
        }
        return $this->operation;
    }
}

final class DbRuntimeTestStatement extends PDOStatement
{
    public array $bindings = [];

    public function __construct(private readonly array|false $row)
    {
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bindings[(string) $param] = $value;
        return true;
    }

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->row;
    }
}

final class DbRuntimeTestPdo extends PDO
{
    public DbRuntimeTestStatement $statement;
    private bool $transaction = false;

    public function __construct(array|false $row)
    {
        $this->statement = new DbRuntimeTestStatement($row);
    }

    public function beginTransaction(): bool
    {
        return $this->transaction = true;
    }

    public function rollBack(): bool
    {
        $this->transaction = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->transaction;
    }

    public function exec(string $statement): int|false
    {
        return 0;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return $this->statement;
    }
}

final class DbRuntimeTestConnector implements AsteraIvrDbConnector
{
    public ?DbRuntimeTestPdo $pdo = null;

    public function __construct(private readonly array|false|Throwable $row)
    {
    }

    public function connect(array $profile, string $username, string $password, ?string $tlsCa): PDO
    {
        if ($this->row instanceof Throwable) {
            throw $this->row;
        }
        return $this->pdo = new DbRuntimeTestPdo($this->row);
    }
}

final class DbRuntimeTestChannel implements AsteraIvrDbChannel
{
    public function __construct(public array $values = [])
    {
    }

    public function get(string $name): string
    {
        return (string) ($this->values[$name] ?? '');
    }

    public function set(string $name, string $value): void
    {
        $this->values[$name] = $value;
    }
}

function db_runtime_operation(array $overrides = []): array
{
    return array_replace([
        'driver' => 'mysql', 'host' => 'db.internal.example', 'port' => 3306,
        'database_name' => 'crm', 'schema_name' => 'public', 'read_only' => true,
        'tls_mode' => 'require', 'tls_ca_provider_ref' => null,
        'username_provider_ref' => 'env:ASTERA_IVR_DB_CRM_USER',
        'password_provider_ref' => 'env:ASTERA_IVR_DB_CRM_PASSWORD',
        'allow_private' => true, 'operation_kind' => 'select_one',
        'sql_statement' => 'SELECT customer_name FROM customers WHERE customer_no = :customer_no',
        'timeout_ms' => 1000, 'max_rows' => 1, 'max_output_bytes' => 4096,
        'parameters' => [[
            'parameter_name' => 'customer_no', 'value_type' => 'string',
            'required' => true, 'max_length' => 64, 'source_type' => 'variable',
            'variable_name' => 'CustomerNo', 'literal_value' => null,
            'secret_provider_ref' => null,
        ]],
        'outputs' => [[
            'field_name' => 'customer_name', 'value_type' => 'string', 'required' => true,
            'variable_name' => 'CustomerName', 'variable_scope' => 'channel',
            'inheritance' => 'none',
        ]],
    ], $overrides);
}

putenv('ASTERA_IVR_DB_CRM_USER=runtime-user');
putenv('ASTERA_IVR_DB_CRM_PASSWORD=runtime-password');
$connector = new DbRuntimeTestConnector(['customer_name' => 'Ada']);
$channel = new DbRuntimeTestChannel(['CustomerNo' => "42' OR 1=1 --"]);
$runtime = new AsteraIvrDbRuntime(
    new DbRuntimeTestStore(db_runtime_operation()),
    $connector,
    static fn(string $host): array => ['10.10.20.30'],
    static fn(string $host, array $profile): bool => $host === 'db.internal.example'
);
$result = $runtime->execute('tenant_01', 7, 3, 'lookup', $channel);
db_runtime_assert(
    $result['ok'] && $channel->values['CustomerName'] === 'Ada',
    'DB success failed: ' . json_encode($result)
);
db_runtime_assert(
    $connector->pdo?->statement->bindings[':customer_no'] === "42' OR 1=1 --",
    'SQL injection input was not bound as data'
);
db_runtime_assert($channel->values['ASTERA_DB_STATUS'] === 'SUCCESS', 'Success status missing');

$notFound = (new AsteraIvrDbRuntime(
    new DbRuntimeTestStore(db_runtime_operation()),
    new DbRuntimeTestConnector(false),
    static fn(string $host): array => ['10.10.20.30'],
    static fn(): bool => true
))->execute('tenant_01', 7, 3, 'lookup', new DbRuntimeTestChannel(['CustomerNo' => '404']));
db_runtime_assert($notFound['status'] === 'not_found', 'not_found branch failed');

foreach ([
    'UPDATE customers SET customer_name=:customer_no',
    'SELECT 1; SELECT 2',
    'SELECT pg_sleep(10)',
    'SELECT 1 /* bypass */',
    'SELECT customer_name INTO copied_customers FROM customers',
    "SELECT * FROM OPENROWSET(BULK 'file', SINGLE_CLOB) AS x",
] as $sql) {
    try {
        AsteraIvrDbRuntime::validateSql($sql);
        throw new RuntimeException('Unsafe SQL was accepted: ' . $sql);
    } catch (AsteraIvrDbRuntimeException $exception) {
        db_runtime_assert($exception->errorCode === 'sql_rejected', 'Wrong SQL rejection code');
    }
}

$invalid = (new AsteraIvrDbRuntime(
    new DbRuntimeTestStore(db_runtime_operation([
        'parameters' => array_replace(db_runtime_operation()['parameters'], [[
            'parameter_name' => 'customer_no', 'value_type' => 'integer',
            'required' => true, 'max_length' => 64, 'source_type' => 'variable',
            'variable_name' => 'CustomerNo', 'literal_value' => null, 'secret_provider_ref' => null,
        ]]),
    ])),
    new DbRuntimeTestConnector(['customer_name' => 'x']),
    static fn(string $host): array => ['10.10.20.30'],
    static fn(): bool => true
))->execute('tenant_01', 7, 3, 'lookup', new DbRuntimeTestChannel(['CustomerNo' => 'not-a-number']));
db_runtime_assert($invalid['error'] === 'invalid_parameter', 'Invalid parameter was accepted');

putenv('ASTERA_IVR_DB_CRM_PASSWORD');
$missingSecret = $runtime->execute(
    'tenant_01', 7, 3, 'lookup', new DbRuntimeTestChannel(['CustomerNo' => '42'])
);
db_runtime_assert($missingSecret['error'] === 'missing_secret', 'Missing secret was accepted');
putenv('ASTERA_IVR_DB_CRM_PASSWORD=runtime-password');

$crossTenant = (new AsteraIvrDbRuntime(
    new DbRuntimeTestStore(new AsteraIvrDbRuntimeException('operation_not_found', 'tenant mismatch')),
    new DbRuntimeTestConnector(false)
))->execute('tenant_02', 7, 3, 'lookup', new DbRuntimeTestChannel());
db_runtime_assert($crossTenant['error'] === 'operation_not_found', 'Cross-tenant operation was accepted');

$timeout = (new AsteraIvrDbRuntime(
    new DbRuntimeTestStore(db_runtime_operation()),
    new DbRuntimeTestConnector(new AsteraIvrDbRuntimeException('timeout', 'mock timeout')),
    static fn(string $host): array => ['10.10.20.30'],
    static fn(): bool => true
))->execute('tenant_01', 7, 3, 'lookup', new DbRuntimeTestChannel(['CustomerNo' => '42']));
db_runtime_assert($timeout['status'] === 'timeout', 'Timeout branch failed');

$adapters = AsteraIvrDbAdapters::all();
db_runtime_assert(
    array_keys($adapters) === ['pgsql', 'mysql', 'sqlsrv', 'odbc', 'oracle'],
    'Driver adapter registry mismatch'
);
$adapterProfile = [
    'host' => 'db.example.test', 'port' => 5432, 'database_name' => 'crm',
    'schema_name' => 'public', 'dsn_name' => null, 'tls_mode' => 'require',
    'timeout_ms' => 1500,
];
db_runtime_assert(
    str_starts_with($adapters['pgsql']->buildDsn($adapterProfile, null), 'pgsql:host='),
    'PostgreSQL DSN adapter failed'
);
$mysqlProfile = array_replace($adapterProfile, ['port' => 3306]);
db_runtime_assert(
    str_contains($adapters['mysql']->buildDsn($mysqlProfile, null), 'charset=utf8mb4')
    && $adapters['mysql']->quoteIdentifier('customer_id') === '`customer_id`',
    'MySQL/MariaDB adapter failed'
);
$sqlsrvProfile = array_replace($adapterProfile, ['port' => 1433, 'tls_mode' => 'verify_full']);
db_runtime_assert(
    str_starts_with($adapters['sqlsrv']->buildDsn($sqlsrvProfile, null), 'sqlsrv:Server=')
    && str_contains($adapters['sqlsrv']->limitSql('SELECT id FROM customers', 1), 'TOP (1)'),
    'SQL Server adapter failed'
);
$odbcProfile = array_replace($adapterProfile, [
    'host' => '', 'port' => null, 'database_name' => '', 'dsn_name' => 'ERP_PROD',
    'tls_mode' => 'driver_managed',
]);
db_runtime_assert(
    $adapters['odbc']->buildDsn($odbcProfile, null) === 'odbc:ERP_PROD'
    && $adapters['odbc']->positionalParameters()
    && $adapters['odbc']->capabilities()['tls'] === 'system_dsn',
    'ODBC adapter failed'
);
db_runtime_assert(
    str_starts_with(
        $adapters['oracle']->buildDsn(array_replace($adapterProfile, ['port' => 1521]), null),
        'oci:dbname=//'
    ),
    'Oracle adapter failed'
);
$availableDriverKeys = array_column(array_filter(
    visual_ivr_db_driver_catalog(),
    static fn(array $driver): bool => $driver['available']
), 'key');
foreach ($adapters as $adapter) {
    db_runtime_assert(
        extension_loaded($adapter->extension())
            === in_array($adapter->key(), $availableDriverKeys, true),
        'Driver availability catalog mismatch'
    );
    if (!extension_loaded($adapter->extension())) {
        try {
            AsteraIvrDbAdapters::get($adapter->key());
            throw new RuntimeException('Unavailable driver was accepted: ' . $adapter->key());
        } catch (AsteraIvrDbRuntimeException $exception) {
            db_runtime_assert(
                $exception->errorCode === 'driver_unavailable',
                'Unavailable driver error was not explicit'
            );
        }
    }
}

if (in_array('--live-pg', $argv, true)) {
    db_runtime_assert(extension_loaded('pdo_pgsql'), 'Live PostgreSQL driver is unavailable');
    $liveProfile = array_replace($adapterProfile, [
        'driver' => 'pgsql', 'host' => '/var/run/postgresql', 'port' => 5432,
        'database_name' => 'asterisk', 'schema_name' => 'public', 'tls_mode' => 'disable',
    ]);
    $live = (new AsteraIvrDbPdoConnector())->connect($liveProfile, 'postgres', '', null);
    $adapters['pgsql']->beginReadOnly($live, $liveProfile);
    db_runtime_assert((int) $live->query('SELECT 1')->fetchColumn() === 1, 'Live PostgreSQL SELECT failed');
    $live->rollBack();
    echo "Live PostgreSQL adapter test: OK\n";
}

$document = ['variableDefinitions' => [[
    'key' => 'customer_name', 'name' => 'CustomerName', 'type' => 'string',
    'defaultKind' => 'runtime', 'defaultValue' => null, 'description' => '',
    'scope' => 'channel', 'inheritance' => 'none', 'sensitive' => false,
]], 'contexts' => [[
    'key' => 'main', 'name' => 'Main', 'sourceAlias' => 'main',
    'description' => '', 'role' => 'entry', 'status' => 'draft',
    'entries' => [['key' => 'primary', 'pattern' => 's', 'primary' => true]],
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'label' => 'Start', 'config' => []],
        ['id' => 'lookup', 'type' => 'db_query', 'label' => 'Lookup', 'config' => [
            'operationRef' => 'customer_lookup',
            'bindings' => [['name' => 'customer_no', 'sourceType' => 'literal', 'value' => '42']],
            'outputs' => [[
                'field' => 'customer_name', 'definitionRef' => 'customer_name',
                'name' => 'CustomerName', 'scope' => 'channel',
                'inheritance' => 'none', 'valueType' => 'string',
            ]],
        ]],
        ['id' => 'ok', 'type' => 'hangup', 'label' => 'OK', 'config' => []],
        ['id' => 'nf', 'type' => 'hangup', 'label' => 'NF', 'config' => []],
        ['id' => 'error', 'type' => 'hangup', 'label' => 'Error', 'config' => []],
        ['id' => 'timeout', 'type' => 'hangup', 'label' => 'Timeout', 'config' => []],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'lookup', 'sourcePort' => 'out'],
        ['id' => 'e2', 'source' => 'lookup', 'target' => 'ok', 'sourcePort' => 'success'],
        ['id' => 'e3', 'source' => 'lookup', 'target' => 'nf', 'sourcePort' => 'not_found'],
        ['id' => 'e4', 'source' => 'lookup', 'target' => 'error', 'sourcePort' => 'error'],
        ['id' => 'e5', 'source' => 'lookup', 'target' => 'timeout', 'sourcePort' => 'timeout'],
    ],
]]];
putenv('ASTERA_IVR_DB_RUNTIME_ENABLED=1');
$installedDbAgi = '/var/lib/asterisk/agi-bin/astera_db_operation.php';
putenv('ASTERA_IVR_DB_AGI_PATH=' . (
    is_executable($installedDbAgi)
        ? $installedDbAgi
        : dirname(__DIR__) . '/bin/astera_db_operation.php'
));
foreach ([13, 22] as $asterisk) {
    $compiled = visual_ivr_compile_document($document, 'tenant_01', 7, 3, $asterisk);
    db_runtime_assert(
        str_contains($compiled['dialplan'], 'AGI(astera_db_operation.php,tenant_01,7,3,lookup)')
        && str_contains($compiled['dialplan'], 'ASTERA_DB_STATUS')
        && !str_contains($compiled['dialplan'], 'customer_lookup')
        && !str_contains($compiled['dialplan'], 'SELECT customer_name'),
        'Asterisk ' . $asterisk . ' DB compiler golden mismatch'
    );
}

echo "Visual IVR DB runtime tests: OK\n";
