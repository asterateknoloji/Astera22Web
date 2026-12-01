<?php
declare(strict_types=1);

function visual_ivr_pdo(): PDO
{
    $pdo = pbx_relational_pdo();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Visual IVR veritabanı bağlantısı kullanılamıyor');
    }
    return $pdo;
}

function visual_ivr_actor(): string
{
    return mb_substr(trim((string) ($_SESSION['user'] ?? $_SESSION['username'] ?? 'panel')), 0, 120);
}

function visual_ivr_slug(string $value): string
{
    $value = mb_strtolower(trim($value), 'UTF-8');
    $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
    $value = strtolower($ascii === false ? $value : $ascii);
    $value = trim((string) preg_replace('/[^a-z0-9]+/', '-', $value), '-');
    return substr($value !== '' ? $value : 'ivr-projesi', 0, 80);
}

function visual_ivr_projects(string $deptId): array
{
    $statement = visual_ivr_pdo()->prepare(
        'SELECT p.project_id,p.project_name,p.project_slug,p.archived_at,p.created_at,p.updated_at,'
        . '(SELECT max(v.version_number) FROM ivr_versions v '
        . 'WHERE v.dept_id=p.dept_id AND v.project_id=p.project_id) AS latest_version '
        . 'FROM ivr_projects p WHERE p.dept_id=:dept AND p.archived_at IS NULL '
        . 'ORDER BY p.updated_at DESC,p.project_id DESC'
    );
    $statement->execute(['dept' => $deptId]);
    return $statement->fetchAll() ?: [];
}

function visual_ivr_project_create(string $deptId, string $name): array
{
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 160) {
        throw new InvalidArgumentException('Proje adı 1-160 karakter olmalıdır');
    }
    $pdo = visual_ivr_pdo();
    $baseSlug = visual_ivr_slug($name);
    $slug = $baseSlug;
    for ($suffix = 1; $suffix <= 100; $suffix++) {
        $exists = $pdo->prepare(
            'SELECT 1 FROM ivr_projects WHERE dept_id=:dept AND project_slug=:slug'
        );
        $exists->execute(['dept' => $deptId, 'slug' => $slug]);
        if (!$exists->fetchColumn()) {
            break;
        }
        $slug = substr($baseSlug, 0, 74) . '-' . ($suffix + 1);
    }
    $statement = $pdo->prepare(
        'INSERT INTO ivr_projects '
        . '(dept_id,project_name,project_slug,created_by,updated_by) '
        . 'VALUES (:dept,:name,:slug,:actor,:actor) '
        . 'RETURNING project_id,project_name,project_slug,created_at,updated_at'
    );
    $statement->execute([
        'dept' => $deptId, 'name' => $name, 'slug' => $slug, 'actor' => visual_ivr_actor(),
    ]);
    return $statement->fetch() ?: [];
}

function visual_ivr_project_update(string $deptId, int $projectId, string $name): array
{
    $name = trim($name);
    if ($projectId < 1 || $name === '' || mb_strlen($name) > 160) {
        throw new InvalidArgumentException('Geçersiz proje');
    }
    $statement = visual_ivr_pdo()->prepare(
        'UPDATE ivr_projects SET project_name=:name,updated_by=:actor,updated_at=now() '
        . 'WHERE dept_id=:dept AND project_id=:project AND archived_at IS NULL '
        . 'RETURNING project_id,project_name,project_slug,updated_at'
    );
    $statement->execute([
        'dept' => $deptId, 'project' => $projectId, 'name' => $name, 'actor' => visual_ivr_actor(),
    ]);
    $project = $statement->fetch();
    if (!$project) {
        throw new RuntimeException('Proje bulunamadı');
    }
    return $project;
}

function visual_ivr_project_archive(string $deptId, int $projectId): void
{
    $statement = visual_ivr_pdo()->prepare(
        'UPDATE ivr_projects SET archived_at=now(),updated_at=now(),updated_by=:actor '
        . 'WHERE dept_id=:dept AND project_id=:project AND archived_at IS NULL'
    );
    $statement->execute([
        'dept' => $deptId, 'project' => $projectId, 'actor' => visual_ivr_actor(),
    ]);
    if ($statement->rowCount() !== 1) {
        throw new RuntimeException('Proje bulunamadı');
    }
}

function visual_ivr_decode_graph(string $payload): array
{
    if ($payload === '' || strlen($payload) > 1048576) {
        throw new InvalidArgumentException('Akış verisi boş veya çok büyük');
    }
    try {
        $graph = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('Akış verisi geçerli JSON değil');
    }
    if (!is_array($graph)) {
        throw new InvalidArgumentException('Akış verisi geçersiz');
    }
    return [
        'nodes' => array_values(is_array($graph['nodes'] ?? null) ? $graph['nodes'] : []),
        'edges' => array_values(is_array($graph['edges'] ?? null) ? $graph['edges'] : []),
    ];
}

/**
 * @param array{extensions?:list<string>,queues?:list<string>,audio?:list<string>} $inventory
 * @return array{ok:bool,errors:list<string>,warnings:list<string>,graph:array}
 */
function visual_ivr_validate_graph(array $graph, array $inventory = []): array
{
    $errors = [];
    $warnings = [];
    $nodes = [];
    $starts = [];
    $types = ['start', 'audio', 'dtmf', 'route', 'hangup'];
    foreach (array_values((array) ($graph['nodes'] ?? [])) as $index => $raw) {
        if (!is_array($raw)) {
            $errors[] = 'Düğüm #' . ($index + 1) . ' geçersiz';
            continue;
        }
        $id = trim((string) ($raw['id'] ?? ''));
        $type = trim((string) ($raw['type'] ?? ''));
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1) {
            $errors[] = 'Düğüm kimliği geçersiz: ' . ($id !== '' ? $id : '#' . ($index + 1));
            continue;
        }
        if (isset($nodes[$id])) {
            $errors[] = 'Düğüm kimliği tekrar ediyor: ' . $id;
            continue;
        }
        if (!in_array($type, $types, true)) {
            $errors[] = $id . ': düğüm türü geçersiz';
            continue;
        }
        $config = is_array($raw['config'] ?? null) ? $raw['config'] : [];
        $nodes[$id] = [
            'id' => $id,
            'type' => $type,
            'label' => mb_substr(trim((string) ($raw['label'] ?? '')), 0, 160),
            'x' => max(-100000, min(100000, (float) ($raw['x'] ?? 0))),
            'y' => max(-100000, min(100000, (float) ($raw['y'] ?? 0))),
            'config' => $config,
        ];
        if ($type === 'start') {
            $starts[] = $id;
        }
    }
    if (count($starts) !== 1) {
        $errors[] = 'Akışta tam olarak bir Başlangıç düğümü olmalıdır';
    }

    $edges = [];
    $outgoing = [];
    foreach (array_values((array) ($graph['edges'] ?? [])) as $index => $raw) {
        if (!is_array($raw)) {
            $errors[] = 'Bağlantı #' . ($index + 1) . ' geçersiz';
            continue;
        }
        $id = trim((string) ($raw['id'] ?? 'e' . ($index + 1)));
        $source = trim((string) ($raw['source'] ?? ''));
        $target = trim((string) ($raw['target'] ?? ''));
        $port = trim((string) ($raw['sourcePort'] ?? 'out'));
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1) {
            $errors[] = 'Bağlantı kimliği geçersiz: ' . $id;
            continue;
        }
        if (!isset($nodes[$source]) || !isset($nodes[$target])) {
            $errors[] = $id . ': bağlantı ucu bulunamadı';
            continue;
        }
        if (preg_match('/^[A-Za-z0-9_*#-]{1,32}$/D', $port) !== 1) {
            $errors[] = $id . ': çıkış portu geçersiz';
            continue;
        }
        $portKey = $source . ':' . $port;
        if (isset($outgoing[$portKey])) {
            $errors[] = $source . ' / ' . $port . ': yalnızca bir çıkış bağlanabilir';
            continue;
        }
        $edge = [
            'id' => $id, 'source' => $source, 'target' => $target,
            'sourcePort' => $port, 'targetPort' => 'in',
        ];
        $edges[] = $edge;
        $outgoing[$portKey] = $edge;
    }

    $audioInventory = array_fill_keys(array_map('strval', $inventory['audio'] ?? []), true);
    $extensions = array_fill_keys(array_map('strval', $inventory['extensions'] ?? []), true);
    $queues = array_fill_keys(array_map('strval', $inventory['queues'] ?? []), true);
    foreach ($nodes as $id => &$node) {
        $type = $node['type'];
        $config = &$node['config'];
        if (in_array($type, ['start', 'audio'], true) && !isset($outgoing[$id . ':out'])) {
            $errors[] = $id . ': çıkış bağlantısı gereklidir';
        }
        if (in_array($type, ['route', 'hangup'], true) && isset($outgoing[$id . ':out'])) {
            $errors[] = $id . ': terminal düğümden çıkış yapılamaz';
        }
        if ($type === 'audio') {
            $audio = trim((string) ($config['audioRef'] ?? ''));
            $config = ['audioRef' => $audio, 'interruptible' => !empty($config['interruptible'])];
            if ($audio === '' || preg_match('/^[A-Za-z0-9_.\/-]{1,512}$/D', $audio) !== 1) {
                $errors[] = $id . ': geçerli ses referansı gereklidir';
            } elseif (array_key_exists('audio', $inventory) && !isset($audioInventory[$audio])) {
                $errors[] = $id . ': ses kaydı bu firmada bulunamadı';
            }
        } elseif ($type === 'dtmf') {
            $prompt = trim((string) ($config['promptAudioRef'] ?? ''));
            $timeout = (int) ($config['timeoutSeconds'] ?? 5);
            $attempts = (int) ($config['maxAttempts'] ?? 1);
            $options = [];
            foreach ((array) ($config['options'] ?? []) as $option) {
                $digit = trim((string) (is_array($option) ? ($option['digit'] ?? '') : ''));
                if (preg_match('/^([0-9]{1,4}|[*#])$/D', $digit) !== 1 || isset($options[$digit])) {
                    $errors[] = $id . ': DTMF seçeneği geçersiz veya tekrarlı';
                    continue;
                }
                $options[$digit] = mb_substr(trim((string) ($option['label'] ?? '')), 0, 120);
                if (!isset($outgoing[$id . ':' . $digit])) {
                    $errors[] = $id . ': ' . $digit . ' seçeneğinin bağlantısı yok';
                }
            }
            if (!$options) {
                $errors[] = $id . ': en az bir DTMF seçeneği gereklidir';
            }
            if ($timeout < 1 || $timeout > 60 || $attempts < 1 || $attempts > 5) {
                $errors[] = $id . ': zaman aşımı veya deneme sayısı geçersiz';
            }
            if ($prompt !== '' && (preg_match('/^[A-Za-z0-9_.\/-]{1,512}$/D', $prompt) !== 1
                || (array_key_exists('audio', $inventory) && !isset($audioInventory[$prompt])))) {
                $errors[] = $id . ': menü ses kaydı bulunamadı';
            }
            $config = [
                'promptAudioRef' => $prompt, 'timeoutSeconds' => $timeout,
                'maxAttempts' => $attempts,
                'options' => array_map(
                    static fn(string $digit, string $label): array => ['digit' => $digit, 'label' => $label],
                    array_keys($options), array_values($options)
                ),
            ];
        } elseif ($type === 'route') {
            $targetType = (string) ($config['targetType'] ?? '');
            $targetRef = trim((string) ($config['targetRef'] ?? ''));
            $ring = (int) ($config['ringSeconds'] ?? 30);
            if (!in_array($targetType, ['extension', 'queue'], true)) {
                $errors[] = $id . ': hedef türü geçersiz';
            } elseif (preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $targetRef) !== 1) {
                $errors[] = $id . ': hedef referansı geçersiz';
            } elseif (($targetType === 'extension' && array_key_exists('extensions', $inventory)
                    && !isset($extensions[$targetRef]))
                || ($targetType === 'queue' && array_key_exists('queues', $inventory)
                    && !isset($queues[$targetRef]))) {
                $errors[] = $id . ': hedef bu firmada bulunamadı';
            }
            if ($ring < 5 || $ring > 300) {
                $errors[] = $id . ': çalma süresi 5-300 saniye olmalıdır';
            }
            $config = ['targetType' => $targetType, 'targetRef' => $targetRef, 'ringSeconds' => $ring];
        } else {
            $config = [];
        }
        unset($config);
    }
    unset($node);

    if (count($starts) === 1) {
        $seen = [];
        $queue = [$starts[0]];
        while ($queue) {
            $current = array_shift($queue);
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            foreach ($edges as $edge) {
                if ($edge['source'] === $current) {
                    $queue[] = $edge['target'];
                }
            }
        }
        foreach (array_keys($nodes) as $id) {
            if (!isset($seen[$id])) {
                $errors[] = $id . ': Başlangıç düğümünden erişilemiyor';
            }
        }
    }
    return [
        'ok' => !$errors,
        'errors' => array_values(array_unique($errors)),
        'warnings' => $warnings,
        'graph' => ['nodes' => array_values($nodes), 'edges' => $edges],
    ];
}

function visual_ivr_inventory(string $deptId): array
{
    $refs = static function (array $rows, string $field) use ($deptId): array {
        $values = [];
        foreach ($rows as $row) {
            if ((string) ($row['dept'] ?? '') === $deptId) {
                $value = trim((string) ($row[$field] ?? ''));
                if ($value !== '') {
                    $values[$value] = true;
                }
            }
        }
        return array_keys($values);
    };
    $audio = [];
    foreach (panel_sounds($deptId) as $sound) {
        $ref = is_array($sound)
            ? trim((string) ($sound['path'] ?? $sound['value'] ?? $sound['name'] ?? ''))
            : trim((string) $sound);
        if ($ref !== '') {
            $audio[$ref] = true;
        }
    }
    $httpEndpoints = [];
    $httpSecrets = [];
    $dbOperations = [];
    try {
        $endpointStatement = visual_ivr_pdo()->prepare(
            'SELECT endpoint_key,display_name,scheme,host,port,base_path,allow_private '
            . 'FROM ivr_http_endpoints WHERE dept_id=:dept AND enabled=TRUE ORDER BY display_name,endpoint_key'
        );
        $endpointStatement->execute(['dept' => $deptId]);
        foreach ($endpointStatement->fetchAll() ?: [] as $endpoint) {
            $candidate = [
                'key' => (string) $endpoint['endpoint_key'],
                'name' => (string) $endpoint['display_name'],
                'scheme' => (string) $endpoint['scheme'],
                'host' => (string) $endpoint['host'],
                'port' => (int) $endpoint['port'],
                'basePath' => (string) $endpoint['base_path'],
                'allowPrivate' => (bool) $endpoint['allow_private'],
            ];
            if (function_exists('visual_ivr_http_endpoint_is_safe')
                && !visual_ivr_http_endpoint_is_safe($candidate)) {
                continue;
            }
            $httpEndpoints[] = $candidate;
        }
        $secretStatement = visual_ivr_pdo()->prepare(
            'SELECT secret_key,display_name FROM ivr_http_secret_refs '
            . 'WHERE dept_id=:dept AND enabled=TRUE ORDER BY display_name,secret_key'
        );
        $secretStatement->execute(['dept' => $deptId]);
        foreach ($secretStatement->fetchAll() ?: [] as $secret) {
            $httpSecrets[] = [
                'key' => (string) $secret['secret_key'],
                'name' => (string) $secret['display_name'],
            ];
        }
        $dbStatement = visual_ivr_pdo()->prepare(
            'SELECT o.operation_id,o.operation_key,o.display_name,o.operation_kind,o.revision,'
            . 'c.connection_key,c.display_name AS connection_name '
            . 'FROM ivr_db_operations o JOIN ivr_db_connections c '
            . 'ON c.connection_id=o.connection_id AND c.dept_id=o.dept_id '
            . 'WHERE o.dept_id=:dept AND o.enabled=TRUE AND c.enabled=TRUE '
            . 'ORDER BY o.display_name,o.operation_key'
        );
        $dbStatement->execute(['dept' => $deptId]);
        $parameterStatement = visual_ivr_pdo()->prepare(
            'SELECT parameter_name,value_type,required FROM ivr_db_operation_parameters '
            . 'WHERE dept_id=:dept AND operation_id=:operation ORDER BY parameter_index'
        );
        $outputStatement = visual_ivr_pdo()->prepare(
            'SELECT field_name,value_type,required FROM ivr_db_operation_outputs '
            . 'WHERE dept_id=:dept AND operation_id=:operation ORDER BY output_index'
        );
        foreach ($dbStatement->fetchAll() ?: [] as $operation) {
            $parameterStatement->execute([
                'dept' => $deptId, 'operation' => $operation['operation_id'],
            ]);
            $outputStatement->execute([
                'dept' => $deptId, 'operation' => $operation['operation_id'],
            ]);
            $dbOperations[] = [
                'key' => (string) $operation['operation_key'],
                'name' => (string) $operation['display_name'],
                'kind' => (string) $operation['operation_kind'],
                'revision' => (int) $operation['revision'],
                'connectionKey' => (string) $operation['connection_key'],
                'connectionName' => (string) $operation['connection_name'],
                'parameters' => array_map(
                    static fn(array $row): array => [
                        'name' => (string) $row['parameter_name'],
                        'type' => (string) $row['value_type'],
                        'required' => (bool) $row['required'],
                    ],
                    $parameterStatement->fetchAll() ?: []
                ),
                'outputs' => array_map(
                    static fn(array $row): array => [
                        'field' => (string) $row['field_name'],
                        'type' => (string) $row['value_type'],
                        'required' => (bool) $row['required'],
                    ],
                    $outputStatement->fetchAll() ?: []
                ),
            ];
        }
    } catch (Throwable) {
        // Migrations 062/063 may not yet be installed during an in-place upgrade.
    }
    return [
        'extensions' => $refs(store_read('extensions'), 'exten'),
        'queues' => $refs(store_read('queues'), 'exten'),
        'audio' => array_keys($audio),
        'route_destinations' => function_exists('dest_catalog') ? dest_catalog($deptId) : [],
        'http_endpoints' => $httpEndpoints,
        'http_secret_refs' => $httpSecrets,
        'db_operations' => $dbOperations,
        'pbx_timezone' => (string) (getenv('ASTERA_PBX_TIMEZONE') ?: date_default_timezone_get()),
        'set_catalog' => [
            'channel_variables' => ['project_variables'],
            'global_variables' => [],
            'call' => ['callerid_num', 'callerid_name', 'callerid_dnid', 'ani', 'rdnis'],
            'data' => ['literal', 'concatenate', 'tolower', 'toupper', 'len'],
            'logical' => ['eq', 'ne'],
            'math' => ['add', 'sub', 'mul', 'div'],
            'other_system' => ['exten', 'context', 'uniqueid', 'linkedid', 'channel'],
            'speech' => [],
            'restrictions' => [
                'global_variables' => 'admin-only-disabled',
                'speech' => 'asr-not-configured',
            ],
        ],
    ];
}

function visual_ivr_save_version(string $deptId, int $projectId, array $graph, string $title = ''): array
{
    $validation = visual_ivr_validate_graph($graph, visual_ivr_inventory($deptId));
    if (!$validation['ok']) {
        throw new InvalidArgumentException(implode("\n", $validation['errors']));
    }
    $pdo = visual_ivr_pdo();
    $pdo->beginTransaction();
    try {
        $project = $pdo->prepare(
            'SELECT project_id FROM ivr_projects '
            . 'WHERE dept_id=:dept AND project_id=:project AND archived_at IS NULL FOR UPDATE'
        );
        $project->execute(['dept' => $deptId, 'project' => $projectId]);
        if (!$project->fetchColumn()) {
            throw new RuntimeException('Proje bulunamadı');
        }
        $numberStatement = $pdo->prepare(
            'SELECT COALESCE(max(version_number),0)+1 FROM ivr_versions '
            . 'WHERE dept_id=:dept AND project_id=:project'
        );
        $numberStatement->execute(['dept' => $deptId, 'project' => $projectId]);
        $versionNumber = (int) $numberStatement->fetchColumn();
        $versionStatement = $pdo->prepare(
            'INSERT INTO ivr_versions '
            . '(dept_id,project_id,version_number,title,created_by,based_on_version_id) '
            . 'VALUES (:dept,:project,:number,:title,:actor,'
            . '(SELECT version_id FROM ivr_versions WHERE dept_id=:base_dept AND project_id=:base_project '
            . 'ORDER BY version_number DESC LIMIT 1)) RETURNING version_id'
        );
        $versionStatement->execute([
            'dept' => $deptId, 'project' => $projectId, 'number' => $versionNumber,
            'title' => mb_substr(trim($title), 0, 160), 'actor' => visual_ivr_actor(),
            'base_dept' => $deptId, 'base_project' => $projectId,
        ]);
        $versionId = (int) $versionStatement->fetchColumn();
        $nodeInsert = $pdo->prepare(
            'INSERT INTO ivr_nodes '
            . '(dept_id,version_id,node_key,node_type,node_label,position_x,position_y) '
            . 'VALUES (:dept,:version,:key,:type,:label,:x,:y) RETURNING node_id'
        );
        $nodeIds = [];
        foreach ($validation['graph']['nodes'] as $node) {
            $nodeInsert->execute([
                'dept' => $deptId, 'version' => $versionId, 'key' => $node['id'],
                'type' => $node['type'], 'label' => $node['label'],
                'x' => $node['x'], 'y' => $node['y'],
            ]);
            $nodeId = (int) $nodeInsert->fetchColumn();
            $nodeIds[$node['id']] = $nodeId;
            $config = $node['config'];
            if ($node['type'] === 'audio') {
                $typed = $pdo->prepare(
                    'INSERT INTO ivr_node_audio '
                    . '(node_id,dept_id,version_id,audio_ref,interruptible) '
                    . 'VALUES (:node,:dept,:version,:audio,:interruptible)'
                );
                $typed->execute([
                    'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                    'audio' => $config['audioRef'], 'interruptible' => $config['interruptible'],
                ]);
            } elseif ($node['type'] === 'dtmf') {
                $typed = $pdo->prepare(
                    'INSERT INTO ivr_node_dtmf_menus '
                    . '(node_id,dept_id,version_id,prompt_audio_ref,timeout_seconds,max_attempts) '
                    . 'VALUES (:node,:dept,:version,:prompt,:timeout,:attempts)'
                );
                $typed->execute([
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
            } elseif ($node['type'] === 'route') {
                $typed = $pdo->prepare(
                    'INSERT INTO ivr_node_routes '
                    . '(node_id,dept_id,version_id,target_type,target_ref,ring_seconds) '
                    . 'VALUES (:node,:dept,:version,:type,:ref,:ring)'
                );
                $typed->execute([
                    'node' => $nodeId, 'dept' => $deptId, 'version' => $versionId,
                    'type' => $config['targetType'], 'ref' => $config['targetRef'],
                    'ring' => $config['ringSeconds'],
                ]);
            }
        }
        $edgeInsert = $pdo->prepare(
            'INSERT INTO ivr_edges '
            . '(dept_id,version_id,edge_key,source_node_id,target_node_id,source_port,target_port) '
            . 'VALUES (:dept,:version,:key,:source,:target,:source_port,:target_port)'
        );
        foreach ($validation['graph']['edges'] as $edge) {
            $edgeInsert->execute([
                'dept' => $deptId, 'version' => $versionId, 'key' => $edge['id'],
                'source' => $nodeIds[$edge['source']], 'target' => $nodeIds[$edge['target']],
                'source_port' => $edge['sourcePort'], 'target_port' => 'in',
            ]);
        }
        $updateProject = $pdo->prepare(
            'UPDATE ivr_projects SET updated_at=now(),updated_by=:actor '
            . 'WHERE dept_id=:dept AND project_id=:project'
        );
        $updateProject->execute([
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

function visual_ivr_load_version(string $deptId, int $projectId, ?int $versionId = null): array
{
    $pdo = visual_ivr_pdo();
    $versionSql = 'SELECT v.version_id,v.version_number,v.version_status,v.title,v.created_at,p.project_name '
        . 'FROM ivr_versions v JOIN ivr_projects p '
        . 'ON p.project_id=v.project_id AND p.dept_id=v.dept_id '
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
    $nodesStatement = $pdo->prepare(
        'SELECT n.node_id,n.node_key,n.node_type,n.node_label,n.position_x,n.position_y,'
        . 'a.audio_ref,a.interruptible,m.prompt_audio_ref,m.timeout_seconds,m.max_attempts,'
        . 'r.target_type,r.target_ref,r.ring_seconds '
        . 'FROM ivr_nodes n '
        . 'LEFT JOIN ivr_node_audio a ON a.version_id=n.version_id AND a.node_id=n.node_id '
        . 'LEFT JOIN ivr_node_dtmf_menus m ON m.version_id=n.version_id AND m.node_id=n.node_id '
        . 'LEFT JOIN ivr_node_routes r ON r.version_id=n.version_id AND r.node_id=n.node_id '
        . 'WHERE n.dept_id=:dept AND n.version_id=:version ORDER BY n.node_id'
    );
    $nodesStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    $nodeRows = $nodesStatement->fetchAll() ?: [];
    $optionsStatement = $pdo->prepare(
        'SELECT node_id,digit,option_label FROM ivr_node_dtmf_options '
        . 'WHERE dept_id=:dept AND version_id=:version ORDER BY option_id'
    );
    $optionsStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    $options = [];
    foreach ($optionsStatement->fetchAll() ?: [] as $option) {
        $options[(int) $option['node_id']][] = [
            'digit' => (string) $option['digit'], 'label' => (string) $option['option_label'],
        ];
    }
    $nodes = [];
    $keys = [];
    foreach ($nodeRows as $row) {
        $nodeId = (int) $row['node_id'];
        $type = (string) $row['node_type'];
        $config = match ($type) {
            'audio' => [
                'audioRef' => (string) $row['audio_ref'],
                'interruptible' => (bool) $row['interruptible'],
            ],
            'dtmf' => [
                'promptAudioRef' => (string) $row['prompt_audio_ref'],
                'timeoutSeconds' => (int) $row['timeout_seconds'],
                'maxAttempts' => (int) $row['max_attempts'],
                'options' => $options[$nodeId] ?? [],
            ],
            'route' => [
                'targetType' => (string) $row['target_type'],
                'targetRef' => (string) $row['target_ref'],
                'ringSeconds' => (int) $row['ring_seconds'],
            ],
            default => [],
        };
        $keys[$nodeId] = (string) $row['node_key'];
        $nodes[] = [
            'id' => (string) $row['node_key'], 'type' => $type,
            'label' => (string) $row['node_label'], 'x' => (float) $row['position_x'],
            'y' => (float) $row['position_y'], 'config' => $config,
        ];
    }
    $edgesStatement = $pdo->prepare(
        'SELECT edge_key,source_node_id,target_node_id,source_port,target_port '
        . 'FROM ivr_edges WHERE dept_id=:dept AND version_id=:version ORDER BY edge_id'
    );
    $edgesStatement->execute(['dept' => $deptId, 'version' => $version['version_id']]);
    $edges = [];
    foreach ($edgesStatement->fetchAll() ?: [] as $row) {
        $edges[] = [
            'id' => (string) $row['edge_key'],
            'source' => $keys[(int) $row['source_node_id']],
            'target' => $keys[(int) $row['target_node_id']],
            'sourcePort' => (string) $row['source_port'],
            'targetPort' => (string) $row['target_port'],
        ];
    }
    return ['version' => $version, 'graph' => ['nodes' => $nodes, 'edges' => $edges]];
}

function visual_ivr_versions(string $deptId, int $projectId): array
{
    $statement = visual_ivr_pdo()->prepare(
        'SELECT v.version_id,v.version_number,v.title,v.created_at,v.created_by '
        . 'FROM ivr_versions v JOIN ivr_projects p '
        . 'ON p.project_id=v.project_id AND p.dept_id=v.dept_id '
        . 'WHERE v.dept_id=:dept AND v.project_id=:project AND p.archived_at IS NULL '
        . 'ORDER BY v.version_number DESC'
    );
    $statement->execute(['dept' => $deptId, 'project' => $projectId]);
    return $statement->fetchAll() ?: [];
}

function visual_ivr_compile(array $graph, string $deptId, int $projectId, int $versionNumber, int $asterisk): array
{
    if (!in_array($asterisk, [13, 22], true)) {
        throw new InvalidArgumentException('Asterisk sürümü 13 veya 22 olmalıdır');
    }
    $validation = visual_ivr_validate_graph($graph);
    if (!$validation['ok']) {
        throw new InvalidArgumentException(implode("\n", $validation['errors']));
    }
    $safeDept = trim((string) preg_replace('/[^a-z0-9-]/', '-', strtolower($deptId)), '-');
    $prefix = 'astera-ivr-' . ($safeDept ?: 'tenant') . '-p' . $projectId . '-v' . $versionNumber;
    $nodes = [];
    foreach ($validation['graph']['nodes'] as $node) {
        $nodes[$node['id']] = $node;
    }
    $targets = [];
    foreach ($validation['graph']['edges'] as $edge) {
        $targets[$edge['source']][$edge['sourcePort']] = $edge['target'];
    }
    $start = current(array_filter($nodes, static fn(array $node): bool => $node['type'] === 'start'));
    $capabilities = [
        'version' => $asterisk,
        'pjsip_dial' => true,
        'queue' => true,
        'background' => true,
        'wait_exten' => true,
    ];
    $lines = [
        '; Astera Visual IVR önizlemesi - Asterisk ' . $asterisk,
        '; Yalnızca önizleme: üretime yayınlanmaz.',
        '[' . $prefix . ']',
        'exten => s,1,NoOp(Astera Visual IVR)',
        ' same => n,Goto(' . $prefix . '-' . $start['id'] . ',s,1)',
        '',
    ];
    foreach ($nodes as $id => $node) {
        $context = $prefix . '-' . $id;
        $lines[] = '[' . $context . ']';
        $lines[] = 'exten => s,1,NoOp(Astera node ' . $id . ')';
        $next = static fn(string $port = 'out'): string => $prefix . '-' . ($targets[$id][$port] ?? '');
        if ($node['type'] === 'start') {
            $lines[] = ' same => n,Goto(' . $next() . ',s,1)';
        } elseif ($node['type'] === 'audio') {
            $application = $node['config']['interruptible'] ? 'Background' : 'Playback';
            $lines[] = ' same => n,' . $application . '(' . $node['config']['audioRef'] . ')';
            $lines[] = ' same => n,Goto(' . $next() . ',s,1)';
        } elseif ($node['type'] === 'dtmf') {
            $prompt = $node['config']['promptAudioRef'] !== '' ? $node['config']['promptAudioRef'] : 'silence/1';
            $lines[] = ' same => n,Set(TIMEOUT(response)=' . $node['config']['timeoutSeconds'] . ')';
            $lines[] = ' same => n,Background(' . $prompt . ')';
            $lines[] = ' same => n,WaitExten(' . $node['config']['timeoutSeconds'] . ')';
            $lines[] = 'exten => t,1,Hangup()';
            $lines[] = 'exten => i,1,Hangup()';
            foreach ($node['config']['options'] as $option) {
                $lines[] = 'exten => ' . $option['digit'] . ',1,Goto('
                    . $next($option['digit']) . ',s,1)';
            }
        } elseif ($node['type'] === 'route') {
            if ($node['config']['targetType'] === 'extension') {
                $lines[] = ' same => n,Dial(PJSIP/' . $node['config']['targetRef'] . ','
                    . $node['config']['ringSeconds'] . ')';
            } else {
                $lines[] = ' same => n,Queue(' . $node['config']['targetRef'] . ')';
            }
            $lines[] = ' same => n,Hangup()';
        } else {
            $lines[] = ' same => n,Hangup()';
        }
        $lines[] = '';
    }
    return [
        'target' => 'asterisk-' . $asterisk,
        'entry_context' => $prefix,
        'capabilities' => $capabilities,
        'ir' => [
            'schema' => 'astera.visual-ivr.ir.v1',
            'entry' => $start['id'],
            'nodes' => array_values($nodes),
            'transitions' => $validation['graph']['edges'],
        ],
        'dialplan' => implode("\n", $lines),
    ];
}
