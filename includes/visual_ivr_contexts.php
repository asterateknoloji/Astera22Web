<?php
declare(strict_types=1);

/**
 * Context-centric Visual IVR document API (schema 061).
 * The original single-graph functions remain available for Phase 1 clients.
 */

function visual_ivr_decode_document(string $payload): array
{
    if ($payload === '' || strlen($payload) > 4194304) {
        throw new InvalidArgumentException('Dialplan belgesi boş veya çok büyük');
    }
    try {
        $value = json_decode($payload, true, 96, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('Dialplan belgesi geçerli JSON değil');
    }
    if (!is_array($value)) {
        throw new InvalidArgumentException('Dialplan belgesi geçersiz');
    }
    if (!isset($value['contexts']) && isset($value['nodes'], $value['edges'])) {
        $value = ['contexts' => [[
            'key' => 'main', 'name' => 'Main', 'sourceAlias' => 'main',
            'description' => 'Phase 1 uyumluluk akışı', 'role' => 'entry',
            'status' => 'draft', 'nodes' => $value['nodes'], 'edges' => $value['edges'],
        ]]];
    }
    return [
        'contexts' => array_values(is_array($value['contexts'] ?? null) ? $value['contexts'] : []),
        'variableDefinitions' => array_values(
            is_array($value['variableDefinitions'] ?? null) ? $value['variableDefinitions'] : []
        ),
    ];
}

function visual_ivr_context_compiled_name(
    string $deptId,
    int $projectId,
    int $versionNumber,
    string $contextKey,
    string $sourceAlias = ''
): string {
    $alias = strtolower(trim($sourceAlias !== '' ? $sourceAlias : $contextKey));
    $alias = trim((string) preg_replace('/[^a-z0-9_.-]+/', '-', $alias), '-.');
    $alias = substr($alias !== '' ? $alias : 'context', 0, 28);
    $name = 'astera-vivr-' . substr(hash('sha256', $deptId), 0, 10)
        . '-p' . $projectId . 'v' . $versionNumber . '-' . $alias
        . '-' . substr(hash('sha256', $contextKey), 0, 8);
    return substr($name, 0, 79);
}

function visual_ivr_variable_fields(): array
{
    return [
        'call_field' => [
            'callerid_num' => ['expression' => 'CALLERID(num)', 'type' => 'number'],
            'callerid_name' => ['expression' => 'CALLERID(name)', 'type' => 'string'],
            'callerid_dnid' => ['expression' => 'CALLERID(dnid)', 'type' => 'number'],
            'ani' => ['expression' => 'ANI', 'type' => 'number'],
            'rdnis' => ['expression' => 'RDNIS', 'type' => 'number'],
        ],
        'system_field' => [
            'exten' => ['expression' => 'EXTEN', 'type' => 'string'],
            'context' => ['expression' => 'CONTEXT', 'type' => 'string'],
            'uniqueid' => ['expression' => 'UNIQUEID', 'type' => 'string'],
            'linkedid' => ['expression' => 'LINKEDID', 'type' => 'string'],
            'channel' => ['expression' => 'CHANNEL', 'type' => 'string'],
        ],
    ];
}

function visual_ivr_variable_reserved_names(): array
{
    return array_fill_keys([
        'EXTEN', 'CONTEXT', 'PRIORITY', 'CHANNEL', 'UNIQUEID', 'LINKEDID',
        'CALLERID', 'ANI', 'RDNIS', 'EPOCH', 'SYSTEMNAME', 'ASTERISK_VERSION',
    ], true);
}

function visual_ivr_normalize_extension_pattern(string $value, bool $allowSpecial = true): ?string
{
    if ($value === '' || $value !== trim($value) || strlen($value) > 128
        || preg_match('/[\s\r\n\x00,();${}\\\\\/]/', $value) === 1) {
        return null;
    }
    if ($allowSpecial && in_array($value, ['s', 'i', 't', 'h'], true)) {
        return $value;
    }
    if ($value[0] !== '_') {
        return preg_match('/^[0-9*#]+$/D', $value) === 1 ? $value : null;
    }
    $body = substr($value, 1);
    if ($body === '' || preg_match('/^[0-9XNZ*#!.\[\]-]+$/D', $body) !== 1
        || preg_match('/[.!].+/', $body) === 1) {
        return null;
    }
    $offset = 0;
    while ($offset < strlen($body)) {
        if ($body[$offset] !== '[') {
            if ($body[$offset] === ']') {
                return null;
            }
            $offset++;
            continue;
        }
        $end = strpos($body, ']', $offset + 1);
        if ($end === false) {
            return null;
        }
        $range = substr($body, $offset + 1, $end - $offset - 1);
        if ($range === '' || preg_match('/^(?:[0-9]|[0-9]-[0-9])+$/D', $range) !== 1) {
            return null;
        }
        foreach (explode('-', $range) as $part) {
            if (strlen($part) > 1) {
                return null;
            }
        }
        $offset = $end + 1;
    }
    return $value;
}

function visual_ivr_normalize_time_selector(
    string $value,
    array $names,
    int $minimum,
    int $maximum
): ?string {
    $value = strtolower(trim($value));
    if ($value === '*') {
        return '*';
    }
    if ($value === '' || preg_match('/\s|[^a-z0-9,-]/', $value) === 1) {
        return null;
    }
    foreach (explode(',', $value) as $part) {
        $bounds = explode('-', $part);
        if (count($bounds) > 2) {
            return null;
        }
        foreach ($bounds as $bound) {
            if ($names) {
                if (!in_array($bound, $names, true)) {
                    return null;
                }
            } elseif (!ctype_digit($bound) || (int) $bound < $minimum || (int) $bound > $maximum) {
                return null;
            }
        }
    }
    return $value;
}

function visual_ivr_expression_catalog(): array
{
    return [
        'tolower' => ['category' => 'data', 'arguments' => 1, 'type' => 'string'],
        'toupper' => ['category' => 'data', 'arguments' => 1, 'type' => 'string'],
        'len' => ['category' => 'data', 'arguments' => 1, 'type' => 'number'],
        'eq' => ['category' => 'logical', 'arguments' => 2, 'type' => 'boolean'],
        'ne' => ['category' => 'logical', 'arguments' => 2, 'type' => 'boolean'],
        'add' => ['category' => 'math', 'arguments' => 2, 'type' => 'number'],
        'sub' => ['category' => 'math', 'arguments' => 2, 'type' => 'number'],
        'mul' => ['category' => 'math', 'arguments' => 2, 'type' => 'number'],
        'div' => ['category' => 'math', 'arguments' => 2, 'type' => 'number'],
    ];
}

function visual_ivr_validate_variable_definitions(array $definitions, array &$errors): array
{
    $normalized = [];
    $keys = [];
    $names = [];
    foreach (array_values($definitions) as $index => $raw) {
        if (!is_array($raw)) {
            $errors[] = 'Değişken tanımı #' . ($index + 1) . ' geçersiz';
            continue;
        }
        $key = trim((string) ($raw['key'] ?? ''));
        $name = trim((string) ($raw['name'] ?? ''));
        $type = trim((string) ($raw['type'] ?? 'string'));
        $scope = trim((string) ($raw['scope'] ?? 'channel'));
        $inheritance = trim((string) ($raw['inheritance'] ?? 'none'));
        $sensitive = !empty($raw['sensitive']);
        $defaultKind = trim((string) ($raw['defaultKind'] ?? ($sensitive ? 'runtime' : 'literal')));
        $defaultValue = array_key_exists('defaultValue', $raw) ? (string) $raw['defaultValue'] : null;
        $path = 'Değişken ' . ($name !== '' ? $name : '#' . ($index + 1));
        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $key) !== 1 || isset($keys[$key])) {
            $errors[] = $path . ': anahtar geçersiz veya tekrarlı';
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $name) !== 1
            || isset(visual_ivr_variable_reserved_names()[strtoupper($name)])
            || isset($names[strtolower($name)])) {
            $errors[] = $path . ': ad geçersiz, ayrılmış veya tekrarlı';
        }
        if (!in_array($type, ['string', 'number', 'boolean'], true)
            || !in_array($scope, ['channel', 'local'], true)
            || !in_array($inheritance, ['none', 'single', 'recursive'], true)
            || ($scope === 'local' && $inheritance !== 'none')) {
            $errors[] = $path . ': tip, kapsam veya kalıtım geçersiz';
        }
        if (!in_array($defaultKind, ['literal', 'env_secret', 'runtime'], true)
            || ($sensitive && $defaultKind === 'literal')
            || (!$sensitive && $defaultKind === 'env_secret')) {
            $errors[] = $path . ': hassas varsayılan yalnız secret reference veya runtime olabilir';
        }
        if ($defaultKind === 'runtime') {
            $defaultValue = null;
        } elseif ($defaultKind === 'env_secret') {
            if (preg_match('/^[A-Z][A-Z0-9_]{0,127}$/D', (string) $defaultValue) !== 1) {
                $errors[] = $path . ': env secret reference geçersiz';
            }
        } else {
            $defaultValue ??= '';
            if (strlen($defaultValue) > 1024 || preg_match('/[\r\n\x00]/', $defaultValue) === 1
                || str_contains($defaultValue, '${')) {
                $errors[] = $path . ': varsayılan değer güvenli değil';
            } elseif ($type === 'number'
                && preg_match('/^-?(?:\d+|\d+\.\d+|\.\d+)$/D', $defaultValue) !== 1) {
                $errors[] = $path . ': varsayılan değer sayı olmalıdır';
            } elseif ($type === 'boolean'
                && !in_array(strtolower($defaultValue), ['true', 'false', '1', '0'], true)) {
                $errors[] = $path . ': varsayılan değer boolean olmalıdır';
            }
        }
        $keys[$key] = true;
        $names[strtolower($name)] = true;
        $normalized[] = [
            'key' => $key, 'name' => $name, 'type' => $type,
            'defaultKind' => $defaultKind, 'defaultValue' => $defaultValue,
            'description' => mb_substr(trim((string) ($raw['description'] ?? '')), 0, 500),
            'scope' => $scope, 'inheritance' => $inheritance, 'sensitive' => $sensitive,
        ];
    }
    return $normalized;
}

function visual_ivr_validate_variable_config(array $config, string $path, array &$errors): array
{
    $target = trim((string) ($config['targetName'] ?? ''));
    $scope = trim((string) ($config['scope'] ?? 'channel'));
    $inheritance = trim((string) ($config['inheritance'] ?? 'none'));
    $valueType = trim((string) ($config['valueType'] ?? 'string'));
    $sourceType = trim((string) ($config['sourceType'] ?? 'literal'));
    $operands = array_values(is_array($config['operands'] ?? null) ? $config['operands'] : []);
    $reserved = visual_ivr_variable_reserved_names();
    $fields = visual_ivr_variable_fields();

    if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $target) !== 1
        || isset($reserved[strtoupper($target)])) {
        $errors[] = $path . ': hedef değişken adı geçersiz veya ayrılmış';
    }
    if (!in_array($scope, ['channel', 'local'], true)) {
        $errors[] = $path . ': değişken kapsamı geçersiz';
    }
    if (!in_array($inheritance, ['none', 'single', 'recursive'], true)
        || ($scope === 'local' && $inheritance !== 'none')) {
        $errors[] = $path . ': yerel değişkende kalıtım kullanılamaz';
    }
    if (!in_array($valueType, ['string', 'number', 'boolean'], true)) {
        $errors[] = $path . ': değer tipi geçersiz';
    }
    if (!in_array($sourceType, [
        'literal', 'existing_variable', 'call_field', 'system_field', 'concatenate', 'expression',
    ], true)) {
        $errors[] = $path . ': değer kaynağı geçersiz';
    }
    $functionName = trim((string) ($config['functionName'] ?? ''));
    $expression = visual_ivr_expression_catalog()[$functionName] ?? null;
    if ($sourceType === 'expression') {
        if (!$expression) {
            $errors[] = $path . ': ifade işlevi allowlist içinde değil';
        } elseif ($expression['type'] !== $valueType) {
            $errors[] = $path . ': ifade dönüş tipi hedef tipiyle uyuşmuyor';
        }
    } else {
        $functionName = '';
    }
    $expectedCount = $sourceType === 'concatenate' ? null
        : ($sourceType === 'expression' ? (int) ($expression['arguments'] ?? 0) : 1);
    if (($expectedCount !== null && count($operands) !== $expectedCount)
        || ($sourceType === 'concatenate' && (count($operands) < 2 || count($operands) > 64))) {
        $errors[] = $path . ': kaynak operand sayısı geçersiz';
    }

    $normalized = [];
    $literalBytes = 0;
    foreach ($operands as $index => $rawOperand) {
        if (!is_array($rawOperand)) {
            $errors[] = $path . ': operand #' . ($index + 1) . ' geçersiz';
            continue;
        }
        $type = trim((string) ($rawOperand['type'] ?? ''));
        if ($sourceType !== 'concatenate' && $sourceType !== 'expression' && $type !== $sourceType) {
            $errors[] = $path . ': operand türü değer kaynağıyla uyuşmuyor';
        }
        if (!in_array($type, ['literal', 'existing_variable', 'call_field', 'system_field'], true)) {
            $errors[] = $path . ': operand türü geçersiz';
            continue;
        }
        $operand = ['type' => $type];
        $knownType = null;
        if ($type === 'literal') {
            $value = (string) ($rawOperand['value'] ?? '');
            $literalBytes += strlen($value);
            if (strlen($value) > 1024 || preg_match('/[\r\n\x00]/', $value) === 1
                || str_contains($value, '${')) {
                $errors[] = $path . ': literal yeni satır, NUL veya ${...} içeremez';
            }
            if ($valueType === 'number' && preg_match('/^-?(?:\d+|\d+\.\d+|\.\d+)$/D', $value) !== 1) {
                $errors[] = $path . ': Number literal geçerli bir sayı olmalıdır';
            }
            if ($valueType === 'boolean' && !in_array(strtolower($value), ['true', 'false', '1', '0'], true)) {
                $errors[] = $path . ': Boolean literal true, false, 1 veya 0 olmalıdır';
            }
            $knownType = $valueType;
            $operand['value'] = $value;
        } elseif ($type === 'existing_variable') {
            $name = trim((string) ($rawOperand['name'] ?? ''));
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $name) !== 1
                || isset($reserved[strtoupper($name)])) {
                $errors[] = $path . ': mevcut değişken adı geçersiz veya ayrılmış';
            }
            $operand['name'] = $name;
        } else {
            $field = trim((string) ($rawOperand['field'] ?? ''));
            if (!isset($fields[$type][$field])) {
                $errors[] = $path . ': izin verilmeyen çağrı/sistem alanı';
            } else {
                $knownType = $fields[$type][$field]['type'];
            }
            $operand['field'] = $field;
        }
        if ($sourceType !== 'concatenate' && $sourceType !== 'expression' && $knownType !== null
            && $valueType !== 'string' && $knownType !== $valueType) {
            $errors[] = $path . ': kaynak alan tipi hedef değer tipiyle uyuşmuyor';
        }
        $normalized[] = $operand;
    }
    if ($literalBytes > 4096) {
        $errors[] = $path . ': literal toplamı 4096 baytı aşamaz';
    }
    if ($sourceType === 'concatenate' && $valueType !== 'string') {
        $errors[] = $path . ': Concatenate yalnız String değer üretebilir';
    }
    return [
        'targetName' => $target, 'scope' => $scope, 'inheritance' => $inheritance,
        'valueType' => $valueType, 'sourceType' => $sourceType,
        'functionName' => $functionName, 'operands' => $normalized,
    ];
}

function visual_ivr_render_variable_operand(array $operand, string $valueType): string
{
    $type = (string) ($operand['type'] ?? '');
    if ($type === 'literal') {
        $value = (string) ($operand['value'] ?? '');
        if ($valueType === 'boolean') {
            return in_array(strtolower($value), ['true', '1'], true) ? '1' : '0';
        }
        return strtr($value, ['\\' => '\\\\', ',' => '\\,', '(' => '\\(', ')' => '\\)', ';' => '\\;']);
    }
    if ($type === 'existing_variable') {
        return '${' . $operand['name'] . '}';
    }
    $field = visual_ivr_variable_fields()[$type][(string) ($operand['field'] ?? '')] ?? null;
    if (!$field) {
        throw new InvalidArgumentException('Değişken operandı derlenemedi');
    }
    return '${' . $field['expression'] . '}';
}

function visual_ivr_render_variable_set(array $config): string
{
    $target = (string) $config['targetName'];
    if ($config['scope'] === 'local') {
        $target = 'LOCAL(' . $target . ')';
    } elseif ($config['inheritance'] === 'single') {
        $target = '_' . $target;
    } elseif ($config['inheritance'] === 'recursive') {
        $target = '__' . $target;
    }
    $parts = array_map(
        static fn(array $operand): string =>
            visual_ivr_render_variable_operand($operand, (string) $config['valueType']),
        $config['operands']
    );
    if (($config['sourceType'] ?? '') === 'expression') {
        $name = (string) ($config['functionName'] ?? '');
        $left = $parts[0] ?? '';
        $right = $parts[1] ?? '';
        $value = match ($name) {
            'tolower' => '${TOLOWER(' . $left . ')}',
            'toupper' => '${TOUPPER(' . $left . ')}',
            'len' => '${LEN(' . $left . ')}',
            'eq' => '$["' . $left . '"="' . $right . '"]',
            'ne' => '$["' . $left . '"!="' . $right . '"]',
            'add' => '$[' . $left . ' + ' . $right . ']',
            'sub' => '$[' . $left . ' - ' . $right . ']',
            'mul' => '$[' . $left . ' * ' . $right . ']',
            'div' => '$[' . $left . ' / ' . $right . ']',
            default => throw new InvalidArgumentException('İzin verilmeyen Set ifadesi'),
        };
        return 'Set(' . $target . '=' . $value . ')';
    }
    return 'Set(' . $target . '=' . implode('', $parts) . ')';
}

function visual_ivr_render_definition_default(array $definition): ?string
{
    if (($definition['defaultKind'] ?? '') === 'runtime') {
        return null;
    }
    $target = (string) $definition['name'];
    if (($definition['scope'] ?? 'channel') === 'local') {
        $target = 'LOCAL(' . $target . ')';
    } elseif (($definition['inheritance'] ?? 'none') === 'single') {
        $target = '_' . $target;
    } elseif (($definition['inheritance'] ?? 'none') === 'recursive') {
        $target = '__' . $target;
    }
    if (($definition['defaultKind'] ?? '') === 'env_secret') {
        return 'Set(' . $target . '=${ENV(' . $definition['defaultValue'] . ')})';
    }
    $value = (string) ($definition['defaultValue'] ?? '');
    if (($definition['type'] ?? '') === 'boolean') {
        $value = in_array(strtolower($value), ['true', '1'], true) ? '1' : '0';
    }
    return 'Set(' . $target . '='
        . strtr($value, ['\\' => '\\\\', ',' => '\\,', '(' => '\\(', ')' => '\\)', ';' => '\\;'])
        . ')';
}

function visual_ivr_http_endpoint_is_safe(array $endpoint): bool
{
    $scheme = strtolower((string) ($endpoint['scheme'] ?? ''));
    $host = strtolower(rtrim(trim((string) ($endpoint['host'] ?? '')), '.'));
    $port = (int) ($endpoint['port'] ?? 0);
    $allowPrivate = !empty($endpoint['allowPrivate']);
    if (!in_array($scheme, ['http', 'https'], true)
        || preg_match('/^[a-z0-9.-]{1,253}$/D', $host) !== 1
        || $port < 1 || $port > 65535
        || in_array($host, ['localhost', 'localhost.localdomain'], true)
        || str_ends_with($host, '.localhost')
        || str_ends_with($host, '.local')) {
        return false;
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false
        && !$allowPrivate
        && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return false;
    }
    return true;
}

function visual_ivr_validate_http_config(
    array $config,
    string $path,
    array $inventory,
    array &$errors
): array {
    $endpointRef = trim((string) ($config['endpointRef'] ?? ''));
    $method = strtoupper(trim((string) ($config['method'] ?? 'GET')));
    $requestPath = trim((string) ($config['path'] ?? ''));
    $requestMode = trim((string) ($config['requestMode'] ?? 'query'));
    $timeoutMs = (int) ($config['timeoutMs'] ?? 5000);
    $maxBytes = (int) ($config['maxResponseBytes'] ?? 65536);
    $responseType = trim((string) ($config['responseType'] ?? 'string'));
    $redirectLimit = (int) ($config['redirectLimit'] ?? 0);
    $parameters = array_values(is_array($config['parameters'] ?? null) ? $config['parameters'] : []);
    $output = is_array($config['output'] ?? null) ? $config['output'] : [];
    $reserved = visual_ivr_variable_reserved_names();

    if (preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $endpointRef) !== 1) {
        $errors[] = $path . ': HTTP endpoint seçimi geçersiz';
    }
    if (array_key_exists('http_endpoints', $inventory)) {
        $endpoint = null;
        foreach ((array) $inventory['http_endpoints'] as $candidate) {
            if (is_array($candidate) && (string) ($candidate['key'] ?? '') === $endpointRef) {
                $endpoint = $candidate;
                break;
            }
        }
        if (!$endpoint || !visual_ivr_http_endpoint_is_safe($endpoint)) {
            $errors[] = $path . ': endpoint bu tenant için etkin/güvenli allowlist içinde değil';
        }
    }
    if (!in_array($method, ['GET', 'POST'], true)) {
        $errors[] = $path . ': HTTP metodu geçersiz';
    }
    if (preg_match('#^/[A-Za-z0-9._~!$&\'*+;=:@%/-]{1,511}$#D', $requestPath) !== 1
        || str_contains($requestPath, '..') || str_contains(strtolower($requestPath), '%2e')
        || str_contains($requestPath, '//')) {
        $errors[] = $path . ': statik endpoint yolu geçersiz';
    }
    if (!in_array($requestMode, ['query', 'json'], true)
        || ($method === 'GET' && $requestMode !== 'query')) {
        $errors[] = $path . ': istek parametre modu geçersiz';
    }
    if ($timeoutMs < 100 || $timeoutMs > 30000 || $maxBytes < 1 || $maxBytes > 1048576) {
        $errors[] = $path . ': zaman aşımı/yanıt boyutu sınırı geçersiz';
    }
    if (!in_array($responseType, ['string', 'number', 'boolean', 'json'], true)
        || $redirectLimit < 0 || $redirectLimit > 3) {
        $errors[] = $path . ': yanıt tipi/yönlendirme sınırı geçersiz';
    }

    $secretRefs = [];
    foreach ((array) ($inventory['http_secret_refs'] ?? []) as $secret) {
        if (is_array($secret)) {
            $secretRefs[(string) ($secret['key'] ?? '')] = true;
        }
    }
    $seen = [];
    $normalizedParameters = [];
    foreach ($parameters as $index => $raw) {
        if (!is_array($raw)) {
            $errors[] = $path . ': HTTP parametresi #' . ($index + 1) . ' geçersiz';
            continue;
        }
        $name = trim((string) ($raw['name'] ?? ''));
        $source = trim((string) ($raw['sourceType'] ?? 'variable'));
        $value = (string) ($raw['value'] ?? '');
        $folded = strtolower($name);
        if (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/D', $name) !== 1 || isset($seen[$folded])) {
            $errors[] = $path . ': HTTP parametre adı geçersiz veya tekrarlı';
        }
        $seen[$folded] = true;
        if (!in_array($source, ['variable', 'literal', 'secret_ref'], true)) {
            $errors[] = $path . ': HTTP parametre kaynağı geçersiz';
        } elseif ($source === 'variable') {
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $value) !== 1
                || isset($reserved[strtoupper($value)])) {
                $errors[] = $path . ': HTTP parametre değişkeni geçersiz';
            }
        } elseif ($source === 'literal') {
            if (strlen($value) > 1024 || preg_match('/[\r\n\x00]/', $value) === 1
                || str_contains($value, '${')
                || preg_match('/(pass(word)?|secret|token|api[-_.]?key|authorization)/i', $name) === 1) {
                $errors[] = $path . ': hassas veya dinamik değer literal olarak saklanamaz';
            }
        } elseif (array_key_exists('http_secret_refs', $inventory) && !isset($secretRefs[$value])) {
            $errors[] = $path . ': secret reference bu tenant için bulunamadı';
        }
        $normalizedParameters[] = ['name' => $name, 'sourceType' => $source, 'value' => $value];
    }

    $outputName = trim((string) ($output['name'] ?? ''));
    $outputDefinitionRef = trim((string) ($output['definitionRef'] ?? ''));
    $outputScope = trim((string) ($output['scope'] ?? 'channel'));
    $outputInheritance = trim((string) ($output['inheritance'] ?? 'none'));
    if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $outputName) !== 1
        || isset($reserved[strtoupper($outputName)])) {
        $errors[] = $path . ': HTTP çıktı değişkeni geçersiz veya ayrılmış';
    }
    if (!in_array($outputScope, ['channel', 'local'], true)
        || !in_array($outputInheritance, ['none', 'single', 'recursive'], true)
        || ($outputScope === 'local' && $outputInheritance !== 'none')) {
        $errors[] = $path . ': HTTP çıktı kapsamı/kalıtımı geçersiz';
    }
    if ($outputDefinitionRef !== '') {
        $definition = null;
        foreach ((array) ($inventory['variable_definitions'] ?? []) as $candidate) {
            if (is_array($candidate) && (string) ($candidate['key'] ?? '') === $outputDefinitionRef) {
                $definition = $candidate;
                break;
            }
        }
        if (!$definition || $definition['name'] !== $outputName
            || $definition['type'] !== $responseType) {
            $errors[] = $path . ': HTTP çıktı değişken tanımı ad/tip ile uyuşmuyor';
        }
    }
    return [
        'endpointRef' => $endpointRef, 'method' => $method, 'path' => $requestPath,
        'requestMode' => $requestMode, 'timeoutMs' => $timeoutMs,
        'maxResponseBytes' => $maxBytes, 'responseType' => $responseType,
        'redirectLimit' => $redirectLimit, 'parameters' => $normalizedParameters,
        'output' => [
            'name' => $outputName, 'definitionRef' => $outputDefinitionRef, 'scope' => $outputScope,
            'inheritance' => $outputInheritance, 'valueType' => $responseType,
        ],
    ];
}

/**
 * @param array{extensions?:list<string>,queues?:list<string>,audio?:list<string>,
 *   system_contexts?:list<string>,http_endpoints?:list<array>,http_secret_refs?:list<array>} $inventory
 */
function visual_ivr_validate_document(array $document, array $inventory = []): array
{
    $errors = [];
    $warnings = [];
    $managedVariables = !empty($document['variableDefinitions']);
    if (!$managedVariables) {
        foreach ((array) ($document['contexts'] ?? []) as $rawContext) {
            foreach ((array) (is_array($rawContext) ? ($rawContext['nodes'] ?? []) : []) as $rawNode) {
                $rawConfig = is_array($rawNode) && is_array($rawNode['config'] ?? null)
                    ? $rawNode['config'] : [];
                if (trim((string) ($rawConfig['definitionRef'] ?? '')) !== ''
                    || trim((string) (($rawConfig['output'] ?? [])['definitionRef'] ?? '')) !== '') {
                    $managedVariables = true;
                    break 2;
                }
            }
        }
    }
    $variableDefinitions = visual_ivr_validate_variable_definitions(
        (array) ($document['variableDefinitions'] ?? []),
        $errors
    );
    $definitionsByKey = [];
    $definitionsByName = [];
    foreach ($variableDefinitions as $definition) {
        $definitionsByKey[$definition['key']] = $definition;
        $definitionsByName[strtolower($definition['name'])] = $definition;
    }
    $inventory['variable_definitions'] = $variableDefinitions;
    $contexts = [];
    $names = [];
    $entryCount = 0;
    $roles = ['entry', 'standard', 'subroutine'];
    $statuses = ['draft', 'ready', 'disabled'];
    $nodeTypes = [
        'start', 'audio', 'dtmf', 'route', 'hangup',
        'goto_context', 'gosub_context', 'return', 'set_variable', 'http_request',
        'time_condition', 'read_dtmf', 'db_query',
    ];
    foreach (array_values((array) ($document['contexts'] ?? [])) as $contextIndex => $rawContext) {
        if (!is_array($rawContext)) {
            $errors[] = 'Context #' . ($contextIndex + 1) . ' geçersiz';
            continue;
        }
        $key = trim((string) ($rawContext['key'] ?? ''));
        $name = trim((string) ($rawContext['name'] ?? ''));
        $role = trim((string) ($rawContext['role'] ?? 'standard'));
        $status = trim((string) ($rawContext['status'] ?? 'draft'));
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $key) !== 1) {
            $errors[] = ($name !== '' ? $name : 'Context #' . ($contextIndex + 1)) . ': context anahtarı geçersiz';
            continue;
        }
        if (isset($contexts[$key])) {
            $errors[] = $key . ': context anahtarı tekrar ediyor';
            continue;
        }
        $foldedName = mb_strtolower($name, 'UTF-8');
        if ($name === '' || mb_strlen($name) > 160) {
            $errors[] = $key . ': context adı 1-160 karakter olmalıdır';
        } elseif (isset($names[$foldedName])) {
            $errors[] = $name . ': context adı tekrar ediyor';
        }
        $names[$foldedName] = true;
        if (!in_array($role, $roles, true)) {
            $errors[] = $key . ': context rolü geçersiz';
            $role = 'standard';
        }
        if (!in_array($status, $statuses, true)) {
            $errors[] = $key . ': context durumu geçersiz';
            $status = 'draft';
        }
        if ($role === 'entry') {
            $entryCount++;
        }
        $rawEntries = is_array($rawContext['entries'] ?? null)
            ? array_values($rawContext['entries'])
            : [[
                'key' => 'primary',
                'pattern' => (string) ($rawContext['entryPattern'] ?? 's'),
                'description' => '',
                'callerIdMatch' => null,
                'primary' => true,
            ]];
        $entries = [];
        $entryKeys = [];
        $entryPatterns = [];
        $primaryEntries = 0;
        foreach ($rawEntries as $entryIndex => $rawEntry) {
            if (!is_array($rawEntry)) {
                $errors[] = $key . ': giriş #' . ($entryIndex + 1) . ' geçersiz';
                continue;
            }
            $entryKey = trim((string) ($rawEntry['key'] ?? 'entry_' . ($entryIndex + 1)));
            $patternRaw = (string) ($rawEntry['pattern'] ?? '');
            $pattern = visual_ivr_normalize_extension_pattern($patternRaw);
            $callerIdRaw = (string) ($rawEntry['callerIdMatch'] ?? '');
            $callerId = $callerIdRaw === '' ? null : visual_ivr_normalize_extension_pattern($callerIdRaw, false);
            $primary = !empty($rawEntry['primary']);
            if (preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $entryKey) !== 1
                || isset($entryKeys[$entryKey])) {
                $errors[] = $key . ': giriş anahtarı geçersiz veya tekrarlı';
            }
            if ($pattern === null) {
                $errors[] = $key . ': extension pattern geçersiz';
            } elseif (isset($entryPatterns[$pattern . '|' . ($callerId ?? '')])) {
                $errors[] = $key . ': extension pattern/caller ID girişi tekrarlı';
            }
            if ($callerIdRaw !== '' && $callerId === null) {
                $errors[] = $key . ': CallerID eşleşmesi geçersiz';
            }
            $entryKeys[$entryKey] = true;
            $entryPatterns[($pattern ?? '') . '|' . ($callerId ?? '')] = true;
            $primaryEntries += $primary ? 1 : 0;
            $entries[] = [
                'key' => $entryKey,
                'pattern' => $pattern ?? '',
                'priority' => 1,
                'startLabel' => '',
                'description' => mb_substr(trim((string) ($rawEntry['description'] ?? '')), 0, 500),
                'callerIdMatch' => $callerId,
                'primary' => $primary,
            ];
        }
        if (!$entries || $primaryEntries !== 1) {
            $errors[] = $key . ': tam olarak bir birincil extension girişi olmalıdır';
        }
        $context = [
            'key' => $key,
            'name' => mb_substr($name, 0, 160),
            'sourceAlias' => mb_substr(trim((string) ($rawContext['sourceAlias'] ?? $name)), 0, 160),
            'description' => mb_substr(trim((string) ($rawContext['description'] ?? '')), 0, 500),
            'role' => $role,
            'status' => $status,
            'entries' => $entries,
            'nodes' => [],
            'edges' => [],
        ];
        $starts = 0;
        foreach (array_values((array) ($rawContext['nodes'] ?? [])) as $nodeIndex => $rawNode) {
            if (!is_array($rawNode)) {
                $errors[] = $key . ': düğüm #' . ($nodeIndex + 1) . ' geçersiz';
                continue;
            }
            $id = trim((string) ($rawNode['id'] ?? ''));
            $type = trim((string) ($rawNode['type'] ?? ''));
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1) {
                $errors[] = $key . ': düğüm kimliği geçersiz';
                continue;
            }
            if (isset($context['nodes'][$id])) {
                $errors[] = $key . '/' . $id . ': düğüm kimliği tekrar ediyor';
                continue;
            }
            if (!in_array($type, $nodeTypes, true)) {
                $errors[] = $key . '/' . $id . ': düğüm türü geçersiz';
                continue;
            }
            if ($type === 'start') {
                $starts++;
            }
            $context['nodes'][$id] = [
                'id' => $id,
                'type' => $type,
                'label' => mb_substr(trim((string) ($rawNode['label'] ?? '')), 0, 160),
                'x' => max(-100000, min(100000, (float) ($rawNode['x'] ?? 0))),
                'y' => max(-100000, min(100000, (float) ($rawNode['y'] ?? 0))),
                'config' => is_array($rawNode['config'] ?? null) ? $rawNode['config'] : [],
            ];
        }
        if ($starts !== 1) {
            $errors[] = $key . ': tam olarak bir Başlangıç düğümü olmalıdır';
        }
        $ports = [];
        foreach (array_values((array) ($rawContext['edges'] ?? [])) as $edgeIndex => $rawEdge) {
            if (!is_array($rawEdge)) {
                $errors[] = $key . ': bağlantı #' . ($edgeIndex + 1) . ' geçersiz';
                continue;
            }
            $id = trim((string) ($rawEdge['id'] ?? 'e' . ($edgeIndex + 1)));
            $source = trim((string) ($rawEdge['source'] ?? ''));
            $target = trim((string) ($rawEdge['target'] ?? ''));
            $port = trim((string) ($rawEdge['sourcePort'] ?? 'out'));
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1
                || !isset($context['nodes'][$source], $context['nodes'][$target])
                || preg_match('/^[A-Za-z0-9_*#-]{1,32}$/D', $port) !== 1) {
                $errors[] = $key . '/' . $id . ': bağlantı geçersiz';
                continue;
            }
            if (isset($ports[$source . ':' . $port])) {
                $errors[] = $key . '/' . $source . '/' . $port . ': yalnız bir çıkış bağlanabilir';
                continue;
            }
            $ports[$source . ':' . $port] = true;
            $context['edges'][] = [
                'id' => $id, 'source' => $source, 'target' => $target,
                'sourcePort' => $port, 'targetPort' => 'in',
            ];
        }
        $contexts[$key] = $context;
    }
    if (!$contexts) {
        $errors[] = 'Sürümde en az bir context olmalıdır';
    }
    if ($entryCount !== 1) {
        $errors[] = 'Sürümde tam olarak bir giriş context rolü olmalıdır';
    }

    $audio = array_fill_keys(array_map('strval', $inventory['audio'] ?? []), true);
    $extensions = array_fill_keys(array_map('strval', $inventory['extensions'] ?? []), true);
    $queues = array_fill_keys(array_map('strval', $inventory['queues'] ?? []), true);
    $dependencies = [];
    foreach ($contexts as $contextKey => &$context) {
        $outgoing = [];
        foreach ($context['edges'] as $edge) {
            $outgoing[$edge['source']][$edge['sourcePort']] = $edge['target'];
        }
        foreach ($context['nodes'] as $id => &$node) {
            $type = $node['type'];
            $config = $node['config'];
            if (in_array($type, ['start', 'audio', 'gosub_context', 'set_variable'], true)
                && !isset($outgoing[$id]['out'])) {
                $errors[] = $contextKey . '/' . $id . ': çıkış bağlantısı gereklidir';
            }
            if ($type === 'http_request'
                && (!isset($outgoing[$id]['success']) || !isset($outgoing[$id]['error']))) {
                $errors[] = $contextKey . '/' . $id . ': success ve error çıkışları gereklidir';
            }
            if ($type === 'db_query'
                && (!isset($outgoing[$id]['success'])
                    || !isset($outgoing[$id]['not_found'])
                    || !isset($outgoing[$id]['error'])
                    || !isset($outgoing[$id]['timeout']))) {
                $errors[] = $contextKey . '/' . $id
                    . ': success, not_found, error ve timeout çıkışları gereklidir';
            }
            if ($type === 'time_condition'
                && (!isset($outgoing[$id]['match']) || !isset($outgoing[$id]['no_match']))) {
                $errors[] = $contextKey . '/' . $id . ': match ve no_match çıkışları gereklidir';
            }
            if ($type === 'read_dtmf'
                && (!isset($outgoing[$id]['success'])
                    || !isset($outgoing[$id]['timeout'])
                    || !isset($outgoing[$id]['error']))) {
                $errors[] = $contextKey . '/' . $id . ': success, timeout ve error çıkışları gereklidir';
            }
            if (in_array($type, ['route', 'hangup', 'goto_context', 'return'], true)
                && isset($outgoing[$id])) {
                $errors[] = $contextKey . '/' . $id . ': terminal düğümden çıkış yapılamaz';
            }
            if ($type === 'audio') {
                $ref = trim((string) ($config['audioRef'] ?? ''));
                if ($ref === '' || preg_match('/^[A-Za-z0-9_.\/-]{1,512}$/D', $ref) !== 1
                    || (array_key_exists('audio', $inventory) && !isset($audio[$ref]))) {
                    $errors[] = $contextKey . '/' . $id . ': ses kaydı geçersiz';
                }
                $node['config'] = ['audioRef' => $ref, 'interruptible' => !empty($config['interruptible'])];
            } elseif ($type === 'dtmf') {
                $prompt = trim((string) ($config['promptAudioRef'] ?? ''));
                $timeout = (int) ($config['timeoutSeconds'] ?? 5);
                $attempts = (int) ($config['maxAttempts'] ?? 1);
                $options = [];
                foreach ((array) ($config['options'] ?? []) as $option) {
                    $digit = trim((string) (is_array($option) ? ($option['digit'] ?? '') : ''));
                    if (preg_match('/^([0-9]{1,4}|[*#])$/D', $digit) !== 1 || isset($options[$digit])) {
                        $errors[] = $contextKey . '/' . $id . ': DTMF seçeneği geçersiz veya tekrarlı';
                        continue;
                    }
                    $options[$digit] = mb_substr(trim((string) ($option['label'] ?? '')), 0, 120);
                    if (!isset($outgoing[$id][$digit])) {
                        $errors[] = $contextKey . '/' . $id . '/' . $digit . ': çıkış bağlantısı yok';
                    }
                }
                if (!$options || $timeout < 1 || $timeout > 60 || $attempts < 1 || $attempts > 5) {
                    $errors[] = $contextKey . '/' . $id . ': DTMF ayarları geçersiz';
                }
                if ($prompt !== '' && (preg_match('/^[A-Za-z0-9_.\/-]{1,512}$/D', $prompt) !== 1
                    || (array_key_exists('audio', $inventory) && !isset($audio[$prompt])))) {
                    $errors[] = $contextKey . '/' . $id . ': menü ses kaydı geçersiz';
                }
                $node['config'] = [
                    'promptAudioRef' => $prompt, 'timeoutSeconds' => $timeout, 'maxAttempts' => $attempts,
                    'options' => array_map(
                        static fn(string $digit, string $label): array => ['digit' => $digit, 'label' => $label],
                        array_keys($options), array_values($options)
                    ),
                ];
            } elseif ($type === 'time_condition') {
                $startTime = trim((string) ($config['startTime'] ?? ''));
                $endTime = trim((string) ($config['endTime'] ?? ''));
                $weekdays = visual_ivr_normalize_time_selector(
                    (string) ($config['weekdays'] ?? '*'),
                    ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'],
                    0,
                    0
                );
                $monthDays = visual_ivr_normalize_time_selector(
                    (string) ($config['monthDays'] ?? '*'),
                    [],
                    1,
                    31
                );
                $months = visual_ivr_normalize_time_selector(
                    (string) ($config['months'] ?? '*'),
                    ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'],
                    0,
                    0
                );
                $timezone = trim((string) ($config['timezone'] ?? ''));
                if (preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $startTime) !== 1
                    || preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $endTime) !== 1
                    || $weekdays === null || $monthDays === null || $months === null
                    || ($timezone !== ''
                        && preg_match('#^[A-Za-z0-9_+-]+(?:/[A-Za-z0-9_+-]+)+$#D', $timezone) !== 1)) {
                    $errors[] = $contextKey . '/' . $id . ': zaman koşulu geçersiz';
                }
                $node['config'] = [
                    'startTime' => $startTime,
                    'endTime' => $endTime,
                    'weekdays' => $weekdays ?? '',
                    'monthDays' => $monthDays ?? '',
                    'months' => $months ?? '',
                    'timezone' => $timezone,
                    'overnight' => $startTime > $endTime,
                ];
            } elseif ($type === 'read_dtmf') {
                $definitionRef = trim((string) ($config['definitionRef'] ?? ''));
                $definition = $definitionsByKey[$definitionRef] ?? null;
                $variableName = trim((string) ($config['variableName'] ?? ''));
                $prompt = trim((string) ($config['promptAudioRef'] ?? ''));
                $maxDigits = (int) ($config['maxDigits'] ?? 1);
                $attempts = (int) ($config['attempts'] ?? 1);
                $timeout = (int) ($config['timeoutSeconds'] ?? 3);
                if (!$definition || $definition['name'] !== $variableName) {
                    $errors[] = $contextKey . '/' . $id
                        . ': Read hedefi Variables modülünden seçilmelidir';
                }
                if ($prompt !== '' && (preg_match('/^[A-Za-z0-9_.\/-]{1,512}$/D', $prompt) !== 1
                    || (array_key_exists('audio', $inventory) && !isset($audio[$prompt])))) {
                    $errors[] = $contextKey . '/' . $id
                        . ': Read prompt kaydı PBX kataloğunda bulunamadı';
                }
                if ($maxDigits < 1 || $maxDigits > 255 || $attempts < 1 || $attempts > 10
                    || $timeout < 1 || $timeout > 60) {
                    $errors[] = $contextKey . '/' . $id . ': Read sayı sınırları geçersiz';
                }
                $node['config'] = [
                    'definitionRef' => $definitionRef,
                    'variableName' => $variableName,
                    'promptAudioRef' => $prompt,
                    'maxDigits' => $maxDigits,
                    'attempts' => $attempts,
                    'timeoutSeconds' => $timeout,
                    'skipIfUnanswered' => !empty($config['skipIfUnanswered']),
                    'noAnswer' => !empty($config['noAnswer']),
                    'indicationTone' => !empty($config['indicationTone']),
                ];
            } elseif ($type === 'route') {
                $targetType = (string) ($config['targetType'] ?? '');
                $targetRef = trim((string) ($config['targetRef'] ?? ''));
                $ring = (int) ($config['ringSeconds'] ?? 30);
                $routeTypes = [
                    'extension', 'queue', 'ringgroup', 'ivr', 'time', 'announcement',
                    'conference', 'flow', 'disa', 'paging', 'custom', 'hangup',
                ];
                $catalogRefs = [];
                foreach ((array) (($inventory['route_destinations'] ?? [])[$targetType] ?? []) as $item) {
                    if (is_array($item)) {
                        $catalogRefs[(string) ($item['id'] ?? '')] = true;
                    }
                }
                $legacyValid = ($targetType === 'extension' && isset($extensions[$targetRef]))
                    || ($targetType === 'queue' && isset($queues[$targetRef]));
                if (!in_array($targetType, $routeTypes, true)
                    || preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $targetRef) !== 1
                    || (array_key_exists('route_destinations', $inventory)
                        && !isset($catalogRefs[$targetRef]) && !$legacyValid)
                    || $ring < 5 || $ring > 300) {
                    $errors[] = $contextKey . '/' . $id . ': yönlendirme hedefi geçersiz';
                }
                if (!array_key_exists('route_destinations', $inventory) && !$legacyValid) {
                    $warnings[] = $contextKey . '/' . $id
                        . ': eski serbest metin hedef; PBX kataloğuna bağlanmadan değiştirilemez';
                }
                $node['config'] = ['targetType' => $targetType, 'targetRef' => $targetRef, 'ringSeconds' => $ring];
            } elseif (in_array($type, ['goto_context', 'gosub_context'], true)) {
                $target = trim((string) ($config['targetContextKey'] ?? ''));
                $guard = (int) ($config['loopGuard'] ?? 0);
                if (!isset($contexts[$target])) {
                    $errors[] = $contextKey . '/' . $id . ': hedef context bulunamadı veya bu tenant/sürümde değil';
                } elseif ($type === 'gosub_context' && $contexts[$target]['role'] !== 'subroutine') {
                    $errors[] = $contextKey . '/' . $id . ': Gosub hedefi subroutine rolünde olmalıdır';
                }
                if ($guard < 0 || $guard > 100) {
                    $errors[] = $contextKey . '/' . $id . ': döngü koruması 0-100 olmalıdır';
                }
                $node['config'] = ['targetContextKey' => $target, 'loopGuard' => $guard];
                $dependencies[$contextKey][] = ['target' => $target, 'guard' => $guard, 'node' => $id];
            } elseif ($type === 'return') {
                if ($context['role'] !== 'subroutine') {
                    $errors[] = $contextKey . '/' . $id . ': Return yalnız subroutine context içinde kullanılabilir';
                }
                $node['config'] = [];
            } elseif ($type === 'set_variable') {
                $node['config'] = visual_ivr_validate_variable_config(
                    $config,
                    $contextKey . '/' . $id,
                    $errors
                );
                $definitionRef = trim((string) ($config['definitionRef'] ?? ''));
                if ($definitionRef !== '') {
                    $definition = $definitionsByKey[$definitionRef] ?? null;
                    if (!$definition) {
                        $errors[] = $contextKey . '/' . $id . ': değişken tanımı bulunamadı';
                    } elseif ($definition['name'] !== $node['config']['targetName']
                        || $definition['type'] !== $node['config']['valueType']) {
                        $errors[] = $contextKey . '/' . $id . ': değişken tanımı ad/tip ile uyuşmuyor';
                    }
                    $node['config']['definitionRef'] = $definitionRef;
                } elseif ($managedVariables) {
                    $errors[] = $contextKey . '/' . $id
                        . ': Set hedefi Variables modülünden seçilmelidir';
                } else {
                    $warnings[] = $contextKey . '/' . $id
                        . ': eski serbest değişken kullanımı; Variables tanımına bağlanması önerilir';
                }
                foreach ($node['config']['operands'] as $operand) {
                    if (($operand['type'] ?? '') === 'existing_variable'
                        && $managedVariables
                        && !isset($definitionsByName[strtolower((string) ($operand['name'] ?? ''))])) {
                        $errors[] = $contextKey . '/' . $id
                            . ': mevcut değişken Variables modülünde bulunamadı';
                    }
                }
            } elseif ($type === 'http_request') {
                $node['config'] = visual_ivr_validate_http_config(
                    $config,
                    $contextKey . '/' . $id,
                    $inventory,
                    $errors
                );
                if ($managedVariables) {
                    foreach ($node['config']['parameters'] as $parameter) {
                        if ($parameter['sourceType'] === 'variable'
                            && !isset($definitionsByName[strtolower($parameter['value'])])) {
                            $errors[] = $contextKey . '/' . $id
                                . ': HTTP parametre değişkeni Variables modülünde bulunamadı';
                        }
                    }
                    $output = $node['config']['output'];
                    $outputDefinition = $definitionsByKey[$output['definitionRef']] ?? null;
                    if (!$outputDefinition) {
                        $errors[] = $contextKey . '/' . $id
                            . ': HTTP çıktı değişkeni Variables modülünden seçilmelidir';
                    } elseif ($outputDefinition['name'] !== $output['name']
                        || $outputDefinition['type'] !== $output['valueType']) {
                        $errors[] = $contextKey . '/' . $id
                            . ': HTTP çıktı değişkeni tanım adı/tipi ile uyuşmuyor';
                    }
                }
            } elseif ($type === 'db_query') {
                $operationRef = trim((string) ($config['operationRef'] ?? ''));
                $operation = null;
                foreach ((array) ($inventory['db_operations'] ?? []) as $candidate) {
                    if (is_array($candidate) && (string) ($candidate['key'] ?? '') === $operationRef) {
                        $operation = $candidate;
                        break;
                    }
                }
                if (preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $operationRef) !== 1
                    || (array_key_exists('db_operations', $inventory) && !$operation)) {
                    $errors[] = $contextKey . '/' . $id . ': kayıtlı DB operasyonu bulunamadı';
                }
                $parameterDefinitions = [];
                foreach ((array) ($operation['parameters'] ?? []) as $definition) {
                    $parameterDefinitions[(string) ($definition['name'] ?? '')] = $definition;
                }
                $bindings = [];
                foreach ((array) ($config['bindings'] ?? []) as $binding) {
                    if (!is_array($binding)) {
                        continue;
                    }
                    $name = trim((string) ($binding['name'] ?? ''));
                    $source = trim((string) ($binding['sourceType'] ?? ''));
                    $value = (string) ($binding['value'] ?? '');
                    if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $name) !== 1
                        || isset($bindings[$name])
                        || !in_array($source, ['variable', 'literal', 'secret_ref'], true)
                        || ($source === 'variable'
                            && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $value) !== 1)
                        || ($source === 'secret_ref'
                            && preg_match('/^env:ASTERA_IVR_DB_[A-Z0-9_]{1,96}$/D', $value) !== 1)
                        || strlen($value) > 4096) {
                        $errors[] = $contextKey . '/' . $id . ': DB parametre binding geçersiz';
                        continue;
                    }
                    if ($managedVariables && $source === 'variable'
                        && !isset($definitionsByName[strtolower($value)])) {
                        $errors[] = $contextKey . '/' . $id
                            . ': DB parametre değişkeni Variables modülünde bulunamadı';
                    }
                    $bindings[$name] = [
                        'name' => $name, 'sourceType' => $source, 'value' => $value,
                    ];
                }
                if ($operation && (array_diff(array_keys($parameterDefinitions), array_keys($bindings))
                    || array_diff(array_keys($bindings), array_keys($parameterDefinitions)))) {
                    $errors[] = $contextKey . '/' . $id
                        . ': DB parametre bindingleri operasyon tanımıyla eşleşmiyor';
                }
                $outputDefinitions = [];
                foreach ((array) ($operation['outputs'] ?? []) as $definition) {
                    $outputDefinitions[(string) ($definition['field'] ?? '')] = $definition;
                }
                $outputs = [];
                foreach ((array) ($config['outputs'] ?? []) as $output) {
                    if (!is_array($output)) {
                        continue;
                    }
                    $field = trim((string) ($output['field'] ?? ''));
                    $definitionRef = trim((string) ($output['definitionRef'] ?? ''));
                    $variableName = trim((string) ($output['name'] ?? ''));
                    $scope = trim((string) ($output['scope'] ?? 'channel'));
                    $inheritance = trim((string) ($output['inheritance'] ?? 'none'));
                    $valueType = trim((string) ($output['valueType'] ?? 'string'));
                    $variableDefinition = $definitionsByKey[$definitionRef] ?? null;
                    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $field) !== 1
                        || isset($outputs[$field])
                        || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $variableName) !== 1
                        || !in_array($scope, ['channel', 'local'], true)
                        || !in_array($inheritance, ['none', 'single', 'recursive'], true)
                        || ($scope === 'local' && $inheritance !== 'none')
                        || !$variableDefinition
                        || $variableDefinition['name'] !== $variableName
                        || $variableDefinition['type'] !== $valueType
                        || ($operation && (!isset($outputDefinitions[$field])
                            || (($outputDefinitions[$field]['type'] === 'integer'
                                    ? 'number' : $outputDefinitions[$field]['type']) !== $valueType)))) {
                        $errors[] = $contextKey . '/' . $id . ': DB çıktı eşlemesi geçersiz';
                        continue;
                    }
                    $outputs[$field] = [
                        'field' => $field, 'definitionRef' => $definitionRef,
                        'name' => $variableName, 'scope' => $scope,
                        'inheritance' => $inheritance, 'valueType' => $valueType,
                    ];
                }
                if ($operation && (array_diff(array_keys($outputDefinitions), array_keys($outputs))
                    || array_diff(array_keys($outputs), array_keys($outputDefinitions)))) {
                    $errors[] = $contextKey . '/' . $id
                        . ': DB çıktı eşlemeleri operasyon tanımıyla eşleşmiyor';
                }
                $node['config'] = [
                    'operationRef' => $operationRef,
                    'bindings' => array_values($bindings),
                    'outputs' => array_values($outputs),
                ];
            } else {
                $node['config'] = [];
            }
        }
        unset($node);
        $start = '';
        foreach ($context['nodes'] as $id => $node) {
            if ($node['type'] === 'start') {
                $start = $id;
                break;
            }
        }
        if ($start !== '') {
            $seen = [];
            $queue = [$start];
            while ($queue) {
                $current = array_shift($queue);
                if (isset($seen[$current])) {
                    continue;
                }
                $seen[$current] = true;
                foreach ($context['edges'] as $edge) {
                    if ($edge['source'] === $current) {
                        $queue[] = $edge['target'];
                    }
                }
            }
            foreach (array_keys($context['nodes']) as $id) {
                if (!isset($seen[$id])) {
                    $errors[] = $contextKey . '/' . $id . ': Başlangıç düğümünden erişilemiyor';
                }
            }
        }
        $context['nodes'] = array_values($context['nodes']);
    }
    unset($context);

    $canReach = static function (string $from, string $to) use (&$dependencies): bool {
        $seen = [];
        $queue = [$from];
        while ($queue) {
            $item = array_shift($queue);
            if ($item === $to) {
                return true;
            }
            if (isset($seen[$item])) {
                continue;
            }
            $seen[$item] = true;
            foreach ($dependencies[$item] ?? [] as $dependency) {
                $queue[] = $dependency['target'];
            }
        }
        return false;
    };
    foreach ($dependencies as $source => $items) {
        foreach ($items as $dependency) {
            if ($dependency['target'] !== '' && $canReach($dependency['target'], $source)
                && $dependency['guard'] < 1) {
                $errors[] = $source . '/' . $dependency['node']
                    . ': context döngüsü için açık döngü/Gosub koruması gereklidir';
            }
        }
    }
    return [
        'ok' => !$errors,
        'errors' => array_values(array_unique($errors)),
        'warnings' => array_values(array_unique($warnings)),
        'document' => [
            'contexts' => array_values($contexts),
            'variableDefinitions' => $variableDefinitions,
        ],
    ];
}

function visual_ivr_save_document(
    string $deptId,
    int $projectId,
    array $document,
    string $title = ''
): array {
    $validation = visual_ivr_validate_document($document, visual_ivr_inventory($deptId));
    if (!$validation['ok']) {
        throw new InvalidArgumentException(implode("\n", $validation['errors']));
    }
    $pdo = visual_ivr_pdo();
    $pdo->beginTransaction();
    try {
        $project = $pdo->prepare(
            'SELECT project_id FROM ivr_projects WHERE dept_id=:dept AND project_id=:project '
            . 'AND archived_at IS NULL FOR UPDATE'
        );
        $project->execute(['dept' => $deptId, 'project' => $projectId]);
        if (!$project->fetchColumn()) {
            throw new RuntimeException('Proje bulunamadı');
        }
        $number = $pdo->prepare(
            'SELECT COALESCE(max(version_number),0)+1 FROM ivr_versions '
            . 'WHERE dept_id=:dept AND project_id=:project'
        );
        $number->execute(['dept' => $deptId, 'project' => $projectId]);
        $versionNumber = (int) $number->fetchColumn();
        $versionInsert = $pdo->prepare(
            'INSERT INTO ivr_versions '
            . '(dept_id,project_id,version_number,title,created_by,based_on_version_id) '
            . 'VALUES (:dept,:project,:number,:title,:actor,'
            . '(SELECT version_id FROM ivr_versions WHERE dept_id=:dept2 AND project_id=:project2 '
            . 'ORDER BY version_number DESC LIMIT 1)) RETURNING version_id'
        );
        $versionInsert->execute([
            'dept' => $deptId, 'project' => $projectId, 'number' => $versionNumber,
            'title' => mb_substr(trim($title), 0, 160), 'actor' => visual_ivr_actor(),
            'dept2' => $deptId, 'project2' => $projectId,
        ]);
        $versionId = (int) $versionInsert->fetchColumn();
        $definitionIds = [];
        $definitionInsert = $pdo->prepare(
            'INSERT INTO ivr_variable_definitions '
            . '(dept_id,project_id,version_id,definition_key,variable_name,value_type,default_kind,'
            . 'default_value,description,variable_scope,inheritance,sensitive,sort_order) '
            . 'VALUES (:dept,:project,:version,:key,:name,:type,:default_kind,:default_value,'
            . ':description,:scope,:inheritance,:sensitive,:sort) RETURNING definition_id'
        );
        foreach ($validation['document']['variableDefinitions'] as $sort => $definition) {
            $definitionInsert->execute([
                'dept' => $deptId, 'project' => $projectId, 'version' => $versionId,
                'key' => $definition['key'], 'name' => $definition['name'], 'type' => $definition['type'],
                'default_kind' => $definition['defaultKind'],
                'default_value' => $definition['defaultValue'],
                'description' => $definition['description'], 'scope' => $definition['scope'],
                'inheritance' => $definition['inheritance'],
                'sensitive' => $definition['sensitive'] ? 'true' : 'false',
                'sort' => $sort,
            ]);
            $definitionIds[$definition['key']] = (int) $definitionInsert->fetchColumn();
        }
        $contextInsert = $pdo->prepare(
            'INSERT INTO ivr_contexts '
            . '(dept_id,version_id,context_key,display_name,source_alias,description,context_role,context_status,sort_order) '
            . 'VALUES (:dept,:version,:key,:name,:alias,:description,:role,:status,:sort) RETURNING context_id'
        );
        $contextIds = [];
        foreach ($validation['document']['contexts'] as $sort => $context) {
            $contextInsert->execute([
                'dept' => $deptId, 'version' => $versionId, 'key' => $context['key'],
                'name' => $context['name'], 'alias' => $context['sourceAlias'],
                'description' => $context['description'], 'role' => $context['role'],
                'status' => $context['status'], 'sort' => $sort,
            ]);
            $contextIds[$context['key']] = (int) $contextInsert->fetchColumn();
        }
        $entryInsert = $pdo->prepare(
            'INSERT INTO ivr_context_entries '
            . '(dept_id,version_id,context_id,entry_key,extension_pattern,start_priority,start_label,'
            . 'description,callerid_match,is_primary,sort_order) '
            . 'VALUES (:dept,:version,:context,:key,:pattern,:priority,:label,:description,'
            . ':callerid,:primary,:sort)'
        );
        foreach ($validation['document']['contexts'] as $context) {
            foreach ($context['entries'] as $entrySort => $entry) {
                $entryInsert->execute([
                    'dept' => $deptId,
                    'version' => $versionId,
                    'context' => $contextIds[$context['key']],
                    'key' => $entry['key'],
                    'pattern' => $entry['pattern'],
                    'priority' => $entry['priority'],
                    'label' => $entry['startLabel'],
                    'description' => $entry['description'],
                    'callerid' => $entry['callerIdMatch'],
                    'primary' => $entry['primary'] ? 'true' : 'false',
                    'sort' => $entrySort,
                ]);
            }
        }
        $nodeInsert = $pdo->prepare(
            'INSERT INTO ivr_nodes '
            . '(dept_id,version_id,context_id,node_key,node_type,node_label,position_x,position_y) '
            . 'VALUES (:dept,:version,:context,:key,:type,:label,:x,:y) RETURNING node_id'
        );
        $nodeIds = [];
        $contextCallNodes = [];
        foreach ($validation['document']['contexts'] as $context) {
            $contextId = $contextIds[$context['key']];
            foreach ($context['nodes'] as $node) {
                $nodeInsert->execute([
                    'dept' => $deptId, 'version' => $versionId, 'context' => $contextId,
                    'key' => $node['id'], 'type' => $node['type'], 'label' => $node['label'],
                    'x' => $node['x'], 'y' => $node['y'],
                ]);
                $nodeId = (int) $nodeInsert->fetchColumn();
                $nodeIds[$context['key']][$node['id']] = $nodeId;
                $config = $node['config'];
                if ($node['type'] === 'audio') {
                    $statement = $pdo->prepare(
                        'INSERT INTO ivr_node_audio '
                        . '(node_id,dept_id,version_id,audio_ref,interruptible) '
                        . 'VALUES (:node,:dept,:version,:ref,:interruptible)'
                    );
                    $statement->execute([
                        'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                        'ref' => $config['audioRef'], 'interruptible' => $config['interruptible'],
                    ]);
                } elseif ($node['type'] === 'dtmf') {
                    $statement = $pdo->prepare(
                        'INSERT INTO ivr_node_dtmf_menus '
                        . '(node_id,dept_id,version_id,prompt_audio_ref,timeout_seconds,max_attempts) '
                        . 'VALUES (:node,:dept,:version,:prompt,:timeout,:attempts)'
                    );
                    $statement->execute([
                        'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                        'prompt' => $config['promptAudioRef'], 'timeout' => $config['timeoutSeconds'],
                        'attempts' => $config['maxAttempts'],
                    ]);
                    $optionInsert = $pdo->prepare(
                        'INSERT INTO ivr_node_dtmf_options '
                        . '(dept_id,version_id,node_id,digit,option_label) '
                        . 'VALUES (:dept,:version,:node,:digit,:label)'
                    );
                    foreach ($config['options'] as $option) {
                        $optionInsert->execute([
                            'dept' => $deptId, 'version' => $versionId, 'node' => $nodeId,
                            'digit' => $option['digit'], 'label' => $option['label'],
                        ]);
                    }
                } elseif ($node['type'] === 'time_condition') {
                    $statement = $pdo->prepare(
                        'INSERT INTO ivr_node_time_conditions '
                        . '(node_id,dept_id,version_id,context_id,start_time,end_time,weekdays,'
                        . 'month_days,months,timezone) '
                        . 'VALUES (:node,:dept,:version,:context,:start,:end,:weekdays,'
                        . ':month_days,:months,:timezone)'
                    );
                    $statement->execute([
                        'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                        'context' => $contextId, 'start' => $config['startTime'],
                        'end' => $config['endTime'], 'weekdays' => $config['weekdays'],
                        'month_days' => $config['monthDays'], 'months' => $config['months'],
                        'timezone' => $config['timezone'] !== '' ? $config['timezone'] : null,
                    ]);
                } elseif ($node['type'] === 'read_dtmf') {
                    $statement = $pdo->prepare(
                        'INSERT INTO ivr_node_reads '
                        . '(node_id,dept_id,version_id,context_id,definition_id,variable_name,'
                        . 'prompt_audio_ref,max_digits,attempts,timeout_seconds,skip_if_unanswered,'
                        . 'no_answer,indication_tone) '
                        . 'VALUES (:node,:dept,:version,:context,:definition,:variable,:prompt,'
                        . ':digits,:attempts,:timeout,:skip,:no_answer,:tone)'
                    );
                    $statement->execute([
                        'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                        'context' => $contextId,
                        'definition' => $definitionIds[$config['definitionRef']],
                        'variable' => $config['variableName'], 'prompt' => $config['promptAudioRef'],
                        'digits' => $config['maxDigits'], 'attempts' => $config['attempts'],
                        'timeout' => $config['timeoutSeconds'],
                        'skip' => $config['skipIfUnanswered'] ? 'true' : 'false',
                        'no_answer' => $config['noAnswer'] ? 'true' : 'false',
                        'tone' => $config['indicationTone'] ? 'true' : 'false',
                    ]);
                } elseif ($node['type'] === 'route') {
                    $statement = $pdo->prepare(
                        'INSERT INTO ivr_node_routes '
                        . '(node_id,dept_id,version_id,target_type,target_ref,ring_seconds) '
                        . 'VALUES (:node,:dept,:version,:type,:ref,:ring)'
                    );
                    $statement->execute([
                        'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                        'type' => $config['targetType'], 'ref' => $config['targetRef'],
                        'ring' => $config['ringSeconds'],
                    ]);
                } elseif ($node['type'] === 'set_variable') {
                    $statement = $pdo->prepare(
                        'INSERT INTO ivr_node_variable_sets '
                        . '(node_id,dept_id,version_id,context_id,definition_id,target_name,variable_scope,'
                        . 'inheritance,value_type,source_type,function_name) '
                        . 'VALUES (:node,:dept,:version,:context,:definition,:target,:scope,:inheritance,'
                        . ':value_type,:source_type,:function_name)'
                    );
                    $statement->execute([
                        'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                        'context' => $contextId,
                        'definition' => $definitionIds[$config['definitionRef'] ?? ''] ?? null,
                        'target' => $config['targetName'],
                        'scope' => $config['scope'], 'inheritance' => $config['inheritance'],
                        'value_type' => $config['valueType'], 'source_type' => $config['sourceType'],
                        'function_name' => $config['functionName'] !== '' ? $config['functionName'] : null,
                    ]);
                    $operandInsert = $pdo->prepare(
                        'INSERT INTO ivr_node_variable_operands '
                        . '(node_id,dept_id,version_id,operand_index,operand_type,'
                        . 'literal_value,variable_name,field_name) '
                        . 'VALUES (:node,:dept,:version,:index,:type,:literal,:variable,:field)'
                    );
                    foreach ($config['operands'] as $operandIndex => $operand) {
                        $operandInsert->execute([
                            'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                            'index' => $operandIndex, 'type' => $operand['type'],
                            'literal' => $operand['type'] === 'literal' ? $operand['value'] : null,
                            'variable' => $operand['type'] === 'existing_variable' ? $operand['name'] : null,
                            'field' => in_array($operand['type'], ['call_field', 'system_field'], true)
                                ? $operand['field'] : null,
                        ]);
                    }
                } elseif ($node['type'] === 'http_request') {
                    $endpointStatement = $pdo->prepare(
                        'SELECT endpoint_id FROM ivr_http_endpoints '
                        . 'WHERE dept_id=:dept AND endpoint_key=:key AND enabled=TRUE'
                    );
                    $endpointStatement->execute([
                        'dept' => $deptId, 'key' => $config['endpointRef'],
                    ]);
                    $endpointId = (int) $endpointStatement->fetchColumn();
                    if ($endpointId < 1) {
                        throw new InvalidArgumentException('HTTP endpoint allowlist kaydı bulunamadı');
                    }
                    $statement = $pdo->prepare(
                        'INSERT INTO ivr_node_http_operations '
                        . '(node_id,dept_id,version_id,context_id,endpoint_id,http_method,request_path,'
                        . 'request_mode,timeout_ms,max_response_bytes,expected_response_type,redirect_limit) '
                        . 'VALUES (:node,:dept,:version,:context,:endpoint,:method,:path,:mode,:timeout,'
                        . ':max_bytes,:response_type,:redirect_limit)'
                    );
                    $statement->execute([
                        'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                        'context' => $contextId, 'endpoint' => $endpointId, 'method' => $config['method'],
                        'path' => $config['path'], 'mode' => $config['requestMode'],
                        'timeout' => $config['timeoutMs'], 'max_bytes' => $config['maxResponseBytes'],
                        'response_type' => $config['responseType'],
                        'redirect_limit' => $config['redirectLimit'],
                    ]);
                    $parameterInsert = $pdo->prepare(
                        'INSERT INTO ivr_node_http_parameters '
                        . '(node_id,dept_id,version_id,parameter_index,parameter_name,source_type,'
                        . 'variable_name,literal_value,secret_ref_id) '
                        . 'VALUES (:node,:dept,:version,:index,:name,:source,:variable,:literal,:secret)'
                    );
                    foreach ($config['parameters'] as $parameterIndex => $parameter) {
                        $secretId = null;
                        if ($parameter['sourceType'] === 'secret_ref') {
                            $secretStatement = $pdo->prepare(
                                'SELECT secret_ref_id FROM ivr_http_secret_refs '
                                . 'WHERE dept_id=:dept AND secret_key=:key AND enabled=TRUE'
                            );
                            $secretStatement->execute([
                                'dept' => $deptId, 'key' => $parameter['value'],
                            ]);
                            $secretId = (int) $secretStatement->fetchColumn();
                            if ($secretId < 1) {
                                throw new InvalidArgumentException('HTTP secret reference bulunamadı');
                            }
                        }
                        $parameterInsert->execute([
                            'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                            'index' => $parameterIndex, 'name' => $parameter['name'],
                            'source' => $parameter['sourceType'],
                            'variable' => $parameter['sourceType'] === 'variable'
                                ? $parameter['value'] : null,
                            'literal' => $parameter['sourceType'] === 'literal'
                                ? $parameter['value'] : null,
                            'secret' => $secretId,
                        ]);
                    }
                    $output = $config['output'];
                    $outputInsert = $pdo->prepare(
                        'INSERT INTO ivr_node_http_outputs '
                        . '(node_id,dept_id,version_id,definition_id,variable_name,variable_scope,inheritance,value_type) '
                        . 'VALUES (:node,:dept,:version,:definition,:name,:scope,:inheritance,:value_type)'
                    );
                    $outputInsert->execute([
                        'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                        'definition' => $definitionIds[$output['definitionRef'] ?? ''] ?? null,
                        'name' => $output['name'], 'scope' => $output['scope'],
                        'inheritance' => $output['inheritance'], 'value_type' => $output['valueType'],
                    ]);
                } elseif ($node['type'] === 'db_query') {
                    $operationStatement = $pdo->prepare(
                        'SELECT operation_id FROM ivr_db_operations '
                        . 'WHERE dept_id=:dept AND operation_key=:key AND enabled=TRUE'
                    );
                    $operationStatement->execute([
                        'dept' => $deptId, 'key' => $config['operationRef'],
                    ]);
                    $operationId = (int) $operationStatement->fetchColumn();
                    if ($operationId < 1) {
                        throw new InvalidArgumentException('Kayıtlı DB operasyonu bulunamadı');
                    }
                    $nodeDbInsert = $pdo->prepare(
                        'INSERT INTO ivr_node_db_operations '
                        . '(node_id,dept_id,version_id,context_id,operation_id) '
                        . 'VALUES (:node,:dept,:version,:context,:operation)'
                    );
                    $nodeDbInsert->execute([
                        'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                        'context' => $contextId, 'operation' => $operationId,
                    ]);
                    $parameterLookup = $pdo->prepare(
                        'SELECT operation_parameter_id FROM ivr_db_operation_parameters '
                        . 'WHERE dept_id=:dept AND operation_id=:operation AND parameter_name=:name'
                    );
                    $parameterInsert = $pdo->prepare(
                        'INSERT INTO ivr_node_db_parameters '
                        . '(node_id,dept_id,version_id,operation_parameter_id,source_type,'
                        . 'variable_name,literal_value,secret_provider_ref) '
                        . 'VALUES (:node,:dept,:version,:parameter,:source,:variable,:literal,:secret)'
                    );
                    foreach ($config['bindings'] as $binding) {
                        $parameterLookup->execute([
                            'dept' => $deptId, 'operation' => $operationId,
                            'name' => $binding['name'],
                        ]);
                        $parameterId = (int) $parameterLookup->fetchColumn();
                        if ($parameterId < 1) {
                            throw new InvalidArgumentException('DB operasyon parametresi bulunamadı');
                        }
                        $parameterInsert->execute([
                            'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                            'parameter' => $parameterId, 'source' => $binding['sourceType'],
                            'variable' => $binding['sourceType'] === 'variable'
                                ? $binding['value'] : null,
                            'literal' => $binding['sourceType'] === 'literal'
                                ? $binding['value'] : null,
                            'secret' => $binding['sourceType'] === 'secret_ref'
                                ? $binding['value'] : null,
                        ]);
                    }
                    $outputLookup = $pdo->prepare(
                        'SELECT operation_output_id FROM ivr_db_operation_outputs '
                        . 'WHERE dept_id=:dept AND operation_id=:operation AND field_name=:field'
                    );
                    $dbOutputInsert = $pdo->prepare(
                        'INSERT INTO ivr_node_db_outputs '
                        . '(node_id,dept_id,version_id,operation_output_id,definition_id,'
                        . 'variable_name,variable_scope,inheritance) '
                        . 'VALUES (:node,:dept,:version,:output,:definition,:name,:scope,:inheritance)'
                    );
                    foreach ($config['outputs'] as $output) {
                        $outputLookup->execute([
                            'dept' => $deptId, 'operation' => $operationId,
                            'field' => $output['field'],
                        ]);
                        $outputId = (int) $outputLookup->fetchColumn();
                        if ($outputId < 1 || !isset($definitionIds[$output['definitionRef']])) {
                            throw new InvalidArgumentException('DB çıktı eşlemesi bulunamadı');
                        }
                        $dbOutputInsert->execute([
                            'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                            'output' => $outputId,
                            'definition' => $definitionIds[$output['definitionRef']],
                            'name' => $output['name'], 'scope' => $output['scope'],
                            'inheritance' => $output['inheritance'],
                        ]);
                    }
                } elseif (in_array($node['type'], ['goto_context', 'gosub_context'], true)) {
                    $contextCallNodes[] = [
                        'node' => $nodeId, 'context' => $contextId, 'type' => $node['type'],
                        'target' => $config['targetContextKey'], 'guard' => $config['loopGuard'],
                    ];
                }
            }
        }
        $callInsert = $pdo->prepare(
            'INSERT INTO ivr_node_context_calls '
            . '(node_id,dept_id,version_id,context_id,target_context_id,call_mode,loop_guard) '
            . 'VALUES (:node,:dept,:version,:context,:target,:mode,:guard)'
        );
        foreach ($contextCallNodes as $call) {
            $callInsert->execute([
                'node' => $call['node'], 'dept' => $deptId, 'version' => $versionId,
                'context' => $call['context'], 'target' => $contextIds[$call['target']],
                'mode' => $call['type'] === 'goto_context' ? 'goto' : 'gosub',
                'guard' => $call['guard'],
            ]);
        }
        $edgeInsert = $pdo->prepare(
            'INSERT INTO ivr_edges '
            . '(dept_id,version_id,context_id,edge_key,source_node_id,target_node_id,source_port,target_port) '
            . 'VALUES (:dept,:version,:context,:key,:source,:target,:port,:target_port)'
        );
        foreach ($validation['document']['contexts'] as $context) {
            foreach ($context['edges'] as $edge) {
                $edgeInsert->execute([
                    'dept' => $deptId, 'version' => $versionId,
                    'context' => $contextIds[$context['key']], 'key' => $edge['id'],
                    'source' => $nodeIds[$context['key']][$edge['source']],
                    'target' => $nodeIds[$context['key']][$edge['target']],
                    'port' => $edge['sourcePort'], 'target_port' => 'in',
                ]);
            }
        }
        $updated = $pdo->prepare(
            'UPDATE ivr_projects SET updated_at=now(),updated_by=:actor '
            . 'WHERE dept_id=:dept AND project_id=:project'
        );
        $updated->execute([
            'actor' => visual_ivr_actor(), 'dept' => $deptId, 'project' => $projectId,
        ]);
        $pdo->commit();
        return ['version_id' => $versionId, 'version_number' => $versionNumber];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function visual_ivr_load_document(string $deptId, int $projectId, ?int $versionId = null): array
{
    $pdo = visual_ivr_pdo();
    $versionSql = 'SELECT v.version_id,v.version_number,v.version_status,v.title,v.created_at,p.project_name '
        . 'FROM ivr_versions v JOIN ivr_projects p ON p.project_id=v.project_id AND p.dept_id=v.dept_id '
        . 'WHERE v.dept_id=:dept AND v.project_id=:project '
        . ($versionId ? 'AND v.version_id=:version ' : '')
        . 'ORDER BY v.version_number DESC LIMIT 1';
    $params = ['dept' => $deptId, 'project' => $projectId];
    if ($versionId) {
        $params['version'] = $versionId;
    }
    $statement = $pdo->prepare($versionSql);
    $statement->execute($params);
    $version = $statement->fetch();
    if (!$version) {
        throw new RuntimeException('Sürüm bulunamadı');
    }
    $contextStatement = $pdo->prepare(
        'SELECT context_id,context_key,display_name,source_alias,description,context_role,context_status '
        . 'FROM ivr_contexts WHERE dept_id=:dept AND version_id=:version '
        . 'ORDER BY sort_order,context_id'
    );
    $contextStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    $contexts = [];
    $contextKeys = [];
    foreach ($contextStatement->fetchAll() ?: [] as $row) {
        $id = (int) $row['context_id'];
        $contextKeys[$id] = (string) $row['context_key'];
        $contexts[$id] = [
            'key' => (string) $row['context_key'], 'name' => (string) $row['display_name'],
            'sourceAlias' => (string) $row['source_alias'], 'description' => (string) $row['description'],
            'role' => (string) $row['context_role'], 'status' => (string) $row['context_status'],
            'entries' => [], 'nodes' => [], 'edges' => [],
        ];
    }
    $entryStatement = $pdo->prepare(
        'SELECT context_id,entry_key,extension_pattern,start_priority,start_label,description,'
        . 'callerid_match,is_primary FROM ivr_context_entries '
        . 'WHERE dept_id=:dept AND version_id=:version ORDER BY context_id,sort_order,entry_id'
    );
    $entryStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    foreach ($entryStatement->fetchAll() ?: [] as $row) {
        $contexts[(int) $row['context_id']]['entries'][] = [
            'key' => (string) $row['entry_key'],
            'pattern' => (string) $row['extension_pattern'],
            'priority' => (int) $row['start_priority'],
            'startLabel' => (string) $row['start_label'],
            'description' => (string) $row['description'],
            'callerIdMatch' => $row['callerid_match'] === null ? null : (string) $row['callerid_match'],
            'primary' => (bool) $row['is_primary'],
        ];
    }
    $definitionStatement = $pdo->prepare(
        'SELECT definition_key,variable_name,value_type,default_kind,default_value,description,'
        . 'variable_scope,inheritance,sensitive FROM ivr_variable_definitions '
        . 'WHERE dept_id=:dept AND version_id=:version ORDER BY sort_order,definition_id'
    );
    $definitionStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    $variableDefinitions = [];
    foreach ($definitionStatement->fetchAll() ?: [] as $row) {
        $variableDefinitions[] = [
            'key' => (string) $row['definition_key'], 'name' => (string) $row['variable_name'],
            'type' => (string) $row['value_type'], 'defaultKind' => (string) $row['default_kind'],
            'defaultValue' => $row['default_value'] === null ? null : (string) $row['default_value'],
            'description' => (string) $row['description'], 'scope' => (string) $row['variable_scope'],
            'inheritance' => (string) $row['inheritance'], 'sensitive' => (bool) $row['sensitive'],
        ];
    }
    $optionsStatement = $pdo->prepare(
        'SELECT node_id,digit,option_label FROM ivr_node_dtmf_options '
        . 'WHERE dept_id=:dept AND version_id=:version ORDER BY option_id'
    );
    $optionsStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    $options = [];
    foreach ($optionsStatement->fetchAll() ?: [] as $row) {
        $options[(int) $row['node_id']][] = [
            'digit' => (string) $row['digit'], 'label' => (string) $row['option_label'],
        ];
    }
    $variableOperandStatement = $pdo->prepare(
        'SELECT node_id,operand_type,literal_value,variable_name,field_name '
        . 'FROM ivr_node_variable_operands WHERE dept_id=:dept AND version_id=:version '
        . 'ORDER BY node_id,operand_index'
    );
    $variableOperandStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    $variableOperands = [];
    foreach ($variableOperandStatement->fetchAll() ?: [] as $row) {
        $operand = ['type' => (string) $row['operand_type']];
        if ($operand['type'] === 'literal') {
            $operand['value'] = (string) $row['literal_value'];
        } elseif ($operand['type'] === 'existing_variable') {
            $operand['name'] = (string) $row['variable_name'];
        } else {
            $operand['field'] = (string) $row['field_name'];
        }
        $variableOperands[(int) $row['node_id']][] = $operand;
    }
    $httpParameterStatement = $pdo->prepare(
        'SELECT p.node_id,p.parameter_name,p.source_type,p.variable_name,p.literal_value,s.secret_key '
        . 'FROM ivr_node_http_parameters p '
        . 'LEFT JOIN ivr_http_secret_refs s ON s.secret_ref_id=p.secret_ref_id AND s.dept_id=p.dept_id '
        . 'WHERE p.dept_id=:dept AND p.version_id=:version ORDER BY p.node_id,p.parameter_index'
    );
    $httpParameterStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    $httpParameters = [];
    foreach ($httpParameterStatement->fetchAll() ?: [] as $row) {
        $source = (string) $row['source_type'];
        $httpParameters[(int) $row['node_id']][] = [
            'name' => (string) $row['parameter_name'],
            'sourceType' => $source,
            'value' => $source === 'variable' ? (string) $row['variable_name']
                : ($source === 'literal' ? (string) $row['literal_value'] : (string) $row['secret_key']),
        ];
    }
    $dbParameterStatement = $pdo->prepare(
        'SELECT b.node_id,d.parameter_name,b.source_type,b.variable_name,b.literal_value,'
        . 'b.secret_provider_ref FROM ivr_node_db_parameters b '
        . 'JOIN ivr_db_operation_parameters d '
        . 'ON d.operation_parameter_id=b.operation_parameter_id AND d.dept_id=b.dept_id '
        . 'WHERE b.dept_id=:dept AND b.version_id=:version '
        . 'ORDER BY b.node_id,d.parameter_index'
    );
    $dbParameterStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    $dbParameters = [];
    foreach ($dbParameterStatement->fetchAll() ?: [] as $row) {
        $source = (string) $row['source_type'];
        $dbParameters[(int) $row['node_id']][] = [
            'name' => (string) $row['parameter_name'],
            'sourceType' => $source,
            'value' => $source === 'variable' ? (string) $row['variable_name']
                : ($source === 'literal' ? (string) $row['literal_value']
                    : (string) $row['secret_provider_ref']),
        ];
    }
    $dbOutputStatement = $pdo->prepare(
        'SELECT b.node_id,d.field_name,d.value_type,v.definition_key,b.variable_name,'
        . 'b.variable_scope,b.inheritance FROM ivr_node_db_outputs b '
        . 'JOIN ivr_db_operation_outputs d '
        . 'ON d.operation_output_id=b.operation_output_id AND d.dept_id=b.dept_id '
        . 'JOIN ivr_variable_definitions v '
        . 'ON v.definition_id=b.definition_id AND v.dept_id=b.dept_id '
        . 'WHERE b.dept_id=:dept AND b.version_id=:version '
        . 'ORDER BY b.node_id,d.output_index'
    );
    $dbOutputStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    $dbOutputs = [];
    foreach ($dbOutputStatement->fetchAll() ?: [] as $row) {
        $dbOutputs[(int) $row['node_id']][] = [
            'field' => (string) $row['field_name'],
            'definitionRef' => (string) $row['definition_key'],
            'name' => (string) $row['variable_name'],
            'scope' => (string) $row['variable_scope'],
            'inheritance' => (string) $row['inheritance'],
            'valueType' => (string) $row['value_type'] === 'integer'
                ? 'number' : (string) $row['value_type'],
        ];
    }
    $nodesStatement = $pdo->prepare(
        'SELECT n.context_id,n.node_id,n.node_key,n.node_type,n.node_label,n.position_x,n.position_y,'
        . 'a.audio_ref,a.interruptible,m.prompt_audio_ref,m.timeout_seconds,m.max_attempts,'
        . 'r.target_type,r.target_ref,r.ring_seconds,cc.call_mode,cc.loop_guard,cc.target_context_id,'
        . 'vs.target_name AS variable_target,vs.variable_scope AS variable_scope,'
        . 'vs.inheritance AS variable_inheritance,vs.value_type AS variable_value_type,'
        . 'vs.source_type AS variable_source_type,vs.function_name AS variable_function_name,'
        . 'vd.definition_key AS variable_definition_key,'
        . 'tc.start_time AS time_start,tc.end_time AS time_end,tc.weekdays AS time_weekdays,'
        . 'tc.month_days AS time_month_days,tc.months AS time_months,tc.timezone AS time_timezone,'
        . 'rd.variable_name AS read_variable,rd.prompt_audio_ref AS read_prompt,'
        . 'rd.max_digits AS read_max_digits,rd.attempts AS read_attempts,'
        . 'rd.timeout_seconds AS read_timeout,rd.skip_if_unanswered AS read_skip,'
        . 'rd.no_answer AS read_no_answer,rd.indication_tone AS read_tone,'
        . 'rvd.definition_key AS read_definition_key,'
        . 'ho.http_method,ho.request_path,ho.request_mode,ho.timeout_ms,ho.max_response_bytes,'
        . 'ho.expected_response_type,ho.redirect_limit,he.endpoint_key,'
        . 'hout.variable_name AS output_name,hout.variable_scope AS output_scope,'
        . 'hout.inheritance AS output_inheritance,hout.value_type AS output_value_type,'
        . 'hvd.definition_key AS output_definition_key,dbo.operation_key AS db_operation_key '
        . 'FROM ivr_nodes n '
        . 'LEFT JOIN ivr_node_audio a ON a.version_id=n.version_id AND a.node_id=n.node_id '
        . 'LEFT JOIN ivr_node_dtmf_menus m ON m.version_id=n.version_id AND m.node_id=n.node_id '
        . 'LEFT JOIN ivr_node_routes r ON r.version_id=n.version_id AND r.node_id=n.node_id '
        . 'LEFT JOIN ivr_node_context_calls cc ON cc.version_id=n.version_id AND cc.node_id=n.node_id '
        . 'LEFT JOIN ivr_node_time_conditions tc ON tc.version_id=n.version_id AND tc.node_id=n.node_id '
        . 'LEFT JOIN ivr_node_reads rd ON rd.version_id=n.version_id AND rd.node_id=n.node_id '
        . 'LEFT JOIN ivr_variable_definitions rvd ON rvd.definition_id=rd.definition_id AND rvd.dept_id=rd.dept_id '
        . 'LEFT JOIN ivr_node_variable_sets vs ON vs.version_id=n.version_id AND vs.node_id=n.node_id '
        . 'LEFT JOIN ivr_variable_definitions vd ON vd.definition_id=vs.definition_id AND vd.dept_id=vs.dept_id '
        . 'LEFT JOIN ivr_node_http_operations ho ON ho.version_id=n.version_id AND ho.node_id=n.node_id '
        . 'LEFT JOIN ivr_http_endpoints he ON he.endpoint_id=ho.endpoint_id AND he.dept_id=ho.dept_id '
        . 'LEFT JOIN ivr_node_http_outputs hout ON hout.version_id=n.version_id AND hout.node_id=n.node_id '
        . 'LEFT JOIN ivr_variable_definitions hvd ON hvd.definition_id=hout.definition_id AND hvd.dept_id=hout.dept_id '
        . 'LEFT JOIN ivr_node_db_operations ndb ON ndb.version_id=n.version_id AND ndb.node_id=n.node_id '
        . 'LEFT JOIN ivr_db_operations dbo ON dbo.operation_id=ndb.operation_id AND dbo.dept_id=ndb.dept_id '
        . 'WHERE n.dept_id=:dept AND n.version_id=:version ORDER BY n.context_id,n.node_id'
    );
    $nodesStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    $nodeKeys = [];
    foreach ($nodesStatement->fetchAll() ?: [] as $row) {
        $contextId = (int) $row['context_id'];
        $nodeId = (int) $row['node_id'];
        $type = (string) $row['node_type'];
        $config = match ($type) {
            'audio' => [
                'audioRef' => (string) $row['audio_ref'], 'interruptible' => (bool) $row['interruptible'],
            ],
            'dtmf' => [
                'promptAudioRef' => (string) $row['prompt_audio_ref'],
                'timeoutSeconds' => (int) $row['timeout_seconds'],
                'maxAttempts' => (int) $row['max_attempts'], 'options' => $options[$nodeId] ?? [],
            ],
            'route' => [
                'targetType' => (string) $row['target_type'], 'targetRef' => (string) $row['target_ref'],
                'ringSeconds' => (int) $row['ring_seconds'],
            ],
            'goto_context', 'gosub_context' => [
                'targetContextKey' => $contextKeys[(int) $row['target_context_id']] ?? '',
                'loopGuard' => (int) $row['loop_guard'],
            ],
            'set_variable' => [
                'targetName' => (string) $row['variable_target'],
                'definitionRef' => (string) $row['variable_definition_key'],
                'scope' => (string) $row['variable_scope'],
                'inheritance' => (string) $row['variable_inheritance'],
                'valueType' => (string) $row['variable_value_type'],
                'sourceType' => (string) $row['variable_source_type'],
                'functionName' => (string) $row['variable_function_name'],
                'operands' => $variableOperands[$nodeId] ?? [],
            ],
            'time_condition' => [
                'startTime' => substr((string) $row['time_start'], 0, 5),
                'endTime' => substr((string) $row['time_end'], 0, 5),
                'weekdays' => (string) $row['time_weekdays'],
                'monthDays' => (string) $row['time_month_days'],
                'months' => (string) $row['time_months'],
                'timezone' => (string) $row['time_timezone'],
                'overnight' => (string) $row['time_start'] > (string) $row['time_end'],
            ],
            'read_dtmf' => [
                'definitionRef' => (string) $row['read_definition_key'],
                'variableName' => (string) $row['read_variable'],
                'promptAudioRef' => (string) $row['read_prompt'],
                'maxDigits' => (int) $row['read_max_digits'],
                'attempts' => (int) $row['read_attempts'],
                'timeoutSeconds' => (int) $row['read_timeout'],
                'skipIfUnanswered' => (bool) $row['read_skip'],
                'noAnswer' => (bool) $row['read_no_answer'],
                'indicationTone' => (bool) $row['read_tone'],
            ],
            'http_request' => [
                'endpointRef' => (string) $row['endpoint_key'],
                'method' => (string) $row['http_method'],
                'path' => (string) $row['request_path'],
                'requestMode' => (string) $row['request_mode'],
                'timeoutMs' => (int) $row['timeout_ms'],
                'maxResponseBytes' => (int) $row['max_response_bytes'],
                'responseType' => (string) $row['expected_response_type'],
                'redirectLimit' => (int) $row['redirect_limit'],
                'parameters' => $httpParameters[$nodeId] ?? [],
                'output' => [
                    'name' => (string) $row['output_name'],
                    'definitionRef' => (string) $row['output_definition_key'],
                    'scope' => (string) $row['output_scope'],
                    'inheritance' => (string) $row['output_inheritance'],
                    'valueType' => (string) $row['output_value_type'],
                ],
            ],
            'db_query' => [
                'operationRef' => (string) $row['db_operation_key'],
                'bindings' => $dbParameters[$nodeId] ?? [],
                'outputs' => $dbOutputs[$nodeId] ?? [],
            ],
            default => [],
        };
        $nodeKeys[$contextId][$nodeId] = (string) $row['node_key'];
        $contexts[$contextId]['nodes'][] = [
            'id' => (string) $row['node_key'], 'type' => $type, 'label' => (string) $row['node_label'],
            'x' => (float) $row['position_x'], 'y' => (float) $row['position_y'], 'config' => $config,
        ];
    }
    $edgesStatement = $pdo->prepare(
        'SELECT context_id,edge_key,source_node_id,target_node_id,source_port,target_port '
        . 'FROM ivr_edges WHERE dept_id=:dept AND version_id=:version ORDER BY edge_id'
    );
    $edgesStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    foreach ($edgesStatement->fetchAll() ?: [] as $row) {
        $contextId = (int) $row['context_id'];
        $contexts[$contextId]['edges'][] = [
            'id' => (string) $row['edge_key'],
            'source' => $nodeKeys[$contextId][(int) $row['source_node_id']],
            'target' => $nodeKeys[$contextId][(int) $row['target_node_id']],
            'sourcePort' => (string) $row['source_port'], 'targetPort' => (string) $row['target_port'],
        ];
    }
    return [
        'version' => $version,
        'document' => [
            'contexts' => array_values($contexts),
            'variableDefinitions' => $variableDefinitions,
        ],
    ];
}

function visual_ivr_compile_document(
    array $document,
    string $deptId,
    int $projectId,
    int $versionNumber,
    int $asterisk
): array {
    if (!in_array($asterisk, [13, 22], true)) {
        throw new InvalidArgumentException('Asterisk sürümü 13 veya 22 olmalıdır');
    }
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $deptId) !== 1
        || $projectId < 1 || $versionNumber < 1) {
        throw new InvalidArgumentException('HTTP runtime kimliği için proje/sürüm bilgisi geçersiz');
    }
    $validation = visual_ivr_validate_document($document);
    if (!$validation['ok']) {
        throw new InvalidArgumentException(implode("\n", $validation['errors']));
    }
    $contexts = [];
    $compiledNames = [];
    foreach ($validation['document']['contexts'] as $context) {
        $contexts[$context['key']] = $context;
        $compiledNames[$context['key']] = visual_ivr_context_compiled_name(
            $deptId, $projectId, $versionNumber, $context['key'], $context['sourceAlias']
        );
    }
    $hasHttp = false;
    $hasDb = false;
    foreach ($contexts as $context) {
        foreach ($context['nodes'] as $node) {
            if ($node['type'] === 'http_request') {
                $hasHttp = true;
            } elseif ($node['type'] === 'db_query') {
                $hasDb = true;
            }
        }
    }
    $httpRuntimePath = (string) (getenv('ASTERA_IVR_HTTP_AGI_PATH')
        ?: '/var/lib/asterisk/agi-bin/astera_http_operation.php');
    $httpRuntimeAvailable = !$hasHttp || (
        getenv('ASTERA_IVR_HTTP_RUNTIME_ENABLED') === '1'
        && is_file($httpRuntimePath)
        && (PHP_OS_FAMILY === 'Windows' || is_executable($httpRuntimePath))
    );
    $dbRuntimePath = (string) (getenv('ASTERA_IVR_DB_AGI_PATH')
        ?: '/var/lib/asterisk/agi-bin/astera_db_operation.php');
    $dbRuntimeAvailable = !$hasDb || (
        getenv('ASTERA_IVR_DB_RUNTIME_ENABLED') === '1'
        && is_file($dbRuntimePath)
        && (PHP_OS_FAMILY === 'Windows' || is_executable($dbRuntimePath))
    );
    $entry = current(array_filter(
        $contexts,
        static fn(array $context): bool => $context['role'] === 'entry'
    ));
    $lines = [
        '; Astera Visual IVR context önizlemesi - Asterisk ' . $asterisk,
        '; Değişmez proje sürümü; üretime otomatik uygulanmaz.',
    ];
    if ($hasHttp && !$httpRuntimeAvailable) {
        $lines[] = '; UYARI: HTTP düğümleri preview-only; doğrulanmış Astera AGI runtime etkin değil.';
    }
    if ($hasDb && !$dbRuntimeAvailable) {
        $lines[] = '; UYARI: DB düğümleri preview-only; doğrulanmış Astera DB AGI runtime etkin değil.';
    }
    foreach ($contexts as $contextKey => $context) {
        $nodes = [];
        $targets = [];
        $labels = [];
        foreach ($context['nodes'] as $node) {
            $nodes[$node['id']] = $node;
            $labels[$node['id']] = 'n_' . substr(hash('sha1', $contextKey . ':' . $node['id']), 0, 12);
        }
        foreach ($context['edges'] as $edge) {
            $targets[$edge['source']][$edge['sourcePort']] = $edge['target'];
        }
        $start = current(array_filter($nodes, static fn(array $node): bool => $node['type'] === 'start'));
        $primaryEntry = current(array_filter(
            $context['entries'],
            static fn(array $item): bool => $item['primary']
        ));
        $primaryPattern = (string) $primaryEntry['pattern'];
        $lines[] = '';
        $lines[] = '; Source context: ' . $context['sourceAlias'] . ' | ' . $context['name'];
        $lines[] = '[' . $compiledNames[$contextKey] . ']';
        $entryTarget = $primaryPattern
            . (($primaryEntry['callerIdMatch'] ?? null) !== null
                ? '/' . $primaryEntry['callerIdMatch'] : '');
        $lines[] = 'exten => ' . $entryTarget . ',1,NoOp(Astera context ' . $contextKey . ')';
        if ($context['role'] === 'entry') {
            foreach ($validation['document']['variableDefinitions'] as $definition) {
                $defaultLine = visual_ivr_render_definition_default($definition);
                if ($defaultLine !== null) {
                    $lines[] = ' same => n,' . $defaultLine;
                }
            }
        }
        $lines[] = ' same => n,Goto(' . $labels[$start['id']] . ')';
        foreach ($nodes as $id => $node) {
            $next = static fn(string $port = 'out'): string =>
                (string) ($labels[$targets[$id][$port] ?? ''] ?? '');
            $lines[] = ' same => n(' . $labels[$id] . '),NoOp(Astera node ' . $id . ')';
            if ($node['type'] === 'start') {
                $lines[] = ' same => n,Goto(' . $next() . ')';
            } elseif ($node['type'] === 'audio') {
                $lines[] = ' same => n,' . ($node['config']['interruptible'] ? 'Background' : 'Playback')
                    . '(' . $node['config']['audioRef'] . ')';
                $lines[] = ' same => n,Goto(' . $next() . ')';
            } elseif ($node['type'] === 'set_variable') {
                $lines[] = ' same => n,' . visual_ivr_render_variable_set($node['config']);
                $lines[] = ' same => n,Goto(' . $next() . ')';
            } elseif ($node['type'] === 'time_condition') {
                $config = $node['config'];
                $timezone = $config['timezone'] !== '' ? ',' . $config['timezone'] : '';
                $lines[] = ' same => n,GotoIfTime('
                    . $config['startTime'] . '-' . $config['endTime'] . ','
                    . $config['weekdays'] . ',' . $config['monthDays'] . ','
                    . $config['months'] . $timezone . '?'
                    . $next('match') . ':' . $next('no_match') . ')';
            } elseif ($node['type'] === 'read_dtmf') {
                $config = $node['config'];
                $flags = ($config['skipIfUnanswered'] ? 's' : '')
                    . ($config['noAnswer'] ? 'n' : '')
                    . ($config['indicationTone'] ? 'i' : '');
                $lines[] = ' same => n,Read(' . $config['variableName'] . ','
                    . $config['promptAudioRef'] . ',' . $config['maxDigits'] . ','
                    . $flags . ',' . $config['attempts'] . ',' . $config['timeoutSeconds'] . ')';
                $lines[] = ' same => n,GotoIf($["${READSTATUS}"="OK"]?'
                    . $next('success') . ')';
                $lines[] = ' same => n,GotoIf($["${READSTATUS}"="TIMEOUT"]?'
                    . $next('timeout') . ':' . $next('error') . ')';
            } elseif ($node['type'] === 'dtmf') {
                $prompt = $node['config']['promptAudioRef'] !== ''
                    ? $node['config']['promptAudioRef'] : 'silence/1';
                $lines[] = ' same => n,Read(ASTERA_DIGIT,' . $prompt . ',4,,'
                    . $node['config']['maxAttempts'] . ',' . $node['config']['timeoutSeconds'] . ')';
                foreach ($node['config']['options'] as $option) {
                    $lines[] = ' same => n,GotoIf($["${ASTERA_DIGIT}"="' . $option['digit']
                        . '"]?' . $next($option['digit']) . ')';
                }
                $lines[] = ' same => n,Hangup()';
            } elseif ($node['type'] === 'route') {
                if ($node['config']['targetType'] === 'extension') {
                    $lines[] = ' same => n,Dial(PJSIP/' . $node['config']['targetRef'] . ','
                        . $node['config']['ringSeconds'] . ')';
                    $lines[] = ' same => n,Hangup()';
                } elseif ($node['config']['targetType'] === 'queue') {
                    $lines[] = ' same => n,Queue(' . $node['config']['targetRef'] . ')';
                    $lines[] = ' same => n,Hangup()';
                } else {
                    foreach (preg_split('/\R/', trim(dest_goto(
                        $deptId,
                        $node['config']['targetType'],
                        $node['config']['targetRef'],
                        ctx($deptId, 'int')
                    ))) ?: [] as $routeLine) {
                        if ($routeLine !== '') {
                            $lines[] = $routeLine;
                        }
                    }
                }
            } elseif (in_array($node['type'], ['goto_context', 'gosub_context'], true)) {
                $guard = (int) $node['config']['loopGuard'];
                if ($guard > 0) {
                    $variable = 'ASTERA_GUARD_' . strtoupper(substr(hash('sha1', $contextKey . $id), 0, 8));
                    $lines[] = ' same => n,Set(' . $variable . '=$[${' . $variable . '} + 1])';
                    $lines[] = ' same => n,GotoIf($[${' . $variable . '} > ' . $guard . ']?guard_hangup)';
                }
                $targetContext = $compiledNames[$node['config']['targetContextKey']];
                $targetDocument = $contexts[$node['config']['targetContextKey']];
                $targetEntry = current(array_filter(
                    $targetDocument['entries'],
                    static fn(array $item): bool => $item['primary']
                ));
                $targetPattern = (string) $targetEntry['pattern'];
                if ($node['type'] === 'goto_context') {
                    $lines[] = ' same => n,Goto(' . $targetContext . ',' . $targetPattern . ',1)';
                } else {
                    $lines[] = ' same => n,Gosub(' . $targetContext . ',' . $targetPattern . ',1)';
                    $lines[] = ' same => n,Goto(' . $next() . ')';
                }
            } elseif ($node['type'] === 'return') {
                $lines[] = ' same => n,Return()';
            } elseif ($node['type'] === 'http_request') {
                if ($httpRuntimeAvailable) {
                    $lines[] = ' ; Astera HTTP operation ' . $id . ' (configuration loaded server-side)';
                    $lines[] = ' same => n,AGI(astera_http_operation.php,'
                        . $deptId . ',' . $projectId . ',' . $versionNumber . ',' . $id . ')';
                    $lines[] = ' same => n,GotoIf($["${ASTERA_HTTP_STATUS}"="SUCCESS"]?'
                        . $next('success') . ':' . $next('error') . ')';
                } else {
                    $lines[] = ' ; PREVIEW-ONLY HTTP ' . $node['config']['method']
                        . ' endpoint=' . $node['config']['endpointRef']
                        . ' path=' . $node['config']['path']
                        . ' output=' . $node['config']['output']['name'];
                    $lines[] = ' same => n,NoOp(ASTERA HTTP preview-only ' . $id . ')';
                    $lines[] = ' same => n,Goto(' . $next('error') . ')';
                }
            } elseif ($node['type'] === 'db_query') {
                if ($dbRuntimeAvailable) {
                    $lines[] = ' ; Astera DB operation ' . $id
                        . ' (profile and SQL loaded server-side)';
                    $lines[] = ' same => n,AGI(astera_db_operation.php,'
                        . $deptId . ',' . $projectId . ',' . $versionNumber . ',' . $id . ')';
                    $lines[] = ' same => n,GotoIf($["${ASTERA_DB_STATUS}"="SUCCESS"]?'
                        . $next('success') . ')';
                    $lines[] = ' same => n,GotoIf($["${ASTERA_DB_STATUS}"="NOT_FOUND"]?'
                        . $next('not_found') . ')';
                    $lines[] = ' same => n,GotoIf($["${ASTERA_DB_STATUS}"="TIMEOUT"]?'
                        . $next('timeout') . ':' . $next('error') . ')';
                } else {
                    $lines[] = ' ; PREVIEW-ONLY DB operation=' . $node['config']['operationRef'];
                    $lines[] = ' same => n,NoOp(ASTERA DB preview-only ' . $id . ')';
                    $lines[] = ' same => n,Goto(' . $next('error') . ')';
                }
            } else {
                $lines[] = ' same => n,Hangup()';
            }
        }
        $lines[] = ' same => n(guard_hangup),Hangup()';
        foreach ($context['entries'] as $entryItem) {
            if ($entryItem['primary']) {
                continue;
            }
            $aliasTarget = $entryItem['pattern']
                . ($entryItem['callerIdMatch'] !== null ? '/' . $entryItem['callerIdMatch'] : '');
            $lines[] = 'exten => ' . $aliasTarget . ',1,Goto(' . $primaryPattern . ',1)';
        }
    }
    return [
        'target' => 'asterisk-' . $asterisk,
        'deploy_ready' => (!$hasHttp || $httpRuntimeAvailable)
            && (!$hasDb || $dbRuntimeAvailable),
        'warnings' => array_values(array_filter([
            $hasHttp && !$httpRuntimeAvailable
                ? 'HTTP operasyonları yerel Astera broker/AGI runtime olmadan yayınlanamaz; önizleme error koluna gider.'
                : null,
            $hasDb && !$dbRuntimeAvailable
                ? 'DB operasyonları yerel Astera broker/AGI runtime olmadan yayınlanamaz; önizleme error koluna gider.'
                : null,
        ])),
        'entry_context' => $compiledNames[$entry['key']],
        'context_map' => $compiledNames,
        'capabilities' => [
            'version' => $asterisk, 'goto' => true, 'gosub' => true, 'return' => true,
            'typed_set' => true, 'goto_if_time' => true, 'read_status' => true,
            'timezone_argument' => true, 'http_broker' => $httpRuntimeAvailable,
            'db_broker' => $dbRuntimeAvailable,
        ],
        'ir' => [
            'schema' => 'astera.visual-ivr.ir.v2',
            'entryContextKey' => $entry['key'],
            'contexts' => array_values($contexts),
            'compiledContextNames' => $compiledNames,
        ],
        'dialplan' => implode("\n", $lines),
    ];
}
