<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/callcenter.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function desktop_agent_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function desktop_agent_input(): array
{
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        $decoded = json_decode((string) file_get_contents('php://input'), true);
        return is_array($decoded) ? $decoded : [];
    }
    return $_POST;
}

function desktop_agent_bearer(): string
{
    $header = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if (!preg_match('/^Bearer\s+([A-Za-z0-9_-]{43,128})$/i', $header, $match)) {
        return '';
    }
    return (string) $match[1];
}

function desktop_agent_identity(): array
{
    $token = desktop_agent_bearer();
    if ($token === '') {
        desktop_agent_json(['ok' => false, 'error' => 'Agent oturumu gerekli'], 401);
    }
    $rows = callcenter_rows(
        'SELECT t.token_id,t.dept_id,t.agent_id,t.session_id,t.device_id,'
        . 'a.username,a.display_name,a.extension '
        . 'FROM callcenter_agent_desktop_tokens t '
        . 'JOIN callcenter_agents a ON a.dept_id=t.dept_id AND a.agent_id=t.agent_id '
        . 'WHERE t.token_hash=:token AND t.revoked_at IS NULL AND t.expires_at>now() '
        . "AND a.status='active' LIMIT 1",
        ['token' => hash('sha256', $token)]
    );
    $identity = $rows[0] ?? null;
    if (!$identity) {
        desktop_agent_json(['ok' => false, 'error' => 'Agent oturumunun süresi doldu'], 401);
    }
    callcenter_execute(
        'UPDATE callcenter_agent_desktop_tokens SET last_used_at=now(),updated_at=now() '
        . "WHERE token_id=:token_id AND dept_id=:dept "
        . "AND last_used_at < now()-interval '1 minute'",
        ['token_id' => (int) $identity['token_id'], 'dept' => (string) $identity['dept_id']]
    );
    return $identity;
}

function desktop_agent_extension_payload(array $extension): array
{
    return [
        'id' => (string) ($extension['id'] ?? ''),
        'dept_id' => (string) ($extension['dept'] ?? ''),
        'extension' => (string) ($extension['exten'] ?? ''),
        'name' => (string) ($extension['name'] ?? $extension['exten'] ?? ''),
        'sip_username' => sip_user($extension),
        'auth_username' => auth_user($extension),
        'sip_password' => (string) ($extension['password'] ?? ''),
        'server' => (string) ($_SERVER['SERVER_ADDR'] ?? PBX_HOST),
        'port' => 5060,
        'transport' => 'udp',
        'registration_interval' => 300,
        'mask_incoming_number' => !empty($extension['mask_incoming_number']),
        'mask_outgoing_number' => !empty($extension['mask_outgoing_number']),
        'show_short_numbers' => !array_key_exists('show_short_numbers', $extension)
            || !empty($extension['show_short_numbers']),
    ];
}

$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'snapshot'));
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    if ($action === 'departments' && $method === 'GET') {
        $counts = callcenter_rows(
            "SELECT dept_id,count(*)::integer AS agent_count FROM callcenter_agents "
            . "WHERE status='active' GROUP BY dept_id"
        );
        $countByDept = array_column($counts, 'agent_count', 'dept_id');
        $items = [];
        foreach (departments() as $department) {
            $deptId = (string) ($department['id'] ?? '');
            if ($deptId === '' || (int) ($countByDept[$deptId] ?? 0) < 1) {
                continue;
            }
            $items[] = [
                'id' => $deptId,
                'name' => (string) ($department['name'] ?? $deptId),
            ];
        }
        desktop_agent_json(['ok' => true, 'data' => ['departments' => $items]]);
    }

    if ($action === 'agents' && $method === 'GET') {
        $deptId = trim((string) ($_GET['dept_id'] ?? ''));
        if ($deptId === '') {
            desktop_agent_json(['ok' => false, 'error' => 'Firma seçin'], 422);
        }
        $agents = callcenter_rows(
            'SELECT username,display_name,extension FROM callcenter_agents '
            . "WHERE dept_id=:dept AND status='active' ORDER BY display_name,username",
            ['dept' => $deptId]
        );
        desktop_agent_json(['ok' => true, 'data' => ['agents' => $agents]]);
    }

    if ($action === 'login' && $method === 'POST') {
        $input = desktop_agent_input();
        $deptId = trim((string) ($input['dept_id'] ?? ''));
        $username = trim((string) ($input['username'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        $deviceId = trim((string) ($input['device_id'] ?? ''));
        if ($deptId === '' || $username === '' || $password === '' || $deviceId === '') {
            desktop_agent_json(['ok' => false, 'error' => 'Firma, Agent, şifre ve cihaz bilgisi gerekli'], 422);
        }
        if (strlen($deviceId) > 160) {
            desktop_agent_json(['ok' => false, 'error' => 'Cihaz bilgisi geçersiz'], 422);
        }
        $agent = callcenter_agent_authenticate($deptId, $username, $password);
        if (!$agent || !callcenter_agent_queues($deptId, (int) $agent['agent_id'])) {
            usleep(350000);
            desktop_agent_json(['ok' => false, 'error' => 'Giriş bilgileri geçersiz veya aktif kuyruk ataması yok'], 401);
        }
        $extension = find_ext($deptId, (string) $agent['extension']);
        if (!$extension || strtolower((string) ($extension['technology'] ?? 'pjsip')) !== 'pjsip') {
            desktop_agent_json(['ok' => false, 'error' => 'Agent dahilisi PJSIP abonesi değil'], 409);
        }
        if ((string) ($extension['password'] ?? '') === '') {
            desktop_agent_json(['ok' => false, 'error' => 'Dahili SIP parolası tanımlı değil'], 409);
        }

        $sessionId = callcenter_start_session($deptId, (int) $agent['agent_id'], 'softphone');
        $plainToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $tokenHash = hash('sha256', $plainToken);
        try {
            callcenter_execute_batch([
                [
                    'UPDATE callcenter_agent_desktop_tokens SET revoked_at=now(),updated_at=now() '
                    . 'WHERE dept_id=:dept AND agent_id=:agent AND device_id=:device '
                    . 'AND revoked_at IS NULL',
                    ['dept' => $deptId, 'agent' => (int) $agent['agent_id'], 'device' => $deviceId],
                ],
                [
                    'INSERT INTO callcenter_agent_desktop_tokens '
                    . '(dept_id,agent_id,session_id,token_hash,device_id,expires_at) '
                    . "VALUES (:dept,:agent,:session,:token,:device,now()+interval '12 hours')",
                    [
                        'dept' => $deptId,
                        'agent' => (int) $agent['agent_id'],
                        'session' => $sessionId,
                        'token' => $tokenHash,
                        'device' => $deviceId,
                    ],
                ],
            ]);
        } catch (Throwable $error) {
            callcenter_end_session($deptId, (int) $agent['agent_id'], $sessionId);
            throw $error;
        }
        $identity = $agent;
        $identity['phone_mode'] = 'softphone';
        $snapshot = callcenter_agent_snapshot($identity);
        desktop_agent_json([
            'ok' => true,
            'data' => [
                'token' => $plainToken,
                'expires_in' => 43200,
                'agent' => [
                    'agent_id' => (int) $agent['agent_id'],
                    'dept_id' => $deptId,
                    'username' => (string) $agent['username'],
                    'display_name' => (string) $agent['display_name'],
                    'extension' => (string) $agent['extension'],
                ],
                'sip' => desktop_agent_extension_payload($extension),
                'snapshot' => $snapshot,
            ],
        ]);
    }

    $identity = desktop_agent_identity();
    $agent = [
        'agent_id' => (int) $identity['agent_id'],
        'dept_id' => (string) $identity['dept_id'],
        'username' => (string) $identity['username'],
        'display_name' => (string) $identity['display_name'],
        'extension' => (string) $identity['extension'],
        'phone_mode' => 'softphone',
    ];

    if ($action === 'snapshot' && $method === 'GET') {
        desktop_agent_json(['ok' => true, 'data' => callcenter_agent_snapshot($agent)]);
    }
    if ($action === 'start_break' && $method === 'POST') {
        $input = desktop_agent_input();
        callcenter_start_break(
            (string) $identity['dept_id'],
            (int) $identity['agent_id'],
            (int) $identity['session_id'],
            (int) ($input['break_type_id'] ?? 0)
        );
        desktop_agent_json(['ok' => true, 'data' => callcenter_agent_snapshot($agent)]);
    }
    if ($action === 'end_break' && $method === 'POST') {
        callcenter_end_break((string) $identity['dept_id'], (int) $identity['agent_id']);
        desktop_agent_json(['ok' => true, 'data' => callcenter_agent_snapshot($agent)]);
    }
    if ($action === 'logout' && $method === 'POST') {
        callcenter_end_session(
            (string) $identity['dept_id'],
            (int) $identity['agent_id'],
            (int) $identity['session_id']
        );
        callcenter_execute(
            'UPDATE callcenter_agent_desktop_tokens SET revoked_at=now(),updated_at=now() '
            . 'WHERE token_id=:token_id AND dept_id=:dept',
            ['token_id' => (int) $identity['token_id'], 'dept' => (string) $identity['dept_id']]
        );
        desktop_agent_json(['ok' => true, 'data' => ['logged_out' => true]]);
    }

    desktop_agent_json(['ok' => false, 'error' => 'Bilinmeyen işlem'], 404);
} catch (Throwable $error) {
    error_log('Agent desktop API error: ' . $error->getMessage());
    $status = $error instanceof InvalidArgumentException ? 422 : 409;
    $message = $error instanceof PDOException
        ? 'Veritabanı işlemi tamamlanamadı'
        : $error->getMessage();
    desktop_agent_json(['ok' => false, 'error' => $message], $status);
}
