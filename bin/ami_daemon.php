#!/usr/bin/env php
<?php
declare(strict_types=1);

// Astera AMI servisi (astera-ami.service): santrale tek kalıcı AMI oturumu açar,
// çağrı/dahili/kuyruk/agent eventlerini dinleyerek canlı durumu bellekte tutar ve
// panele yerel soket (varsayılan /run/astera-ami/ami.sock) üzerinden sunar.
//
// Yerel API (satır başına bir JSON istek, aynı sırada olmak zorunda olmayan JSON yanıt):
//   {"id":0,"op":"snapshot","views":["queues","channels"]}  -> önbellekteki canlı görünümler
//   {"id":1,"op":"state"}                                    -> cihaz/dahili/agent durumları
//   {"id":2,"op":"action","fields":{"Action":"QueuePause",...},"ttl":0,"timeout":10}
//   {"id":3,"op":"stats"}
// Görünümler event geldiğinde "kirli" işaretlenir ve yalnızca talep varken, en sık
// min_interval aralığıyla aynı AMI oturumu üzerinden yeniden okunur.

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/ami_client.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class AsteraAmiDaemon
{
    private const MAX_CLIENTS = 512;
    private const MAX_REQUEST_BYTES = 1048576;
    private const PING_SECONDS = 15.0;
    private const IDLE_SECONDS = 45.0;
    private const BACKOFF_CAP = 60.0;
    private const AUTH_FAILURE_DELAY = 30.0;
    private const SNAPSHOT_WAIT = 5.0;
    private const DEMAND_WINDOW = 15.0;
    private const EVENT_CLASSES = 'call,agent,system';

    /** @var resource */
    private $server;
    /** @var resource|null */
    private $ami = null;
    private string $amiIn = '';
    private string $amiOut = '';
    private float $amiLastRead = 0.0;
    private float $amiLastPing = 0.0;
    private ?float $connectedAt = null;
    private float $retryAt = 0.0;
    private int $failures = 0;
    private int $sequence = 0;
    private array $clients = [];
    private array $clientByStream = [];
    private int $clientSequence = 0;
    private array $pending = [];
    private array $actionCache = [];
    private array $actionInflight = [];
    private array $views = [];
    private array $snapshotWaiters = [];
    private array $devices = [];
    private array $extensions = [];
    private array $agents = [];
    private array $memberEvents = [];
    private array $stats;
    public bool $running = true;

    public function __construct(private readonly string $endpoint)
    {
        $this->stats = [
            'started_at' => date(DATE_ATOM), 'ami_logins' => 0, 'ami_disconnects' => 0,
            'events' => 0, 'requests' => 0, 'snapshots' => 0, 'view_refreshes' => 0,
            'cache_hits' => 0, 'coalesced' => 0, 'actions_sent' => 0, 'timeouts' => 0,
        ];
        $definitions = [
            'queues' => [10.0, 1.0, [
                'queuememberstatus', 'queuememberpause', 'queuememberadded', 'queuememberremoved',
                'queuememberpenalty', 'queuememberringinuse', 'queuecallerjoin', 'queuecallerleave',
                'queuecallerabandon', 'agentcalled', 'agentconnect', 'agentcomplete', 'agentringnoanswer',
                'agentdump', 'agentlogin', 'agentlogoff',
            ]],
            'channels' => [5.0, 1.0, $channelEvents = [
                'newchannel', 'hangup', 'newstate', 'newcallerid', 'newconnectedline', 'bridgeenter',
                'bridgeleave', 'dialbegin', 'dialend', 'hold', 'unhold', 'rename', 'attendedtransfer',
                'blindtransfer', 'agentconnect', 'queuecallerjoin', 'queuecallerleave',
            ]],
            'channels_concise' => [5.0, 1.0, $channelEvents],
            'endpoints' => [15.0, 2.0, ['contactstatus', 'peerstatus', 'devicestatechange']],
        ];
        foreach (ami_view_actions() as $name => $fields) {
            [$maxAge, $minInterval, $triggers] = $definitions[$name];
            $this->views[$name] = [
                'fields' => $fields, 'max_age' => $maxAge, 'min_interval' => $minInterval,
                'triggers' => array_fill_keys($triggers, true), 'events' => [], 'output' => '',
                'ok' => false, 'updated_at' => 0.0, 'dirty' => true, 'redirty' => false,
                'refreshing' => null, 'refresh_started' => 0.0, 'requested_at' => 0.0,
            ];
        }
    }

    private function log(string $message): void
    {
        fwrite(STDOUT, date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL);
    }

    public function listen(): bool
    {
        if (str_starts_with($this->endpoint, 'tcp://')) {
            $host = (string) parse_url($this->endpoint, PHP_URL_HOST);
            if (!in_array($host, ['127.0.0.1', 'localhost', '[::1]', '::1'], true)) {
                $this->log('Yerel API yalnızca loopback adresinde dinleyebilir: ' . $this->endpoint);
                return false;
            }
            $server = @stream_socket_server($this->endpoint, $errorNumber, $errorMessage);
        } else {
            if (file_exists($this->endpoint)) {
                @unlink($this->endpoint);
            }
            $previousUmask = umask(0117);
            $server = @stream_socket_server('unix://' . $this->endpoint, $errorNumber, $errorMessage);
            umask($previousUmask);
            if (is_resource($server)) {
                @chmod($this->endpoint, 0660);
            }
        }
        if (!is_resource($server)) {
            $this->log('Yerel API açılamadı (' . $this->endpoint . '): ' . $errorMessage);
            return false;
        }
        stream_set_blocking($server, false);
        $this->server = $server;
        $this->log('Astera AMI servisi başladı, yerel API: ' . $this->endpoint);
        return true;
    }

    public function run(): void
    {
        while ($this->running) {
            if (!is_resource($this->ami) && microtime(true) >= $this->retryAt) {
                $this->connect();
            }
            $this->poll();
            $this->tick();
        }
        $this->disconnect('servis durduruldu', false);
        fclose($this->server);
        if (!str_starts_with($this->endpoint, 'tcp://')) {
            @unlink($this->endpoint);
        }
    }

    private function scheduleReconnect(float $minimum = 0.0): void
    {
        $this->failures++;
        $delay = min(self::BACKOFF_CAP, 2 ** min(6, $this->failures - 1));
        $delay *= 0.8 + (mt_rand(0, 400) / 1000);
        $delay = max($minimum, $delay);
        $this->retryAt = microtime(true) + $delay;
        $this->log(sprintf('AMI yeniden bağlantı %.1f sn sonra (deneme %d)', $delay, $this->failures));
    }

    private function connect(): void
    {
        $socket = @fsockopen(PBX_HOST, AMI_PORT, $errorNumber, $errorMessage, 3.0);
        if (!is_resource($socket)) {
            $this->log('AMI bağlantısı kurulamadı: ' . $errorMessage);
            $this->scheduleReconnect();
            return;
        }
        stream_set_timeout($socket, 5);
        fgets($socket);
        fwrite($socket, "Action: Login\r\nUsername: " . ami_clean_value(AMI_USER)
            . "\r\nSecret: " . ami_clean_value(AMI_SECRET)
            . "\r\nEvents: " . self::EVENT_CLASSES . "\r\nActionID: astera-login\r\n\r\n");
        $login = null;
        $buffer = '';
        $deadline = microtime(true) + 5.0;
        while ($login === null && microtime(true) < $deadline && !feof($socket)) {
            $line = fgets($socket);
            if ($line === false) {
                break;
            }
            if (rtrim($line, "\r\n") !== '') {
                $buffer .= $line;
                continue;
            }
            $message = ami_parse_message($buffer);
            $buffer = '';
            if (isset($message['response'])) {
                $login = $message;
            }
        }
        if (strtolower((string) ($login['response'] ?? '')) !== 'success') {
            fclose($socket);
            $this->log('AMI kimlik doğrulaması başarısız veya yanıt yok');
            $this->scheduleReconnect(self::AUTH_FAILURE_DELAY);
            return;
        }
        stream_set_blocking($socket, false);
        $this->ami = $socket;
        $this->amiIn = '';
        $this->amiOut = '';
        $this->amiLastRead = microtime(true);
        $this->amiLastPing = $this->amiLastRead;
        $this->connectedAt = $this->amiLastRead;
        $this->failures = 0;
        $this->stats['ami_logins']++;
        $this->log('AMI oturumu açıldı: ' . PBX_HOST . ':' . AMI_PORT . ' (' . AMI_USER . ')');
        $this->resync();
    }

    private function resync(): void
    {
        $this->sendInternal(['Action' => 'DeviceStateList'], 'devices');
        $this->sendInternal(['Action' => 'ExtensionStateList'], 'extensions');
        $this->sendInternal(['Action' => 'Agents'], 'agents');
        foreach (array_keys($this->views) as $name) {
            $this->views[$name]['dirty'] = true;
            $this->refreshView($name);
        }
    }

    private function disconnect(string $reason, bool $reconnect = true): void
    {
        if (is_resource($this->ami)) {
            @fwrite($this->ami, "Action: Logoff\r\nActionID: astera-logoff\r\n\r\n");
            fclose($this->ami);
            $this->stats['ami_disconnects']++;
            $this->log('AMI oturumu kapandı: ' . $reason);
        }
        $this->ami = null;
        $this->amiIn = '';
        $this->amiOut = '';
        $this->connectedAt = null;
        $this->actionCache = [];
        foreach (array_keys($this->pending) as $actionId) {
            $this->finishPending((string) $actionId, 'AMI bağlantısı koptu');
        }
        foreach (array_keys($this->views) as $name) {
            $this->views[$name]['refreshing'] = null;
            $this->views[$name]['dirty'] = true;
        }
        $this->flushSnapshotWaiters(true);
        if ($reconnect) {
            $this->scheduleReconnect();
        }
    }

    private function nextActionId(string $prefix): string
    {
        return 'astera-' . $prefix . '-' . (++$this->sequence);
    }

    private function sendInternal(array $fields, string $target): void
    {
        $actionId = $this->nextActionId('state');
        $this->pending[$actionId] = [
            'type' => 'state', 'target' => $target, 'deadline' => microtime(true) + 15.0,
            'result' => ['response' => null, 'events' => []],
        ];
        $this->amiOut .= ami_encode_action($fields, $actionId);
    }

    private function refreshView(string $name): void
    {
        $view = &$this->views[$name];
        if (!is_resource($this->ami) || $view['refreshing'] !== null) {
            return;
        }
        $actionId = $this->nextActionId('view');
        $view['refreshing'] = $actionId;
        $view['refresh_started'] = microtime(true);
        $view['redirty'] = false;
        $this->pending[$actionId] = [
            'type' => 'view', 'view' => $name, 'deadline' => microtime(true) + 10.0,
            'result' => ['response' => null, 'events' => []],
        ];
        $this->amiOut .= ami_encode_action($view['fields'], $actionId);
        $this->stats['view_refreshes']++;
    }

    private function viewNeedsRefresh(string $name, float $now): bool
    {
        $view = $this->views[$name];
        return $view['refreshing'] === null
            && ($view['dirty'] || !$view['ok'] || $now - $view['updated_at'] > $view['max_age'])
            && $now - $view['refresh_started'] >= $view['min_interval'];
    }

    private function poll(): void
    {
        $read = [$this->server];
        $write = [];
        foreach ($this->clients as $client) {
            $read[] = $client['stream'];
            if ($client['out'] !== '') {
                $write[] = $client['stream'];
            }
        }
        if (is_resource($this->ami)) {
            $read[] = $this->ami;
            if ($this->amiOut !== '') {
                $write[] = $this->ami;
            }
        }
        $except = null;
        if (@stream_select($read, $write, $except, 0, 200000) === false) {
            usleep(100000);
            return;
        }
        foreach ($read as $stream) {
            if ($stream === $this->server) {
                $this->acceptClients();
            } elseif ($stream === $this->ami) {
                $this->readAmi();
            } else {
                $this->readClient($stream);
            }
        }
        foreach ($write as $stream) {
            if ($stream === $this->ami) {
                if (!is_resource($this->ami)) {
                    continue;
                }
                $written = @fwrite($this->ami, $this->amiOut);
                if ($written === false) {
                    $this->disconnect('yazma hatası');
                    continue;
                }
                $this->amiOut = (string) substr($this->amiOut, $written);
                continue;
            }
            $clientId = $this->clientByStream[(int) $stream] ?? null;
            if ($clientId === null || !isset($this->clients[$clientId])) {
                continue;
            }
            $written = @fwrite($stream, $this->clients[$clientId]['out']);
            if ($written === false) {
                $this->clients[$clientId]['closing'] = true;
            } else {
                $this->clients[$clientId]['out'] = (string) substr($this->clients[$clientId]['out'], $written);
            }
        }
    }

    private function acceptClients(): void
    {
        while (($connection = @stream_socket_accept($this->server, 0)) !== false) {
            if (count($this->clients) >= self::MAX_CLIENTS) {
                fclose($connection);
                continue;
            }
            stream_set_blocking($connection, false);
            $id = ++$this->clientSequence;
            $this->clients[$id] = ['stream' => $connection, 'in' => '', 'out' => '', 'closing' => false];
            $this->clientByStream[(int) $connection] = $id;
        }
    }

    private function readClient($stream): void
    {
        $clientId = $this->clientByStream[(int) $stream] ?? null;
        if ($clientId === null || !isset($this->clients[$clientId])) {
            return;
        }
        $chunk = @fread($stream, 65536);
        if ($chunk === false || ($chunk === '' && feof($stream))) {
            $this->clients[$clientId]['closing'] = true;
            return;
        }
        $this->clients[$clientId]['in'] .= $chunk;
        if (strlen($this->clients[$clientId]['in']) > self::MAX_REQUEST_BYTES) {
            $this->clients[$clientId]['closing'] = true;
            return;
        }
        while (($position = strpos($this->clients[$clientId]['in'], "\n")) !== false) {
            $line = substr($this->clients[$clientId]['in'], 0, $position);
            $this->clients[$clientId]['in'] = substr($this->clients[$clientId]['in'], $position + 1);
            $request = json_decode($line, true);
            if (is_array($request)) {
                $this->handleRequest($clientId, $request);
            }
        }
    }

    private function reply(int $clientId, array $payload): void
    {
        if (!isset($this->clients[$clientId])) {
            return;
        }
        $this->clients[$clientId]['out'] .= json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        ) . "\n";
    }

    private function handleRequest(int $clientId, array $request): void
    {
        $requestId = $request['id'] ?? null;
        $this->stats['requests']++;
        switch ((string) ($request['op'] ?? 'action')) {
            case 'stats':
                $this->reply($clientId, ['id' => $requestId, 'ok' => true, 'stats' => $this->stats + [
                    'ami_connected' => is_resource($this->ami),
                    'connected_since' => $this->connectedAt ? date(DATE_ATOM, (int) $this->connectedAt) : null,
                    'clients' => count($this->clients), 'pending' => count($this->pending),
                ]]);
                return;
            case 'state':
                $this->reply($clientId, ['id' => $requestId, 'ok' => is_resource($this->ami), 'state' => [
                    'connected' => is_resource($this->ami),
                    'devices' => $this->devices,
                    'extensions' => $this->extensions,
                    'agents' => $this->agents,
                    'member_events' => $this->memberEvents,
                    'generated_at' => microtime(true),
                ]]);
                return;
            case 'snapshot':
                $this->handleSnapshot($clientId, $requestId, (array) ($request['views'] ?? []));
                return;
            default:
                $this->handleAction($clientId, $requestId, $request);
        }
    }

    private function handleSnapshot(int $clientId, mixed $requestId, array $names): void
    {
        $this->stats['snapshots']++;
        $now = microtime(true);
        $names = array_values(array_filter(
            array_unique(array_map('strval', $names)),
            fn(string $name): bool => isset($this->views[$name])
        ));
        foreach ($names as $name) {
            $this->views[$name]['requested_at'] = $now;
            if ($this->viewNeedsRefresh($name, $now)) {
                $this->refreshView($name);
            }
        }
        $this->snapshotWaiters[] = [
            'client' => $clientId, 'id' => $requestId, 'views' => $names,
            'deadline' => $now + self::SNAPSHOT_WAIT,
        ];
        $this->flushSnapshotWaiters();
    }

    private function flushSnapshotWaiters(bool $force = false): void
    {
        $now = microtime(true);
        foreach ($this->snapshotWaiters as $index => $waiter) {
            $busy = false;
            foreach ($waiter['views'] as $name) {
                if ($this->views[$name]['refreshing'] !== null) {
                    $busy = true;
                }
            }
            if ($busy && !$force && $waiter['deadline'] > $now) {
                continue;
            }
            unset($this->snapshotWaiters[$index]);
            $connected = is_resource($this->ami);
            $views = [];
            foreach ($waiter['views'] as $name) {
                $view = $this->views[$name];
                $age = $view['updated_at'] > 0 ? $now - $view['updated_at'] : null;
                $views[$name] = [
                    'ok' => $view['ok'] && ($connected || ($age !== null && $age < 5.0)),
                    'events' => $view['events'],
                    'output' => $view['output'],
                    'updated_at' => $view['updated_at'],
                    'age' => $age,
                    'dirty' => $view['dirty'],
                ];
            }
            $this->reply($waiter['client'], [
                'id' => $waiter['id'], 'ok' => true, 'connected' => $connected, 'views' => $views,
            ]);
        }
    }

    private function handleAction(int $clientId, mixed $requestId, array $request): void
    {
        $fields = ami_clean_fields(is_array($request['fields'] ?? null) ? $request['fields'] : []);
        $actionName = '';
        foreach ($fields as $name => $value) {
            if (strcasecmp($name, 'Action') === 0) {
                $actionName = strtolower($value);
            }
        }
        $error = ['id' => $requestId, 'ok' => false, 'response' => null, 'events' => []];
        if ($actionName === '' || in_array($actionName, ['login', 'logoff', 'challenge', 'events', 'filter'], true)) {
            $this->reply($clientId, $error + ['sent' => true, 'error' => 'Bu AMI işlemi servis üzerinden kullanılamaz']);
            return;
        }
        if (!is_resource($this->ami)) {
            $this->reply($clientId, $error + ['sent' => false, 'error' => 'AMI servisi santrale bağlı değil']);
            return;
        }
        $ttl = max(0.0, min(10.0, (float) ($request['ttl'] ?? 0)));
        $timeout = max(1.0, min(60.0, (float) ($request['timeout'] ?? 10)));
        $key = '';
        if ($ttl > 0) {
            $key = sha1((string) json_encode($fields));
            $cached = $this->actionCache[$key] ?? null;
            if ($cached !== null && $cached['expires'] >= microtime(true)) {
                $this->stats['cache_hits']++;
                $this->reply($clientId, ['id' => $requestId, 'ok' => true, 'sent' => true, 'cached' => true,
                    'response' => $cached['result']['response'], 'events' => $cached['result']['events'], 'error' => '']);
                return;
            }
            $inflight = $this->actionInflight[$key] ?? null;
            if ($inflight !== null && isset($this->pending[$inflight])) {
                $this->stats['coalesced']++;
                $this->pending[$inflight]['waiters'][] = [$clientId, $requestId];
                return;
            }
        } else {
            $this->actionCache = [];
            foreach (array_keys($this->views) as $name) {
                $this->views[$name]['dirty'] = true;
            }
        }
        $actionId = $this->nextActionId('act');
        $this->pending[$actionId] = [
            'type' => 'client', 'key' => $key, 'ttl' => $ttl, 'deadline' => microtime(true) + $timeout,
            'waiters' => [[$clientId, $requestId]], 'result' => ['response' => null, 'events' => []],
        ];
        if ($key !== '') {
            $this->actionInflight[$key] = $actionId;
        }
        $this->amiOut .= ami_encode_action($fields, $actionId);
        $this->stats['actions_sent']++;
    }

    private function readAmi(): void
    {
        $chunk = @fread($this->ami, 262144);
        if ($chunk === false || ($chunk === '' && feof($this->ami))) {
            $this->disconnect('santral bağlantıyı kapattı');
            return;
        }
        $this->amiLastRead = microtime(true);
        $this->amiIn .= $chunk;
        while (is_resource($this->ami) && ($position = strpos($this->amiIn, "\r\n\r\n")) !== false) {
            $block = substr($this->amiIn, 0, $position);
            $this->amiIn = substr($this->amiIn, $position + 4);
            $message = ami_parse_message($block);
            $actionId = (string) ($message['actionid'] ?? '');
            if ($actionId !== '' && isset($this->pending[$actionId])) {
                if (ami_collect_message($this->pending[$actionId]['result'], $message)) {
                    $this->finishPending($actionId);
                }
                continue;
            }
            if (isset($message['event']) && $actionId === '') {
                $this->handleEvent($message);
            }
        }
    }

    private function finishPending(string $actionId, string $error = ''): void
    {
        $entry = $this->pending[$actionId] ?? null;
        if ($entry === null) {
            return;
        }
        unset($this->pending[$actionId]);
        $result = $entry['result'];
        $success = $error === '' && in_array(
            strtolower((string) ($result['response']['response'] ?? '')),
            ['success', 'follows'],
            true
        );
        if ($entry['type'] === 'state') {
            if ($success) {
                $this->applyStateList((string) $entry['target'], $result['events']);
            }
            return;
        }
        if ($entry['type'] === 'view') {
            $name = (string) $entry['view'];
            $view = &$this->views[$name];
            if ($view['refreshing'] === $actionId) {
                $view['refreshing'] = null;
                if ($success) {
                    $view['events'] = $result['events'];
                    $view['output'] = (string) ($result['response']['output'] ?? '');
                    $view['ok'] = true;
                    $view['updated_at'] = microtime(true);
                    $view['dirty'] = $view['redirty'];
                } elseif ($error !== '') {
                    $this->log("Görünüm yenilenemedi ({$name}): {$error}");
                }
            }
            unset($view);
            $this->flushSnapshotWaiters();
            return;
        }
        if ($entry['key'] !== '') {
            unset($this->actionInflight[$entry['key']]);
            if ($error === '' && $result['response'] !== null && $entry['ttl'] > 0) {
                $this->actionCache[$entry['key']] = ['expires' => microtime(true) + $entry['ttl'], 'result' => $result];
            }
        }
        foreach ($entry['waiters'] as [$clientId, $requestId]) {
            $this->reply($clientId, [
                'id' => $requestId, 'ok' => $error === '' && $result['response'] !== null, 'sent' => true,
                'response' => $result['response'], 'events' => $result['events'], 'error' => $error,
            ]);
        }
    }

    private function applyStateList(string $target, array $events): void
    {
        if ($target === 'devices') {
            $this->devices = [];
            foreach ($events as $event) {
                if (isset($event['device'])) {
                    $this->devices[(string) $event['device']] = ['state' => (string) ($event['state'] ?? ''), 'at' => microtime(true)];
                }
            }
        } elseif ($target === 'extensions') {
            $this->extensions = [];
            foreach ($events as $event) {
                $this->applyExtensionStatus($event);
            }
        } elseif ($target === 'agents') {
            $this->agents = [];
            foreach ($events as $event) {
                if (strtolower((string) ($event['event'] ?? '')) === 'agents' && isset($event['agent'])) {
                    $this->agents[(string) $event['agent']] = [
                        'name' => (string) ($event['name'] ?? ''),
                        'status' => (string) ($event['status'] ?? ''),
                        'channel' => (string) ($event['loggedinchan'] ?? ''),
                        'logged_in' => !in_array(strtoupper((string) ($event['status'] ?? '')), ['', 'AGENT_LOGGEDOFF'], true),
                        'at' => microtime(true),
                    ];
                }
            }
        }
    }

    private function applyExtensionStatus(array $event): void
    {
        $exten = (string) ($event['exten'] ?? '');
        if ($exten === '') {
            return;
        }
        $context = (string) ($event['context'] ?? '');
        $this->extensions[$context . '/' . $exten] = [
            'exten' => $exten, 'context' => $context, 'hint' => (string) ($event['hint'] ?? ''),
            'status' => (int) ($event['status'] ?? -1), 'status_text' => (string) ($event['statustext'] ?? ''),
            'at' => microtime(true),
        ];
    }

    private function handleEvent(array $event): void
    {
        $this->stats['events']++;
        $name = strtolower((string) $event['event']);
        foreach ($this->views as $viewName => $view) {
            if (isset($view['triggers'][$name])) {
                if ($view['refreshing'] !== null) {
                    $this->views[$viewName]['redirty'] = true;
                } else {
                    $this->views[$viewName]['dirty'] = true;
                }
            }
        }
        switch ($name) {
            case 'devicestatechange':
                $this->devices[(string) ($event['device'] ?? '')] = ['state' => (string) ($event['state'] ?? ''), 'at' => microtime(true)];
                break;
            case 'extensionstatus':
                $this->applyExtensionStatus($event);
                break;
            case 'agentlogin':
            case 'agentlogoff':
                $agent = (string) ($event['agent'] ?? '');
                if ($agent !== '') {
                    $this->agents[$agent] = [
                        'name' => (string) ($this->agents[$agent]['name'] ?? ''),
                        'status' => $name === 'agentlogin' ? 'AGENT_IDLE' : 'AGENT_LOGGEDOFF',
                        'channel' => (string) ($event['channel'] ?? ''),
                        'logged_in' => $name === 'agentlogin',
                        'at' => microtime(true),
                    ];
                }
                $this->recordMemberEvent($name, $event);
                break;
            case 'queuememberadded':
            case 'queuememberremoved':
            case 'queuememberpause':
            case 'queuememberstatus':
                $this->patchQueueMember($name, $event);
                if ($name !== 'queuememberstatus') {
                    $this->recordMemberEvent($name, $event);
                }
                break;
            case 'fullybooted':
            case 'shutdown':
                $this->log('Santral olayı: ' . $event['event']);
                break;
        }
    }

    private function recordMemberEvent(string $name, array $event): void
    {
        $this->memberEvents[] = [
            'event' => $name,
            'queue' => (string) ($event['queue'] ?? ''),
            'interface' => (string) (($event['interface'] ?? '') ?: ($event['channel'] ?? '')),
            'member_name' => (string) (($event['membername'] ?? '') ?: ($event['agent'] ?? '')),
            'paused' => (string) ($event['paused'] ?? ''),
            'reason' => (string) ($event['pausedreason'] ?? ($event['reason'] ?? '')),
            'at' => microtime(true),
        ];
        if (count($this->memberEvents) > 200) {
            $this->memberEvents = array_slice($this->memberEvents, -200);
        }
    }

    private function patchQueueMember(string $name, array $event): void
    {
        if ($name !== 'queuememberpause' && $name !== 'queuememberstatus') {
            return;
        }
        $queue = (string) ($event['queue'] ?? '');
        $interface = (string) ($event['interface'] ?? '');
        foreach ($this->views['queues']['events'] as &$member) {
            if (
                strtolower((string) ($member['event'] ?? '')) !== 'queuemember'
                || (string) ($member['queue'] ?? '') !== $queue
                || (string) ($member['location'] ?? '') !== $interface
            ) {
                continue;
            }
            foreach (['status', 'paused', 'pausedreason', 'incall', 'callstaken', 'lastcall', 'lastpause', 'logintime'] as $field) {
                if (isset($event[$field])) {
                    $member[$field] = (string) $event[$field];
                }
            }
        }
        unset($member);
    }

    private function tick(): void
    {
        $now = microtime(true);
        foreach ($this->pending as $actionId => $entry) {
            if ($entry['deadline'] < $now) {
                $this->stats['timeouts']++;
                $this->finishPending((string) $actionId, 'AMI yanıt zaman aşımı');
            }
        }
        foreach ($this->actionCache as $key => $entry) {
            if ($entry['expires'] < $now) {
                unset($this->actionCache[$key]);
            }
        }
        if (is_resource($this->ami)) {
            foreach ($this->views as $name => $view) {
                if ($now - $view['requested_at'] <= self::DEMAND_WINDOW && $view['dirty'] && $this->viewNeedsRefresh($name, $now)) {
                    $this->refreshView($name);
                }
            }
        }
        $this->flushSnapshotWaiters();
        foreach ($this->clients as $clientId => $client) {
            if (!$client['closing'] || ($client['out'] !== '' && !feof($client['stream']))) {
                continue;
            }
            unset($this->clientByStream[(int) $client['stream']], $this->clients[$clientId]);
            fclose($client['stream']);
            foreach ($this->pending as $actionId => $entry) {
                if (isset($entry['waiters'])) {
                    $this->pending[$actionId]['waiters'] = array_values(array_filter(
                        $entry['waiters'],
                        static fn(array $waiter): bool => $waiter[0] !== $clientId
                    ));
                }
            }
            $this->snapshotWaiters = array_filter(
                $this->snapshotWaiters,
                static fn(array $waiter): bool => $waiter['client'] !== $clientId
            );
        }
        if (is_resource($this->ami)) {
            if ($now - $this->amiLastRead > self::IDLE_SECONDS) {
                $this->disconnect('santral yanıt vermiyor');
            } elseif ($now - $this->amiLastPing > self::PING_SECONDS) {
                $this->amiLastPing = $now;
                $this->amiOut .= "Action: Ping\r\nActionID: " . $this->nextActionId('ping') . "\r\n\r\n";
            }
        }
    }
}

$daemon = new AsteraAmiDaemon(AMI_DAEMON_ENDPOINT);
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $stop = static function () use ($daemon): void { $daemon->running = false; };
    pcntl_signal(SIGTERM, $stop);
    pcntl_signal(SIGINT, $stop);
}
if (!$daemon->listen()) {
    exit(1);
}
$daemon->run();
