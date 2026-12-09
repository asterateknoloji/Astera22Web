<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/visual_ivr_http_runtime.php';
require_once dirname(__DIR__) . '/includes/visual_ivr.php';
require_once dirname(__DIR__) . '/includes/visual_ivr_contexts.php';

function http_runtime_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class HttpRuntimeTestStore implements AsteraIvrHttpOperationStore
{
    public function __construct(public array $operation)
    {
    }

    public function load(string $deptId, int $projectId, int $versionNumber, string $nodeKey): array
    {
        return $this->operation;
    }
}

final class HttpRuntimeTestTransport implements AsteraIvrHttpTransport
{
    public array $requests = [];

    public function __construct(private readonly array|Throwable $result)
    {
    }

    public function send(array $request): array
    {
        $this->requests[] = $request;
        if ($this->result instanceof Throwable) {
            throw $this->result;
        }
        return $this->result;
    }
}

final class HttpRuntimeTestChannel implements AsteraIvrHttpChannel
{
    public array $values;

    public function __construct(array $values = [])
    {
        $this->values = $values;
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

function http_runtime_operation(array $overrides = []): array
{
    return array_replace([
        'http_method' => 'GET',
        'request_path' => '/api/Operation/validateuser',
        'request_mode' => 'query',
        'timeout_ms' => 1000,
        'max_response_bytes' => 1024,
        'expected_response_type' => 'string',
        'redirect_limit' => 0,
        'endpoint_key' => 'validationApi',
        'scheme' => 'https',
        'host' => 'api.example.com',
        'port' => 443,
        'base_path' => '',
        'allow_private' => false,
        'variable_name' => 'HasAccountSonuc',
        'variable_scope' => 'channel',
        'inheritance' => 'none',
        'value_type' => 'string',
        'parameters' => [
            [
                'parameter_name' => 'IdentityNumber', 'source_type' => 'variable',
                'variable_name' => 'CustomerNo', 'literal_value' => null, 'provider_ref' => null,
            ],
            [
                'parameter_name' => 'Password', 'source_type' => 'secret_ref',
                'variable_name' => null, 'literal_value' => null,
                'provider_ref' => 'env:ASTERA_IVR_SECRET_CUSTOMER_PASSWORD',
            ],
        ],
    ], $overrides);
}

$publicResolver = static fn(string $host): array => ['93.184.216.34'];
putenv('ASTERA_IVR_SECRET_CUSTOMER_PASSWORD=test-only-secret');
$successTransport = new HttpRuntimeTestTransport([
    'status' => 200, 'body' => 'valid', 'content_type' => 'text/plain',
]);
$channel = new HttpRuntimeTestChannel(['CustomerNo' => '12345678901']);
$success = (new AsteraIvrHttpRuntime(
    new HttpRuntimeTestStore(http_runtime_operation()),
    $successTransport,
    $publicResolver
))->execute('tenant_01', 1, 1, 'request', $channel);
http_runtime_assert($success['ok'] === true, 'Mock HTTP success failed');
http_runtime_assert($channel->values['HasAccountSonuc'] === 'valid', 'Response was not assigned');
http_runtime_assert($channel->values['ASTERA_HTTP_STATUS'] === 'SUCCESS', 'Success status missing');
$request = $successTransport->requests[0];
http_runtime_assert(
    str_contains($request['url'], 'IdentityNumber=12345678901')
    && str_contains($request['url'], 'Password=test-only-secret'),
    'Parameters were not RFC3986 encoded'
);

foreach ([
    'http_error' => new HttpRuntimeTestTransport([
        'status' => 503, 'body' => 'unavailable', 'content_type' => 'text/plain',
    ]),
    'timeout' => new HttpRuntimeTestTransport(
        new AsteraIvrHttpRuntimeException('timeout', 'mock timeout')
    ),
    'oversize' => new HttpRuntimeTestTransport(
        new AsteraIvrHttpRuntimeException('response_oversize', 'mock oversize')
    ),
] as $expected => $transport) {
    $channel = new HttpRuntimeTestChannel(['CustomerNo' => '123']);
    $result = (new AsteraIvrHttpRuntime(
        new HttpRuntimeTestStore(http_runtime_operation()),
        $transport,
        $publicResolver
    ))->execute('tenant_01', 1, 1, 'request', $channel);
    $error = $expected === 'http_error' ? 'http_status' : ($expected === 'oversize' ? 'response_oversize' : 'timeout');
    http_runtime_assert($result['ok'] === false && $result['error'] === $error, $expected . ' was not rejected');
    http_runtime_assert($channel->values['ASTERA_HTTP_STATUS'] === 'ERROR', $expected . ' status missing');
}

$ssrfTransport = new HttpRuntimeTestTransport([
    'status' => 200, 'body' => 'should-not-run', 'content_type' => 'text/plain',
]);
$ssrf = (new AsteraIvrHttpRuntime(
    new HttpRuntimeTestStore(http_runtime_operation()),
    $ssrfTransport,
    static fn(string $host): array => ['169.254.169.254']
))->execute('tenant_01', 1, 1, 'request', new HttpRuntimeTestChannel(['CustomerNo' => '123']));
http_runtime_assert($ssrf['error'] === 'ssrf_rejected', 'SSRF destination was accepted');
http_runtime_assert($ssrfTransport->requests === [], 'Transport ran after SSRF rejection');

putenv('ASTERA_IVR_SECRET_CUSTOMER_PASSWORD');
$missingSecret = (new AsteraIvrHttpRuntime(
    new HttpRuntimeTestStore(http_runtime_operation()),
    new HttpRuntimeTestTransport(['status' => 200, 'body' => 'x', 'content_type' => 'text/plain']),
    $publicResolver
))->execute('tenant_01', 1, 1, 'request', new HttpRuntimeTestChannel(['CustomerNo' => '123']));
http_runtime_assert($missingSecret['error'] === 'missing_secret', 'Missing secret was accepted');

$document = ['contexts' => [[
    'key' => 'main', 'name' => 'Main', 'sourceAlias' => 'main',
    'description' => '', 'role' => 'entry', 'status' => 'draft',
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'label' => 'Start', 'config' => []],
        ['id' => 'request', 'type' => 'http_request', 'label' => 'Validate', 'config' => [
            'endpointRef' => 'validationApi', 'method' => 'GET',
            'path' => '/api/Operation/validateuser', 'requestMode' => 'query',
            'timeoutMs' => 3000, 'maxResponseBytes' => 65536,
            'responseType' => 'string', 'redirectLimit' => 0,
            'parameters' => [
                ['name' => 'IdentityNumber', 'sourceType' => 'variable', 'value' => 'CustomerNo'],
                ['name' => 'Password', 'sourceType' => 'secret_ref', 'value' => 'customerPassword'],
            ],
            'output' => [
                'name' => 'HasAccountSonuc', 'scope' => 'channel',
                'inheritance' => 'none', 'valueType' => 'string',
            ],
        ]],
        ['id' => 'ok', 'type' => 'hangup', 'label' => 'OK', 'config' => []],
        ['id' => 'error', 'type' => 'hangup', 'label' => 'Error', 'config' => []],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'request', 'sourcePort' => 'out'],
        ['id' => 'e2', 'source' => 'request', 'target' => 'ok', 'sourcePort' => 'success'],
        ['id' => 'e3', 'source' => 'request', 'target' => 'error', 'sourcePort' => 'error'],
    ],
]]];
putenv('ASTERA_IVR_HTTP_RUNTIME_ENABLED=1');
$installedAgi = '/var/lib/asterisk/agi-bin/astera_http_operation.php';
putenv(
    'ASTERA_IVR_HTTP_AGI_PATH='
    . (is_executable($installedAgi) ? $installedAgi : dirname(__DIR__) . '/bin/astera_http_operation.php')
);
foreach ([13, 22] as $asteriskVersion) {
    $compiled = visual_ivr_compile_document($document, 'tenant_01', 7, 3, $asteriskVersion);
    http_runtime_assert($compiled['deploy_ready'] === true, 'Runtime compiler remained preview-only');
    http_runtime_assert(
        str_contains($compiled['dialplan'], 'AGI(astera_http_operation.php,tenant_01,7,3,request)')
        && str_contains($compiled['dialplan'], 'ASTERA_HTTP_STATUS')
        && !str_contains($compiled['dialplan'], 'validationApi')
        && !str_contains($compiled['dialplan'], 'customerPassword'),
        'Asterisk ' . $asteriskVersion . ' compiler golden mismatch'
    );
}

echo "Visual IVR HTTP runtime tests: OK\n";
