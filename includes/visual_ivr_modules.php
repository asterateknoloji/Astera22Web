<?php
declare(strict_types=1);

function visual_ivr_catalog_rows(string $deptId, string $store, array $fields): array
{
    $rows = [];
    foreach (store_read($store) as $row) {
        if (!is_array($row) || (string) ($row['dept'] ?? '') !== $deptId) {
            continue;
        }
        $item = ['id' => (string) ($row['id'] ?? $row['exten'] ?? '')];
        foreach ($fields as $field) {
            if (array_key_exists($field, $row) && is_scalar($row[$field])) {
                $item[$field] = $row[$field];
            }
        }
        if ($item['id'] !== '') {
            $rows[] = $item;
        }
    }
    return $rows;
}

/**
 * Read-only, secret-free projection of the normalized PBX model.
 */
function visual_ivr_config_catalog(string $deptId): array
{
    $destinations = dest_catalog($deptId);
    $revisionRows = visual_ivr_pdo()->prepare(
        'SELECT count(*)::integer AS entity_count,max(updated_at)::text AS updated_at '
        . 'FROM pbx_config_entities WHERE dept_id=:dept'
    );
    $revisionRows->execute(['dept' => $deptId]);
    $revision = $revisionRows->fetch() ?: ['entity_count' => 0, 'updated_at' => null];

    $contexts = [];
    $statement = visual_ivr_pdo()->prepare(
        'SELECT context_id,context_name,description,updated_at '
        . 'FROM pbx_custom_contexts WHERE dept_id=:dept ORDER BY context_name'
    );
    $statement->execute(['dept' => $deptId]);
    foreach ($statement->fetchAll() ?: [] as $row) {
        $contexts[] = [
            'id' => (string) $row['context_id'],
            'name' => (string) $row['context_name'],
            'description' => (string) $row['description'],
            'enabled' => true,
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    $trunks = visual_ivr_catalog_rows($deptId, 'trunks', ['name', 'type', 'host', 'port', 'enabled']);
    foreach ($trunks as &$trunk) {
        unset($trunk['username'], $trunk['password'], $trunk['secret'], $trunk['auth']);
    }
    unset($trunk);

    return [
        'revision' => [
            'entity_count' => (int) ($revision['entity_count'] ?? 0),
            'updated_at' => $revision['updated_at'] ?: null,
            'token' => hash('sha256', $deptId . '|' . ($revision['entity_count'] ?? 0)
                . '|' . ($revision['updated_at'] ?? '')),
            'source' => 'normalized-pbx-model',
            'status' => 'current',
        ],
        'extensions' => visual_ivr_catalog_rows(
            $deptId,
            'extensions',
            ['exten', 'name', 'technology', 'enabled']
        ),
        'queues' => visual_ivr_catalog_rows($deptId, 'queues', ['exten', 'name', 'strategy', 'enabled']),
        'recordings' => array_map(
            static fn(string $ref): array => ['id' => $ref, 'name' => $ref],
            panel_sounds($deptId)
        ),
        'trunks' => $trunks,
        'ring_groups' => visual_ivr_catalog_rows(
            $deptId,
            'ringgroups',
            ['exten', 'name', 'strategy', 'enabled']
        ),
        'time_conditions' => visual_ivr_catalog_rows(
            $deptId,
            'timeconditions',
            ['name', 'true_type', 'false_type', 'enabled']
        ),
        'inbound_routes' => visual_ivr_catalog_rows(
            $deptId,
            'inbound',
            ['name', 'did', 'caller_id', 'dest_type', 'dest']
        ),
        'route_destinations' => $destinations,
        'generated_contexts' => $contexts,
        'allowed_system_contexts' => [
            ['id' => ctx($deptId, 'int'), 'name' => 'Tenant internal'],
            ['id' => ctx($deptId, 'out'), 'name' => 'Tenant outbound'],
        ],
        'allowed_apps' => ['Playback', 'Background', 'Read', 'Set', 'Goto', 'Gosub', 'Return', 'Dial', 'Queue', 'Hangup'],
    ];
}

function visual_ivr_integration_catalog(string $deptId): array
{
    $endpoints = [];
    $statement = visual_ivr_pdo()->prepare(
        'SELECT e.endpoint_id,e.endpoint_key,e.display_name,e.scheme,e.host,e.port,e.base_path,e.enabled,'
        . 'count(o.node_id)::integer AS operation_count '
        . 'FROM ivr_http_endpoints e LEFT JOIN ivr_node_http_operations o '
        . 'ON o.endpoint_id=e.endpoint_id AND o.dept_id=e.dept_id '
        . 'WHERE e.dept_id=:dept GROUP BY e.endpoint_id ORDER BY e.display_name,e.endpoint_key'
    );
    $statement->execute(['dept' => $deptId]);
    foreach ($statement->fetchAll() ?: [] as $row) {
        $endpoints[] = [
            'key' => (string) $row['endpoint_key'],
            'name' => (string) $row['display_name'],
            'url' => (string) $row['scheme'] . '://' . (string) $row['host'] . ':'
                . (int) $row['port'] . (string) $row['base_path'],
            'enabled' => (bool) $row['enabled'],
            'operation_count' => (int) $row['operation_count'],
        ];
    }
    $runtimePath = (string) (getenv('ASTERA_IVR_HTTP_AGI_PATH')
        ?: '/var/lib/asterisk/agi-bin/astera_http_operation.php');
    return [
        'endpoints' => $endpoints,
        'secrets' => array_map(
            static fn(array $row): array => [
                'key' => (string) $row['secret_key'],
                'name' => (string) $row['display_name'],
                'reference_only' => true,
                'enabled' => (bool) $row['enabled'],
            ],
            (static function () use ($deptId): array {
                $query = visual_ivr_pdo()->prepare(
                    'SELECT secret_key,display_name,enabled FROM ivr_http_secret_refs '
                    . 'WHERE dept_id=:dept ORDER BY display_name,secret_key'
                );
                $query->execute(['dept' => $deptId]);
                return $query->fetchAll() ?: [];
            })()
        ),
        'runtime' => [
            'configured' => getenv('ASTERA_IVR_HTTP_RUNTIME_ENABLED') === '1',
            'available' => is_file($runtimePath) && (PHP_OS_FAMILY === 'Windows' || is_executable($runtimePath)),
            'mode' => 'server-side-agi',
        ],
    ];
}
