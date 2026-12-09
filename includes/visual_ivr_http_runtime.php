<?php
declare(strict_types=1);

final class AsteraIvrHttpRuntimeException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}

interface AsteraIvrHttpChannel
{
    public function get(string $name): string;
    public function set(string $name, string $value): void;
}

interface AsteraIvrHttpOperationStore
{
    public function load(string $deptId, int $projectId, int $versionNumber, string $nodeKey): array;
}

interface AsteraIvrHttpTransport
{
    /** @return array{status:int,body:string,content_type:string} */
    public function send(array $request): array;
}

final class AsteraIvrHttpPdoStore implements AsteraIvrHttpOperationStore
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function load(string $deptId, int $projectId, int $versionNumber, string $nodeKey): array
    {
        $statement = $this->pdo->prepare(
            'SELECT n.node_id,ho.http_method,ho.request_path,ho.request_mode,ho.timeout_ms,'
            . 'ho.max_response_bytes,ho.expected_response_type,ho.redirect_limit,'
            . 'e.endpoint_key,e.scheme,e.host,e.port,e.base_path,e.allow_private,'
            . 'o.variable_name,o.variable_scope,o.inheritance,o.value_type '
            . 'FROM ivr_projects p '
            . 'JOIN ivr_versions v ON v.project_id=p.project_id AND v.dept_id=p.dept_id '
            . 'JOIN ivr_nodes n ON n.version_id=v.version_id AND n.dept_id=v.dept_id '
            . 'JOIN ivr_node_http_operations ho ON ho.node_id=n.node_id '
            . 'AND ho.version_id=n.version_id AND ho.dept_id=n.dept_id '
            . 'JOIN ivr_http_endpoints e ON e.endpoint_id=ho.endpoint_id '
            . 'AND e.dept_id=ho.dept_id AND e.enabled=TRUE '
            . 'JOIN ivr_node_http_outputs o ON o.node_id=ho.node_id '
            . 'AND o.version_id=ho.version_id AND o.dept_id=ho.dept_id '
            . 'WHERE p.dept_id=:dept AND p.project_id=:project '
            . 'AND v.version_number=:version AND n.node_key=:node'
        );
        $statement->execute([
            'dept' => $deptId, 'project' => $projectId,
            'version' => $versionNumber, 'node' => $nodeKey,
        ]);
        $operation = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($operation)) {
            throw new AsteraIvrHttpRuntimeException('operation_not_found', 'HTTP operation was not found');
        }

        $parameters = $this->pdo->prepare(
            'SELECT p.parameter_name,p.source_type,p.variable_name,p.literal_value,s.provider_ref '
            . 'FROM ivr_node_http_parameters p '
            . 'LEFT JOIN ivr_http_secret_refs s ON s.secret_ref_id=p.secret_ref_id '
            . 'AND s.dept_id=p.dept_id AND s.enabled=TRUE '
            . 'WHERE p.dept_id=:dept AND p.version_id=('
            . 'SELECT version_id FROM ivr_versions WHERE dept_id=:dept2 '
            . 'AND project_id=:project AND version_number=:version'
            . ') AND p.node_id=:node ORDER BY p.parameter_index'
        );
        $parameters->execute([
            'dept' => $deptId, 'dept2' => $deptId, 'project' => $projectId,
            'version' => $versionNumber, 'node' => $operation['node_id'],
        ]);
        $operation['parameters'] = $parameters->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return $operation;
    }
}

final class AsteraIvrHttpCurlTransport implements AsteraIvrHttpTransport
{
    public function send(array $request): array
    {
        if (!extension_loaded('curl')) {
            throw new AsteraIvrHttpRuntimeException('curl_unavailable', 'PHP cURL extension is unavailable');
        }
        $body = '';
        $oversize = false;
        $maxBytes = (int) $request['max_bytes'];
        $handle = curl_init();
        if ($handle === false) {
            throw new AsteraIvrHttpRuntimeException('curl_init_failed', 'Unable to initialize HTTP client');
        }
        $headers = ['Accept: application/json, text/plain;q=0.9, */*;q=0.1'];
        if ((string) $request['content_type'] !== '') {
            $headers[] = 'Content-Type: ' . $request['content_type'];
        }
        curl_setopt_array($handle, [
            CURLOPT_URL => $request['url'],
            CURLOPT_CUSTOMREQUEST => $request['method'],
            CURLOPT_POSTFIELDS => $request['body'] === '' ? null : $request['body'],
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT_MS => min(3000, (int) $request['timeout_ms']),
            CURLOPT_TIMEOUT_MS => (int) $request['timeout_ms'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$request['resolve']],
            CURLOPT_HEADER => false,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$oversize, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $oversize = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_USERAGENT => 'Astera-IVR-HTTP/1.0',
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $contentType = (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
        $error = curl_error($handle);
        $errno = curl_errno($handle);
        curl_close($handle);
        if ($oversize) {
            throw new AsteraIvrHttpRuntimeException('response_oversize', 'HTTP response exceeded configured limit');
        }
        if ($ok === false) {
            $code = $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'transport_error';
            throw new AsteraIvrHttpRuntimeException($code, 'HTTP transport failed: ' . $error);
        }
        return ['status' => $status, 'body' => $body, 'content_type' => $contentType];
    }
}

final class AsteraIvrHttpRuntime
{
    private const MAX_CHANNEL_BYTES = 4096;

    public function __construct(
        private readonly AsteraIvrHttpOperationStore $store,
        private readonly AsteraIvrHttpTransport $transport,
        private readonly ?Closure $resolver = null
    ) {
    }

    public function execute(
        string $deptId,
        int $projectId,
        int $versionNumber,
        string $nodeKey,
        AsteraIvrHttpChannel $channel
    ): array {
        $started = microtime(true);
        $httpStatus = 0;
        try {
            $this->validateInvocation($deptId, $projectId, $versionNumber, $nodeKey);
            $operation = $this->store->load($deptId, $projectId, $versionNumber, $nodeKey);
            $request = $this->buildRequest($operation, $channel);
            $response = $this->transport->send($request);
            $httpStatus = (int) $response['status'];
            if ($httpStatus < 200 || $httpStatus > 299) {
                $code = $httpStatus >= 300 && $httpStatus < 400 ? 'redirect_rejected' : 'http_status';
                throw new AsteraIvrHttpRuntimeException($code, 'HTTP endpoint returned a non-success status');
            }
            $value = $this->normalizeResponse((string) $response['body'], (string) $operation['value_type']);
            $truncated = strlen($value) > self::MAX_CHANNEL_BYTES;
            if ($truncated) {
                $value = substr($value, 0, self::MAX_CHANNEL_BYTES);
            }
            $target = $this->outputVariable($operation);
            $channel->set($target, $value);
            $channel->set('ASTERA_HTTP_STATUS', 'SUCCESS');
            $channel->set('ASTERA_HTTP_ERROR', '');
            $channel->set('ASTERA_HTTP_CODE', (string) $httpStatus);
            $channel->set('ASTERA_HTTP_TRUNCATED', $truncated ? '1' : '0');
            $this->audit($deptId, $projectId, $versionNumber, $nodeKey, 'success', '', $httpStatus, $started);
            return ['ok' => true, 'status' => $httpStatus, 'truncated' => $truncated];
        } catch (Throwable $exception) {
            $code = $exception instanceof AsteraIvrHttpRuntimeException
                ? $exception->errorCode : 'runtime_error';
            $channel->set('ASTERA_HTTP_STATUS', 'ERROR');
            $channel->set('ASTERA_HTTP_ERROR', $code);
            $channel->set('ASTERA_HTTP_CODE', (string) $httpStatus);
            $channel->set('ASTERA_HTTP_TRUNCATED', '0');
            $this->audit($deptId, $projectId, $versionNumber, $nodeKey, 'error', $code, $httpStatus, $started);
            return ['ok' => false, 'error' => $code, 'status' => $httpStatus];
        }
    }

    private function validateInvocation(string $deptId, int $projectId, int $versionNumber, string $nodeKey): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $deptId) !== 1
            || $projectId < 1 || $versionNumber < 1
            || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $nodeKey) !== 1) {
            throw new AsteraIvrHttpRuntimeException('invalid_operation_id', 'Invalid operation identifier');
        }
    }

    private function buildRequest(array $operation, AsteraIvrHttpChannel $channel): array
    {
        $method = strtoupper((string) $operation['http_method']);
        if (!in_array($method, ['GET', 'POST'], true)) {
            throw new AsteraIvrHttpRuntimeException('method_rejected', 'Only GET and POST are allowed');
        }
        $scheme = strtolower((string) $operation['scheme']);
        $host = strtolower(rtrim((string) $operation['host'], '.'));
        $port = (int) $operation['port'];
        if (!in_array($scheme, ['http', 'https'], true)
            || preg_match('/^[a-z0-9.-]{1,253}$/D', $host) !== 1
            || $port < 1 || $port > 65535
            || in_array($host, ['localhost', 'localhost.localdomain'], true)
            || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
            throw new AsteraIvrHttpRuntimeException('endpoint_rejected', 'Endpoint is invalid');
        }
        $path = (string) $operation['base_path'] . (string) $operation['request_path'];
        if ($path === '' || $path[0] !== '/' || str_contains($path, '..')
            || str_contains(strtolower($path), '%2e') || str_contains($path, '//')
            || preg_match('/[\r\n?#]/', $path) === 1) {
            throw new AsteraIvrHttpRuntimeException('path_rejected', 'Request path is invalid');
        }
        $addresses = ($this->resolver ?? Closure::fromCallable([$this, 'resolveHost']))($host);
        if (!is_array($addresses) || $addresses === []) {
            throw new AsteraIvrHttpRuntimeException('dns_failed', 'Endpoint DNS lookup failed');
        }
        $allowPrivate = (bool) $operation['allow_private'];
        foreach ($addresses as $address) {
            if (!$this->ipIsAllowed((string) $address, $allowPrivate)) {
                throw new AsteraIvrHttpRuntimeException('ssrf_rejected', 'Endpoint resolved to a protected address');
            }
        }
        $parameters = [];
        foreach ((array) $operation['parameters'] as $parameter) {
            $name = (string) ($parameter['parameter_name'] ?? '');
            if (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/D', $name) !== 1) {
                throw new AsteraIvrHttpRuntimeException('parameter_rejected', 'Parameter name is invalid');
            }
            $source = (string) ($parameter['source_type'] ?? '');
            if ($source === 'variable') {
                $variable = (string) ($parameter['variable_name'] ?? '');
                if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $variable) !== 1) {
                    throw new AsteraIvrHttpRuntimeException('variable_rejected', 'Channel variable name is invalid');
                }
                $value = $channel->get($variable);
            } elseif ($source === 'literal') {
                $value = (string) ($parameter['literal_value'] ?? '');
            } elseif ($source === 'secret_ref') {
                $reference = (string) ($parameter['provider_ref'] ?? '');
                if (preg_match('/^env:(ASTERA_IVR_SECRET_[A-Z0-9_]{1,96})$/D', $reference, $match) !== 1) {
                    throw new AsteraIvrHttpRuntimeException('secret_ref_rejected', 'Secret provider reference is invalid');
                }
                $secret = getenv($match[1]);
                if ($secret === false || $secret === '') {
                    throw new AsteraIvrHttpRuntimeException('missing_secret', 'Required secret is unavailable');
                }
                $value = $secret;
            } else {
                throw new AsteraIvrHttpRuntimeException('parameter_source_rejected', 'Parameter source is invalid');
            }
            if (strlen($value) > 4096 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
                throw new AsteraIvrHttpRuntimeException('parameter_value_rejected', 'Parameter value is invalid');
            }
            $parameters[$name] = $value;
        }
        $query = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        $body = '';
        $contentType = '';
        $mode = (string) $operation['request_mode'];
        if ($method === 'GET') {
            if ($mode !== 'query') {
                throw new AsteraIvrHttpRuntimeException('request_mode_rejected', 'GET requires query mode');
            }
            $path .= $query === '' ? '' : '?' . $query;
        } elseif ($mode === 'json') {
            $body = json_encode($parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $contentType = 'application/json';
        } elseif ($mode === 'query') {
            $body = $query;
            $contentType = 'application/x-www-form-urlencoded';
        } else {
            throw new AsteraIvrHttpRuntimeException('request_mode_rejected', 'Request mode is invalid');
        }
        $address = (string) $addresses[0];
        $resolved = str_contains($address, ':') ? '[' . $address . ']' : $address;
        return [
            'method' => $method,
            'url' => $scheme . '://' . $host . ':' . $port . $path,
            'body' => $body,
            'content_type' => $contentType,
            'timeout_ms' => max(100, min(30000, (int) $operation['timeout_ms'])),
            'max_bytes' => max(1, min(1048576, (int) $operation['max_response_bytes'])),
            'resolve' => $host . ':' . $port . ':' . $resolved,
        ];
    }

    /** @return list<string> */
    private function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $address = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $addresses[] = $address;
            }
        }
        return array_values(array_unique($addresses));
    }

    private function ipIsAllowed(string $address, bool $allowPrivate): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($allowPrivate) {
            return true;
        }
        return filter_var(
            $address,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    private function normalizeResponse(string $body, string $type): string
    {
        if ($type === 'json') {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            $body = json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif ($type === 'number') {
            $body = trim($body);
            if (preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $body) !== 1) {
                throw new AsteraIvrHttpRuntimeException('response_type', 'Response is not a number');
            }
        } elseif ($type === 'boolean') {
            $normalized = strtolower(trim($body));
            if (!in_array($normalized, ['true', 'false', '1', '0'], true)) {
                throw new AsteraIvrHttpRuntimeException('response_type', 'Response is not a boolean');
            }
            $body = in_array($normalized, ['true', '1'], true) ? '1' : '0';
        } elseif ($type !== 'string') {
            throw new AsteraIvrHttpRuntimeException('response_type', 'Response type is unsupported');
        }
        return preg_replace('/[\x00-\x1F\x7F]/u', ' ', $body) ?? '';
    }

    private function outputVariable(array $operation): string
    {
        $name = (string) $operation['variable_name'];
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $name) !== 1) {
            throw new AsteraIvrHttpRuntimeException('output_rejected', 'Output variable is invalid');
        }
        if ((string) $operation['variable_scope'] === 'local') {
            return 'LOCAL(' . $name . ')';
        }
        return match ((string) $operation['inheritance']) {
            'single' => '_' . $name,
            'recursive' => '__' . $name,
            'none' => $name,
            default => throw new AsteraIvrHttpRuntimeException('output_rejected', 'Output inheritance is invalid'),
        };
    }

    private function audit(
        string $deptId,
        int $projectId,
        int $versionNumber,
        string $nodeKey,
        string $result,
        string $error,
        int $httpStatus,
        float $started
    ): void {
        if (!function_exists('openlog') || !defined('LOG_LOCAL0')) {
            return;
        }
        $duration = (int) round((microtime(true) - $started) * 1000);
        openlog('astera-ivr-http', LOG_PID, LOG_LOCAL0);
        syslog(
            $result === 'success' ? LOG_INFO : LOG_WARNING,
            sprintf(
                'dept=%s project=%d version=%d node=%s result=%s error=%s http_status=%d duration_ms=%d',
                $deptId, $projectId, $versionNumber, $nodeKey, $result,
                $error === '' ? '-' : $error, $httpStatus, $duration
            )
        );
        closelog();
    }
}
