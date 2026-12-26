<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Support\PublicIpPolicy;
use App\Support\PublicUrl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * @deprecated 遗留 PHP 单进程 stream_select 中转实现（已归档留存，不再作为默认维护与测试主线）。
 *             生产环境请迁移至同仓 Go 模块化子系统 `go-subsystems` 编译产出的 `turaidc-edge vnc-relay`。
 */
class VncRelayCommand extends Command
{
    protected $signature = 'vnc:relay
        {--host= : 监听地址，默认读取 VNC_RELAY_HOST}
        {--port= : 监听端口，默认读取 VNC_RELAY_PORT}';

    protected $description = '启动 VNC WebSocket 中转服务，浏览器仅连接本站域名';

    /** @var resource|null */
    private $server = null;

    /** @var array<int, array<string, mixed>> */
    private array $connections = [];

    private bool $running = true;

    /** 防 DoS 上限：并发连接（控制在 Linux FD_SETSIZE=1024 安全余量内）、握手时限、空闲时限、单侧缓冲与全局缓冲上限。 */
    private const MAX_CONNECTIONS = 256;

    private const HANDSHAKE_TIMEOUT_SECONDS = 15;

    private const IDLE_TIMEOUT_SECONDS = 300;

    /**
     * 上游握手成功后等待首帧 RFB 数据的上限。
     *
     * 上游 websockify 在 VNC 会话僵死时仍会回 101（校验 Sec-WebSocket-Accept 也通过），
     * 但之后长时间零字节，直到被对端关闭。正常实例约 0.6 秒内就会推 RFB 版本号，
     * 留足余量后在此主动断开并告知客户端真实原因。
     */
    private const UPSTREAM_FIRST_FRAME_TIMEOUT_SECONDS = 20;

    /** 关闭码 1011 Internal Error：上游服务端异常，区别于干净断开（1000）。 */
    private const CLOSE_UPSTREAM_SILENT = 1011;

    private const MAX_BUFFER_BYTES = 1048576;

    private const MAX_GLOBAL_BUFFER_BYTES = 67108864;

    private const UPSTREAM_HANDSHAKE_MAX_BYTES = 16384;

    public function handle(ClientServiceConsoleService $consoleService): int
    {
        set_time_limit(0);

        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $stopHandler = function (): void {
                $this->running = false;
            };
            pcntl_signal(SIGTERM, $stopHandler);
            pcntl_signal(SIGINT, $stopHandler);
        }

        $host = trim((string) ($this->option('host') ?: config('idc.vnc_relay.host', '127.0.0.1')));
        $port = (int) ($this->option('port') ?: config('idc.vnc_relay.port', 8100));

        if ($host === '' || $port <= 0 || $port > 65535) {
            $this->error('VNC Relay 启动失败：监听地址或端口无效。');

            return self::INVALID;
        }

        $endpoint = sprintf('tcp://%s:%d', $host, $port);
        $errno = 0;
        $errstr = '';

        $this->server = @stream_socket_server($endpoint, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);

        if (! is_resource($this->server)) {
            $this->error(sprintf('VNC Relay 启动失败：%s (%d)', $errstr ?: '未知错误', $errno));

            return self::FAILURE;
        }

        stream_set_blocking($this->server, false);

        $this->info(sprintf('VNC Relay 已启动：%s', $endpoint));
        $this->line(sprintf('前端代理路径：%s', (string) config('idc.vnc_relay.path', '/ws/vnc')));

        while ($this->running) {
            $this->collectPreparedUpstreams();
            $this->reapStaleConnections();

            $read = [$this->server];
            $write = [];
            $except = [];
            $socketMap = [];
            $pollSeconds = 1;

            foreach ($this->connections as $id => $connection) {
                if (isset($connection['upstream_deadline'])) {
                    $pollSeconds = 0;
                }

                if (is_resource($connection['client'] ?? null)) {
                    $client = $connection['client'];
                    $read[] = $client;
                    $socketMap[(int) $client] = [$id, 'client'];

                    if (($connection['client_out'] ?? '') !== '') {
                        $write[] = $client;
                    }
                }

                if (is_resource($connection['upstream'] ?? null)) {
                    $upstream = $connection['upstream'];
                    $phase = $connection['upstream_handshake']['phase'] ?? null;
                    if (! ($connection['close_after_flush'] ?? false) && $phase !== 'connect' && $phase !== 'send') {
                        $read[] = $upstream;
                    }
                    $socketMap[(int) $upstream] = [$id, 'upstream'];

                    if (($connection['upstream_out'] ?? '') !== '' || in_array($phase, ['connect', 'send'], true)
                        || ($phase === 'tls' && ($connection['upstream_handshake']['tls_retry_at'] ?? 0) <= microtime(true))) {
                        $write[] = $upstream;
                    }
                }
            }

            $ready = @stream_select($read, $write, $except, $pollSeconds, $pollSeconds === 0 ? 50000 : 0);
            if ($ready === false) {
                usleep(100000);

                continue;
            }

            foreach ($read as $socket) {
                if ($socket === $this->server) {
                    $this->acceptClient();

                    continue;
                }

                $socketId = (int) $socket;
                if (! isset($socketMap[$socketId])) {
                    continue;
                }

                [$connectionId, $side] = $socketMap[$socketId];

                if (! isset($this->connections[$connectionId])) {
                    continue;
                }

                try {
                    if ($side === 'client') {
                        $this->readClientSocket($connectionId, $consoleService);
                    } else {
                        if (isset($this->connections[$connectionId]['upstream_handshake'])) {
                            $this->advanceUpstreamHandshake($connectionId);
                        } else {
                            $this->readUpstreamSocket($connectionId);
                        }
                    }
                } catch (Throwable $e) {
                    $this->closeConnection($connectionId);
                }
            }

            foreach ($write as $socket) {
                $socketId = (int) $socket;
                if (! isset($socketMap[$socketId])) {
                    continue;
                }

                [$connectionId, $side] = $socketMap[$socketId];

                if (! isset($this->connections[$connectionId])) {
                    continue;
                }

                try {
                    if ($side === 'upstream' && isset($this->connections[$connectionId]['upstream_handshake'])) {
                        $this->advanceUpstreamHandshake($connectionId);
                    } else {
                        $this->writeSocketBuffer($connectionId, $side);
                    }
                } catch (Throwable $e) {
                    $this->closeConnection($connectionId);
                }
            }
        }

        $this->shutdownServer();

        return self::SUCCESS;
    }

    private function acceptClient(): void
    {
        if (! is_resource($this->server)) {
            return;
        }

        $client = @stream_socket_accept($this->server, 0);
        if (! is_resource($client)) {
            return;
        }

        if (count($this->connections) >= self::MAX_CONNECTIONS || $this->totalBufferedBytes() >= self::MAX_GLOBAL_BUFFER_BYTES) {
            @fclose($client);

            return;
        }

        stream_set_blocking($client, false);

        $now = time();
        $id = (int) $client;
        $this->connections[$id] = [
            'client' => $client,
            'client_in' => '',
            'client_out' => '',
            'upstream' => null,
            'upstream_in' => '',
            'upstream_out' => '',
            'handshake_done' => false,
            'close_after_flush' => false,
            'token' => '',
            'created_at' => $now,
            'last_activity_at' => $now,
        ];
    }

    /**
     * 每轮事件循环清理：握手超时、空闲超时、缓冲超限的连接，
     * 防止半截请求头/不读数据的客户端耗尽 FD 与内存。
     */
    private function reapStaleConnections(): void
    {
        $now = time();

        foreach ($this->connections as $id => $connection) {
            if (! is_resource($connection['client'] ?? null) && ! ($connection['close_after_flush'] ?? false)) {
                $this->closeConnection($id);

                continue;
            }

            // 任一侧转发缓冲超限：视为异常/滥用连接，关闭。
            foreach (['client_in', 'client_out', 'upstream_in', 'upstream_out'] as $bufferKey) {
                $closeReserve = ($connection['close_after_flush'] ?? false) && str_ends_with($bufferKey, '_out') ? 131 : 0;
                if (strlen((string) ($connection[$bufferKey] ?? '')) > self::MAX_BUFFER_BYTES + $closeReserve) {
                    $this->closeConnection($id);

                    continue 2;
                }
            }

            $createdAt = (int) ($connection['created_at'] ?? $now);
            $lastActivity = (int) ($connection['last_activity_at'] ?? $createdAt);

            // 等待 close 帧写完后再收尾，设置 5s 兜底防止对端不可写时永久挂起。
            if (($connection['close_after_flush'] ?? false)
                && ((($connection['client_out'] ?? '') === '' && ($connection['upstream_out'] ?? '') === '')
                    || ($now - (int) ($connection['close_initiated_at'] ?? $now)) > 5)) {
                $this->closeConnection($id);

                continue;
            }

            if (isset($connection['upstream_preparation']) && microtime(true) >= $connection['upstream_deadline']) {
                $this->failUpstreamHandshake($id, allowRefresh: false);

                continue;
            }

            if (isset($connection['upstream_handshake']) && microtime(true) >= $connection['upstream_handshake']['deadline']) {
                $this->failUpstreamHandshake($id);

                continue;
            }

            if (! isset($connection['upstream_deadline']) && ! ($connection['handshake_done'] ?? false)
                && ($now - $createdAt) > self::HANDSHAKE_TIMEOUT_SECONDS) {
                $this->closeConnection($id);

                continue;
            }

            // 首包超时：上游握手成功（101）后迟迟不推 RFB 数据，说明上游 VNC 会话已僵死
            // （实测上游会回 101 然后长时间零字节，最后才断开）。不在这里主动收尾，用户
            // 只能干等到空闲超时，页面一直显示笼统的「连接已中断」。这里带上关闭原因，
            // 让 noVNC 直接把上游不可用与网络故障区分开。
            if (($connection['handshake_done'] ?? false) && ! ($connection['upstream_alive'] ?? false)
                && ! ($connection['first_frame_timeout_fired'] ?? false)
                && ($now - (int) ($connection['upstream_connected_at'] ?? $createdAt)) > self::UPSTREAM_FIRST_FRAME_TIMEOUT_SECONDS) {
                Log::warning('[VNC Relay] 上游握手后无数据，主动断开', [
                    'token' => $this->maskToken((string) ($connection['token'] ?? '')),
                    'waited_seconds' => $now - (int) ($connection['upstream_connected_at'] ?? $createdAt),
                ]);
                // 先置位再关：closeWithReason 会从 $this->connections 移除该连接，
                // 但若 fwrite 失败导致移除未生效，置位可防止下一轮重复告警与重复写帧。
                $connection['first_frame_timeout_fired'] = true;
                $this->connections[$id] = $connection;
                $this->closeWithReason($id, self::CLOSE_UPSTREAM_SILENT, '上游 VNC 无响应，请确认实例已开机且系统已完成引导');

                continue;
            }

            // 空闲超时：已建立的双向连接长时间无活动。
            if (($now - $lastActivity) > self::IDLE_TIMEOUT_SECONDS) {
                $this->closeConnection($id);
            }
        }

        $totalBytes = $this->totalBufferedBytes();
        if ($totalBytes > self::MAX_GLOBAL_BUFFER_BYTES) {
            foreach (array_keys($this->connections) as $id) {
                if ($totalBytes <= self::MAX_GLOBAL_BUFFER_BYTES) {
                    break;
                }
                if (! array_key_exists($id, $this->connections)) {
                    continue;
                }
                $connection = $this->connections[$id];
                $totalBytes -= $this->connectionBufferedBytes($connection);
                $this->closeConnection($id);
            }
        }
    }

    private function totalBufferedBytes(): int
    {
        $total = 0;
        foreach ($this->connections as $connection) {
            $total += $this->connectionBufferedBytes($connection);
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $connection
     */
    private function connectionBufferedBytes(array $connection): int
    {
        $bytes = 0;
        foreach (['client_in', 'client_out', 'upstream_in', 'upstream_out'] as $bufferKey) {
            $bytes += strlen((string) ($connection[$bufferKey] ?? ''));
        }

        return $bytes;
    }

    private function readClientSocket(int $connectionId, ClientServiceConsoleService $consoleService): void
    {
        $connection = $this->connections[$connectionId] ?? null;
        if (! is_array($connection) || ! is_resource($connection['client'] ?? null)) {
            $this->closeConnection($connectionId);

            return;
        }

        $chunk = @fread($connection['client'], 8192);
        if (($chunk === false || $chunk === '') && feof($connection['client'])) {
            $this->closeSocketSide($connectionId, 'client');

            return;
        }

        if ($connection['close_after_flush'] ?? false) {
            return;
        }

        if (! is_string($chunk) || $chunk === '') {
            return;
        }

        $connection['client_in'] .= $chunk;
        $connection['last_activity_at'] = time();
        $this->connections[$connectionId] = $connection;

        if (! ($connection['handshake_done'] ?? false)) {
            if (! isset($connection['upstream_deadline'])) {
                $this->tryHandshake($connectionId, $consoleService);
            }

            return;
        }

        $this->forwardClientFrames($connectionId);
    }

    private function readUpstreamSocket(int $connectionId): void
    {
        $connection = $this->connections[$connectionId] ?? null;
        if (! is_array($connection) || ! is_resource($connection['upstream'] ?? null)) {
            $this->closeConnection($connectionId);

            return;
        }

        if ($connection['close_after_flush'] ?? false) {
            return;
        }

        $chunk = @fread($connection['upstream'], 8192);
        if (($chunk === false || $chunk === '') && feof($connection['upstream'])) {
            // 上游在推过数据后断开：把关闭原因带给浏览器，避免前端只看到笼统的「连接已中断」。
            if (! ($connection['upstream_alive'] ?? false)) {
                $this->closeWithReason($connectionId, self::CLOSE_UPSTREAM_SILENT, '上游 VNC 无响应，请确认实例已开机且系统已完成引导');

                return;
            }

            $this->closeConnection($connectionId);

            return;
        }

        if (! is_string($chunk) || $chunk === '') {
            return;
        }

        $connection['upstream_in'] .= $chunk;
        $connection['last_activity_at'] = time();
        $this->connections[$connectionId] = $connection;

        $this->forwardUpstreamFrames($connectionId);
    }

    private function writeSocketBuffer(int $connectionId, string $side): void
    {
        $connection = $this->connections[$connectionId] ?? null;
        if (! is_array($connection)) {
            return;
        }

        $bufferKey = $side === 'client' ? 'client_out' : 'upstream_out';
        $socketKey = $side === 'client' ? 'client' : 'upstream';

        if (($connection[$bufferKey] ?? '') === '' || ! is_resource($connection[$socketKey] ?? null)) {
            return;
        }

        $written = @fwrite($connection[$socketKey], $connection[$bufferKey]);
        if ($written === false) {
            $this->closeSocketSide($connectionId, $side);

            return;
        }

        if ($written > 0) {
            $connection[$bufferKey] = (string) substr($connection[$bufferKey], $written);
            $this->connections[$connectionId] = $connection;
        }

        if (($connection['close_after_flush'] ?? false) && $connection['client_out'] === '' && $connection['upstream_out'] === '') {
            $this->closeConnection($connectionId);
        }
    }

    private function tryHandshake(int $connectionId, ClientServiceConsoleService $consoleService): void
    {
        $connection = $this->connections[$connectionId] ?? null;
        if (! is_array($connection)) {
            return;
        }

        if (! str_contains($connection['client_in'], "\r\n\r\n")) {
            return;
        }

        [$headerBlock, $extra] = explode("\r\n\r\n", $connection['client_in'], 2);
        $request = $this->parseClientHandshake($headerBlock);

        if ($request === null) {
            $this->writeHttpError($connection['client'], 400, 'Bad Request', 'WebSocket 握手格式无效');
            $this->closeConnection($connectionId);

            return;
        }

        $headers = $request['headers'];
        $wsKey = trim((string) ($headers['sec-websocket-key'] ?? ''));
        $token = trim((string) ($request['query']['token'] ?? ''));
        $clientOrigin = trim((string) ($headers['origin'] ?? ''));

        if ($wsKey === '' || $token === '') {
            $this->writeHttpError($connection['client'], 400, 'Bad Request', '缺少 token 或 WebSocket 握手头');
            $this->closeConnection($connectionId);

            return;
        }

        $params = [];

        try {
            $params = $this->resolveVncTokenForClient($consoleService, $token, $clientOrigin);
            if ($params === null) {
                Log::warning('[VNC Relay] 浏览器 Origin 未获授权', [
                    'token' => $this->maskToken($token),
                    'origin' => $clientOrigin,
                ]);
                $this->writeHttpError($connection['client'], 403, 'Forbidden', 'VNC 请求来源未获授权');
                $this->closeConnection($connectionId);

                return;
            }

            $connection['client_in'] = $extra;
            $connection['token'] = $token;
            $connection['upstream_params'] = $params;
            $connection['client_key'] = $wsKey;
            $connection['upstream_deadline'] = microtime(true) + $this->upstreamTimeout();
            $this->connections[$connectionId] = $connection;
            $this->prepareUpstream($connectionId);
        } catch (Throwable $e) {
            Log::warning('[VNC Relay] 上游连接失败', [
                'token' => $this->maskToken($token),
                'message' => $e->getMessage(),
                'exception' => $e::class,
                'params' => [
                    'host' => $params['host'] ?? '',
                    'port' => $params['port'] ?? 0,
                    'path' => $this->maskUpstreamPath((string) ($params['path'] ?? '')),
                    'encrypt' => $params['encrypt'] ?? '0',
                    'origin' => $params['origin'] ?? '',
                ],
            ]);
            $this->writeHttpError($connection['client'], 502, 'Bad Gateway', 'VNC 中转连接上游失败');
            $this->closeConnection($connectionId);

            return;
        }

    }

    private function prepareUpstream(int $connectionId, bool $refresh = false): void
    {
        $connection = $this->connections[$connectionId];
        $params = $connection['upstream_params'];
        $host = trim((string) ($params['host'] ?? ''));
        if (! $refresh && filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $this->beginUpstreamHandshake($connectionId, [$host]);

            return;
        }

        // 系统 DNS 和供应商取链均可能阻塞；子进程只通过标准输入取得连接参数。
        $script = <<<'PHP'
            $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $params = $input['params'];
            if ($input['refresh']) {
                require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                $params = $app->make(App\Services\ClientServiceConsole\ClientServiceConsoleService::class)
                    ->refreshUpstreamVncParams($params);
            }
            $host = trim((string) ($params['host'] ?? ''));
            $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [
                ...(@gethostbynamel($host) ?: []),
                ...array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
            ];
            fwrite(STDOUT, json_encode(['params' => $params, 'addresses' => $addresses], JSON_THROW_ON_ERROR));
            PHP;
        $process = new Process([PHP_BINARY, '-r', $script], base_path(), null,
            json_encode(['params' => $params, 'refresh' => $refresh], JSON_THROW_ON_ERROR));
        $process->start();
        $this->connections[$connectionId]['upstream_preparation'] = $process;
    }

    private function collectPreparedUpstreams(): void
    {
        foreach ($this->connections as $id => $connection) {
            $process = $connection['upstream_preparation'] ?? null;
            if (! $process instanceof Process || $process->isRunning()) {
                continue;
            }

            unset($this->connections[$id]['upstream_preparation']);
            try {
                $result = $process->isSuccessful() ? json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR) : null;
                if (! is_array($result) || ! is_array($result['params'] ?? null) || ! is_array($result['addresses'] ?? null)) {
                    throw new \RuntimeException('无法获取上游 VNC 地址');
                }
                if (($connection['upstream_refreshed'] ?? false)
                    && $result['params'] === $connection['upstream_params']) {
                    throw new \RuntimeException('上游 VNC 地址未刷新');
                }

                $this->connections[$id]['upstream_params'] = $result['params'];
                $this->beginUpstreamHandshake($id, $result['addresses']);
            } catch (Throwable) {
                $this->failUpstreamHandshake($id);
            }
        }
    }

    private function beginUpstreamHandshake(int $connectionId, array $addresses): void
    {
        $connection = $this->connections[$connectionId];
        [$socket, $state] = $this->connectUpstream($connection['upstream_params'], $addresses);
        $state['deadline'] = $connection['upstream_deadline'];
        $state['client_key'] = $connection['client_key'];
        $this->connections[$connectionId]['upstream'] = $socket;
        $this->connections[$connectionId]['upstream_handshake'] = $state;
    }

    private function upstreamTimeout(): int
    {
        return max(1, min(self::HANDSHAKE_TIMEOUT_SECONDS, (int) config('idc.vnc_relay.connect_timeout', 10)));
    }

    private function advanceUpstreamHandshake(int $connectionId): void
    {
        $connection = $this->connections[$connectionId];
        $state = $connection['upstream_handshake'];
        $socket = $connection['upstream'];
        if (microtime(true) >= $state['deadline']) {
            $this->failUpstreamHandshake($connectionId);

            return;
        }

        if ($state['phase'] === 'connect') {
            if (@stream_socket_get_name($socket, true) === false) {
                $this->failUpstreamHandshake($connectionId);

                return;
            }
            $state['phase'] = $state['secure'] ? 'tls' : 'send';
        }

        if ($state['phase'] === 'tls') {
            $tls = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($tls === false) {
                $this->failUpstreamHandshake($connectionId);

                return;
            }
            if ($tls === true) {
                $state['phase'] = 'send';
            } else {
                $state['tls_retry_at'] = microtime(true) + 0.1;
            }
        }

        if ($state['phase'] === 'send') {
            $written = @fwrite($socket, $state['request']);
            if ($written === false || feof($socket)) {
                $this->failUpstreamHandshake($connectionId);

                return;
            }

            $state['request'] = substr($state['request'], $written);
            if ($state['request'] === '') {
                $state['phase'] = 'read';
            }
            $connection['upstream_handshake'] = $state;
            $this->connections[$connectionId] = $connection;

            return;
        }

        if ($state['phase'] === 'read') {
            $chunk = @fread($socket, 8192);
            if ($chunk === false || ($chunk === '' && feof($socket))) {
                $this->failUpstreamHandshake($connectionId);

                return;
            }

            $state['response'] .= $chunk;
            $end = strpos($state['response'], "\r\n\r\n");
            if (($end === false ? strlen($state['response']) : $end) > self::UPSTREAM_HANDSHAKE_MAX_BYTES) {
                $this->failUpstreamHandshake($connectionId);

                return;
            }

            if ($end !== false) {
                $headerBlock = substr($state['response'], 0, $end);
                $headers = $this->parseHttpHeaders($headerBlock);
                if (! preg_match('#^HTTP/1\.[01]\s+101\b#i', $headerBlock)
                    || ! hash_equals($state['expected_accept'], trim($headers['sec-websocket-accept'] ?? ''))) {
                    $this->failUpstreamHandshake($connectionId);

                    return;
                }

                unset($connection['upstream_handshake'], $connection['upstream_deadline'], $connection['upstream_params'], $connection['client_key']);
                $connection['handshake_done'] = true;
                $connection['upstream_connected_at'] = time();
                $connection['upstream_alive'] = false;
                $connection['upstream_in'] = substr($state['response'], $end + 4);
                $connection['client_out'] .= $this->buildClientHandshakeResponse($state['client_key']);
                $this->connections[$connectionId] = $connection;
                $this->forwardClientFrames($connectionId);
                if (! ($this->connections[$connectionId]['close_after_flush'] ?? true)) {
                    $this->forwardUpstreamFrames($connectionId);
                }

                return;
            }
        }

        $connection['upstream_handshake'] = $state;
        $this->connections[$connectionId] = $connection;
    }

    private function failUpstreamHandshake(int $connectionId, bool $allowRefresh = true): void
    {
        $connection = $this->connections[$connectionId];
        if ($allowRefresh && ! ($connection['upstream_refreshed'] ?? false)
            && (int) ($connection['upstream_params']['service_id'] ?? 0) > 0
            && microtime(true) < $connection['upstream_deadline']) {
            if (is_resource($connection['upstream'] ?? null)) {
                @fclose($connection['upstream']);
            }
            $connection['upstream'] = null;
            $connection['upstream_refreshed'] = true;
            unset($connection['upstream_handshake']);
            $this->connections[$connectionId] = $connection;
            try {
                $this->prepareUpstream($connectionId, refresh: true);

                return;
            } catch (Throwable) {
                // 保留原始握手总时限，无法刷新时关闭当前连接。
            }
        }

        Log::warning('[VNC Relay] 上游握手失败', ['token' => $this->maskToken($connection['token'])]);
        $this->writeHttpError($connection['client'], 502, 'Bad Gateway', 'VNC 中转连接上游失败');
        $this->closeConnection($connectionId);
    }

    /**
     * @return array{method:string,target:string,headers:array<string,string>,query:array<string,string>}|null
     */
    private function parseClientHandshake(string $headerBlock): ?array
    {
        $lines = preg_split("/\r\n/", trim($headerBlock));
        if (! is_array($lines) || count($lines) === 0) {
            return null;
        }

        $requestLine = trim((string) array_shift($lines));
        if (! preg_match('#^(GET)\s+(\S+)\s+HTTP/1\.[01]$#i', $requestLine, $matches)) {
            return null;
        }

        $target = trim((string) ($matches[2] ?? ''));
        $headers = [];

        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }

        $query = [];
        $parsed = parse_url($target);
        if (is_array($parsed) && isset($parsed['query'])) {
            parse_str((string) $parsed['query'], $query);
        }

        return [
            'method' => 'GET',
            'target' => $target,
            'headers' => $headers,
            'query' => array_map(
                static fn ($value) => is_scalar($value) ? (string) $value : '',
                $query
            ),
        ];
    }

    /**
     * 上游 VNC 网关对同一主机有并发/会话槽位限制，且槽位释放存在延迟，
     * 复用旧上游链接会被直接拒绝。这里在首次握手被拒时，
     * 由服务端重新申请一条上游链接并重试一次，避免用户侧「怎么点都连不上」。
     *
     * @param  array<string, mixed>  $params
     * @param  list<string>  $addresses
     * @return array{resource, array{phase:string, secure:bool, request:string, response:string, expected_accept:string}}
     */
    private function connectUpstream(array $params, array $addresses = []): array
    {
        $host = trim((string) ($params['host'] ?? ''));
        $port = (int) ($params['port'] ?? 0);
        $path = ltrim(trim((string) ($params['path'] ?? '')), '/');
        $secure = (string) ($params['encrypt'] ?? '0') === '1';

        if ($host === '' || $port <= 0 || $port > 65535) {
            throw new \RuntimeException('上游 VNC 参数无效');
        }

        $requestPath = $path === '' ? '/' : '/'.$path;
        $hostHeader = $this->formatSocketHost($host);
        if ((! $secure && $port !== 80) || ($secure && $port !== 443)) {
            $hostHeader .= ':'.$port;
        }

        $origin = $this->resolveOriginHeader($params);
        foreach ([$requestPath, $hostHeader, $origin] as $headerPart) {
            if (preg_match('/[\r\n\0]/', $headerPart) === 1) {
                throw new \RuntimeException('上游握手参数包含非法控制字符');
            }
        }

        // SSRF 纵深防护：拒绝内网/保留地址，避免上游或 Redis 受控时把 relay 变成内网 TCP 桥。
        $connectHost = $this->assertPublicUpstreamTarget($host, $addresses);

        $timeout = $this->upstreamTimeout();
        $contextOptions = [];

        if ($secure) {
            $verify = (bool) config('idc.vnc_relay.ssl_verify', config('app.env') !== 'local');
            $contextOptions['ssl'] = [
                'verify_peer' => $verify,
                'verify_peer_name' => $verify,
                'allow_self_signed' => ! $verify,
                'SNI_enabled' => true,
                'peer_name' => $host,
            ];

            $caBundle = trim((string) config('idc.vnc_relay.ca_bundle', ''));
            if ($caBundle !== '') {
                $contextOptions['ssl']['cafile'] = $caBundle;
            }
        }

        $context = stream_context_create($contextOptions);
        $address = sprintf('tcp://%s:%d', $this->formatSocketHost($connectHost), $port);
        $errno = 0;
        $errstr = '';

        $socket = @stream_socket_client($address, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context);
        if (! is_resource($socket)) {
            throw new \RuntimeException('连接上游失败');
        }
        stream_set_blocking($socket, false);

        $wsKey = base64_encode(random_bytes(16));
        $handshake = [
            sprintf('GET %s HTTP/1.1', $requestPath),
            'Host: '.$hostHeader,
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Version: 13',
            'Sec-WebSocket-Key: '.$wsKey,
        ];

        if ($origin !== '') {
            $handshake[] = 'Origin: '.$origin;
        }

        return [$socket, [
            'phase' => 'connect',
            'secure' => $secure,
            'request' => implode("\r\n", $handshake)."\r\n\r\n",
            'response' => '',
            'expected_accept' => base64_encode(sha1($wsKey.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)),
        ]];
    }

    /**
     * @return array<string, string>
     */
    private function parseHttpHeaders(string $headerBlock): array
    {
        $headers = [];
        $lines = explode("\r\n", $headerBlock);
        array_shift($lines);

        foreach ($lines as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }

        return $headers;
    }

    /**
     * SSRF 纵深防护：拒绝把中继导向内网/保留地址。
     *
     * 目标 host 虽来自上游 VNC 地址或缓存连接数据（非用户直接输入），但上游或 Redis
     * 受控时可能被导向内网任意主机端口，形成内网 TCP 桥。此处解析目标并拦截内网段。
     */
    private function assertPublicUpstreamTarget(string $host, array $resolved): string
    {
        // 代理 fake-ip 环境（Clash TUN 等）域名统一解析为保留地址，DNS 校验不可靠；
        // 该环境仅限本地联调，Relay 只监听内网端口，默认跳过，生产保持严格。
        if ((bool) config('idc.vnc_relay.allow_private_upstream', false)
            && app()->environment('local', 'testing')) {
            if ($resolved === []) {
                throw new \RuntimeException('上游 VNC 目标无法解析，已拒绝连接');
            }

            return (string) $resolved[0];
        }

        $host = trim($host);
        if ($host === '') {
            throw new \RuntimeException('上游 VNC 目标不能为空');
        }

        $lower = strtolower($host);
        if (in_array($lower, ['localhost', 'localhost.localdomain', 'ip6-localhost'], true)
            || $lower === '::1'
            || str_starts_with($lower, '0.0.0.0')
            || $lower === '::'
        ) {
            throw new \RuntimeException('上游 VNC 目标为本地地址，已拒绝连接');
        }

        if ($resolved === []) {
            throw new \RuntimeException('上游 VNC 目标无法解析，已拒绝连接');
        }

        foreach ($resolved as $ip) {
            if ($this->isPrivateOrReservedIp($ip)) {
                throw new \RuntimeException('上游 VNC 目标解析到内网/保留地址，已拒绝连接');
            }
        }

        // 连接必须使用本次校验得到的地址，避免校验后再次按 hostname 解析造成 DNS TOCTOU。
        return (string) $resolved[0];
    }

    private function formatSocketHost(string $host): string
    {
        return str_contains($host, ':') && ! str_starts_with($host, '[')
            ? '['.$host.']'
            : $host;
    }

    private function isPrivateOrReservedIp(string $ip): bool
    {
        return ! PublicIpPolicy::allows($ip);
    }

    private function resolveOriginHeader(array $params = []): string
    {
        $upstreamOrigin = trim((string) ($params['origin'] ?? ''));
        if ($upstreamOrigin !== '') {
            return $upstreamOrigin;
        }

        return PublicUrl::console();
    }

    /**
     * 先预览 token 并校验 Origin，避免未授权来源读取 relay 建连参数。
     *
     * @return array<string, mixed>|null
     */
    private function resolveVncTokenForClient(
        ClientServiceConsoleService $consoleService,
        string $token,
        string $origin
    ): ?array {
        $previewParams = $consoleService->previewVncToken($token);
        if (! $this->isAllowedClientOrigin($origin, $previewParams)) {
            return null;
        }

        return $consoleService->resolveVncToken($token);
    }

    private function isAllowedClientOrigin(string $origin, array $params = []): bool
    {
        $allowedOrigin = $this->normalizeOrigin((string) ($params['allowed_origin'] ?? ''));
        if ($allowedOrigin === '') {
            $allowedOrigin = $this->normalizeOrigin(PublicUrl::console());
        }

        $actualOrigin = $this->normalizeOrigin($origin);
        if ($actualOrigin === '') {
            return false;
        }

        return strcasecmp($allowedOrigin, $actualOrigin) === 0;
    }

    private function normalizeOrigin(string $origin): string
    {
        $origin = trim($origin);
        if ($origin === '') {
            return '';
        }

        $parts = parse_url($origin);
        if (! is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme === '' || $host === '') {
            return '';
        }

        $port = (int) ($parts['port'] ?? 0);
        $defaultPort = $scheme === 'https' ? 443 : 80;

        if ($port > 0 && $port !== $defaultPort) {
            return sprintf('%s://%s:%d', $scheme, $host, $port);
        }

        return sprintf('%s://%s', $scheme, $host);
    }

    private function maskToken(string $token): string
    {
        $token = trim($token);
        if ($token === '') {
            return '';
        }

        if (strlen($token) <= 8) {
            return str_repeat('*', strlen($token));
        }

        return substr($token, 0, 4).str_repeat('*', max(strlen($token) - 8, 0)).substr($token, -4);
    }

    /**
     * 上游 VNC URL 的 query 可能携带 password/token 等敏感凭据（如
     * wss://vnc.example.test/websockify?password=secret），日志侧只保留路径段，
     * 剥离整个 query，避免实例密码以明文落入日志与告警链路。
     */
    private function maskUpstreamPath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        $parts = parse_url($path);
        if (is_array($parts)) {
            $pathOnly = trim((string) ($parts['path'] ?? ''));
            if ($pathOnly !== '') {
                return $pathOnly;
            }
        }

        return preg_replace('/[?#].*$/', '', $path) ?? '';
    }

    private function buildClientHandshakeResponse(string $clientKey): string
    {
        $accept = base64_encode(sha1($clientKey.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));

        return implode("\r\n", [
            'HTTP/1.1 101 Switching Protocols',
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Accept: '.$accept,
            '',
            '',
        ]);
    }

    /**
     * @param  resource  $socket
     */
    private function writeHttpError($socket, int $status, string $statusText, string $message): void
    {
        $body = $message."\n";
        $response = implode("\r\n", [
            sprintf('HTTP/1.1 %d %s', $status, $statusText),
            'Content-Type: text/plain; charset=utf-8',
            'Content-Length: '.strlen($body),
            'Connection: close',
            '',
            $body,
        ]);

        @fwrite($socket, $response);
    }

    private function forwardClientFrames(int $connectionId): void
    {
        $connection = $this->connections[$connectionId] ?? null;
        if (! is_array($connection)) {
            return;
        }

        while (true) {
            $frame = $this->extractFrame($connection['client_in'], true);
            if ($frame === null) {
                break;
            }

            switch ($frame['opcode']) {
                case 0x8:
                    $this->connections[$connectionId] = $connection;
                    $this->queueCloseFrames($connectionId, $frame['payload'], echoUpstream: true);

                    return;

                case 0x9:
                    $connection['client_out'] .= $this->encodeFrame(0xA, $frame['payload'], false, true);
                    break;

                case 0xA:
                    break;

                default:
                    $connection['upstream_out'] .= $this->encodeFrame($frame['opcode'], $frame['payload'], true, $frame['fin']);
                    break;
            }
        }

        $this->connections[$connectionId] = $connection;
    }

    private function forwardUpstreamFrames(int $connectionId): void
    {
        $connection = $this->connections[$connectionId] ?? null;
        if (! is_array($connection)) {
            return;
        }

        while (true) {
            $frame = $this->extractFrame($connection['upstream_in'], false);
            if ($frame === null) {
                break;
            }

            switch ($frame['opcode']) {
                case 0x8:
                    $this->connections[$connectionId] = $connection;
                    $this->queueCloseFrames($connectionId, $frame['payload'], echoUpstream: true);

                    return;

                case 0x9:
                    $connection['upstream_out'] .= $this->encodeFrame(0xA, $frame['payload'], true, true);
                    break;

                case 0xA:
                    break;

                default:
                    if (in_array($frame['opcode'], [0x1, 0x2], true) && $frame['payload'] !== '') {
                        $connection['upstream_alive'] = true;
                    }
                    $connection['client_out'] .= $this->encodeFrame($frame['opcode'], $frame['payload'], false, $frame['fin']);
                    break;
            }
        }

        $this->connections[$connectionId] = $connection;
    }

    /**
     * @return array{fin:bool,opcode:int,payload:string}|null
     */
    private function extractFrame(string &$buffer, bool $expectMasked): ?array
    {
        if (strlen($buffer) < 2) {
            return null;
        }

        $byte1 = ord($buffer[0]);
        $byte2 = ord($buffer[1]);
        $fin = ($byte1 & 0x80) !== 0;
        $opcode = $byte1 & 0x0F;
        $masked = ($byte2 & 0x80) !== 0;
        $payloadLength = $byte2 & 0x7F;
        $offset = 2;

        if (($byte1 & 0x70) !== 0 || $masked !== $expectMasked
            || ! in_array($opcode, [0, 1, 2, 8, 9, 10], true)
            || ($opcode >= 8 && (! $fin || $payloadLength > 125))
            || ($opcode === 8 && $payloadLength === 1)) {
            throw new \RuntimeException('无效的 WebSocket 帧头');
        }

        if ($payloadLength === 126) {
            if (strlen($buffer) < $offset + 2) {
                return null;
            }

            $payloadLength = unpack('nlen', substr($buffer, $offset, 2))['len'];
            $offset += 2;
            if ($payloadLength < 126) {
                throw new \RuntimeException('无效的 WebSocket 扩展长度');
            }
        } elseif ($payloadLength === 127) {
            if (strlen($buffer) < $offset + 8) {
                return null;
            }

            $extended = unpack('Nhigh/Nlow', substr($buffer, $offset, 8));
            if ($extended['high'] !== 0 || $extended['low'] < 65536 || $extended['low'] > self::MAX_BUFFER_BYTES) {
                throw new \RuntimeException('无效的 WebSocket 扩展长度');
            }
            $payloadLength = $extended['low'];
            $offset += 8;
        }

        $maskKey = '';
        if ($masked) {
            if (strlen($buffer) < $offset + 4) {
                return null;
            }

            $maskKey = substr($buffer, $offset, 4);
            $offset += 4;
        }

        if ($payloadLength > self::MAX_BUFFER_BYTES - $offset) {
            throw new \RuntimeException('WebSocket 帧超出缓冲区限制');
        }
        if (strlen($buffer) - $offset < $payloadLength) {
            return null;
        }

        $payload = substr($buffer, $offset, $payloadLength);
        $buffer = (string) substr($buffer, $offset + $payloadLength);

        if ($masked) {
            $payload = $this->applyMask($payload, $maskKey);
        }

        return [
            'fin' => $fin,
            'opcode' => $opcode,
            'payload' => $payload,
        ];
    }

    private function encodeFrame(int $opcode, string $payload, bool $masked, bool $fin): string
    {
        $firstByte = ($fin ? 0x80 : 0x00) | ($opcode & 0x0F);
        $length = strlen($payload);
        $frame = chr($firstByte);

        if ($length < 126) {
            $frame .= chr(($masked ? 0x80 : 0x00) | $length);
        } elseif ($length <= 0xFFFF) {
            $frame .= chr(($masked ? 0x80 : 0x00) | 126).pack('n', $length);
        } else {
            $frame .= chr(($masked ? 0x80 : 0x00) | 127)
                .pack('NN', ($length >> 32) & 0xFFFFFFFF, $length & 0xFFFFFFFF);
        }

        if (! $masked) {
            return $frame.$payload;
        }

        $maskKey = random_bytes(4);

        return $frame.$maskKey.$this->applyMask($payload, $maskKey);
    }

    private function applyMask(string $payload, string $maskKey): string
    {
        $length = strlen($payload);
        $maskLength = strlen($maskKey);
        if ($length === 0 || $maskLength === 0) {
            return $payload;
        }

        return $payload ^ substr(str_repeat($maskKey, intdiv($length, $maskLength) + 1), 0, $length);
    }

    /**
     * 带关闭码与原因的优雅关闭：先向浏览器排入 close 帧并置 close_after_flush，
     * 待非阻塞 writeSocketBuffer 刷完后再断开连接，避免截断关闭帧。
     */
    private function closeWithReason(int $connectionId, int $code, string $reason): void
    {
        $this->queueCloseFrames($connectionId, pack('n', $code).$reason);
    }

    private function queueCloseFrames(int $connectionId, string $payload, bool $echoUpstream = false): void
    {
        $connection = $this->connections[$connectionId] ?? null;
        if (! is_array($connection)) {
            return;
        }

        if ($connection['close_after_flush'] ?? false) {
            return;
        }

        if (is_resource($connection['upstream'] ?? null)) {
            if ($echoUpstream) {
                $connection['upstream_out'] .= $this->encodeFrame(0x8, $payload, true, true);
            } else {
                @fclose($connection['upstream']);
                $connection['upstream'] = null;
                $connection['upstream_out'] = '';
            }
        }

        $client = $connection['client'] ?? null;
        if (! is_resource($client)) {
            $this->closeConnection($connectionId);

            return;
        }

        $frame = $this->encodeFrame(0x8, $payload, false, true);
        $connection['client_out'] = (string) ($connection['client_out'] ?? '').$frame;
        $connection['close_after_flush'] = true;
        $connection['close_initiated_at'] = time();
        $this->connections[$connectionId] = $connection;

        $this->writeSocketBuffer($connectionId, 'client');
    }

    private function closeSocketSide(int $connectionId, string $side): void
    {
        $connection = $this->connections[$connectionId];
        if (! ($connection['close_after_flush'] ?? false)) {
            $this->closeConnection($connectionId);

            return;
        }

        @fclose($connection[$side]);
        $connection[$side] = null;
        $connection[$side.'_out'] = '';
        $this->connections[$connectionId] = $connection;

        if ($connection['client_out'] === '' && $connection['upstream_out'] === '') {
            $this->closeConnection($connectionId);
        }
    }

    private function closeConnection(int $connectionId): void
    {
        $connection = $this->connections[$connectionId] ?? null;
        if (! is_array($connection)) {
            return;
        }

        $preparation = $connection['upstream_preparation'] ?? null;
        if ($preparation instanceof Process && $preparation->isRunning()) {
            $preparation->stop(0);
        }

        foreach (['client', 'upstream'] as $socketKey) {
            if (is_resource($connection[$socketKey] ?? null)) {
                @fclose($connection[$socketKey]);
            }
        }

        unset($this->connections[$connectionId]);
    }

    private function shutdownServer(): void
    {
        foreach (array_keys($this->connections) as $connectionId) {
            $this->closeConnection($connectionId);
        }

        if (is_resource($this->server)) {
            @fclose($this->server);
        }
    }
}
