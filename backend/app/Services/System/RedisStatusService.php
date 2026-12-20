<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Exceptions\BusinessException;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Redis 运行状态与运维操作。
 *
 * 只做只读监控与缓存清理：连接参数写在 .env，改动必须重启 PHP 并执行
 * config:clear 才生效，做成后台表单会出现「保存成功但不生效」，反而误导运维。
 * 需要改连接参数时以本服务展示的配置摘要为准去改 .env。
 */
class RedisStatusService
{
    private const FLUSH_LOCK_KEY = 'system:redis:flush:lock';

    private const FLUSH_LOCK_SECONDS = 30;

    public function __construct(
        private readonly OperationLogService $operationLogs,
    ) {}

    public function status(): array
    {
        $connections = $this->connectionSummaries();

        return [
            'available' => $this->extensionLoaded() && $connections !== [],
            'client' => (string) config('database.redis.client', 'phpredis'),
            'prefix' => (string) config('database.redis.options.prefix', ''),
            'cache_store' => (string) config('cache.default', ''),
            'connections' => $connections,
            'server' => $this->serverInfo(),
            'keyspace' => $this->keyspaceInfo(),
            'memory' => $this->memoryInfo(),
            'stats' => $this->serverStats(),
        ];
    }

    /**
     * @return array{id: string, status: string, message: string, detail: array<string, mixed>}
     */
    public function flushCache(?int $actorId = null, ?string $ipAddress = null): array
    {
        if (! $this->extensionLoaded()) {
            throw new BusinessException('PHP redis 扩展未安装，无法清理缓存', 50000, 500);
        }

        $cacheConfig = config('database.redis.cache');
        if (! is_array($cacheConfig)) {
            throw new BusinessException('未配置独立的 Redis cache 连接，拒绝清理缓存', 50000, 500);
        }

        $lock = Cache::lock(self::FLUSH_LOCK_KEY, self::FLUSH_LOCK_SECONDS);

        if (! $lock->get()) {
            throw new BusinessException('缓存清理正在进行，请勿重复提交', 40900, 409);
        }

        try {
            $connection = $this->connection('cache');

            if ($connection === null) {
                throw new BusinessException('未找到可用的 Redis cache 连接，无法清理缓存', 50000, 500);
            }

            [$server, $cacheDatabase] = $this->liveDatabase($connection);
            $protected = ['default', 'volatile'];
            foreach ((array) config('cache.stores', []) as $store) {
                if (($store['driver'] ?? null) === 'redis') {
                    $protected[] = $store['lock_connection'] ?? $store['connection'] ?? 'default';
                }
            }
            foreach ((array) config('queue.connections', []) as $queue) {
                if (($queue['driver'] ?? null) === 'redis') {
                    $protected[] = $queue['connection'] ?? 'default';
                }
            }
            $sessionStore = (string) config('session.store', 'redis');
            if (config('session.driver') === 'redis') {
                $protected[] = config('session.connection') ?? 'default';
            } elseif (config('cache.stores.'.$sessionStore.'.driver') === 'redis') {
                $protected[] = config('cache.stores.'.$sessionStore.'.connection', 'default');
            }
            foreach (array_unique($protected) as $name) {
                $other = $this->connection($name);
                if ($other === null || $this->liveDatabase($other) === [$server, $cacheDatabase]) {
                    throw new BusinessException('Redis cache 与 '.$name.' 未确认隔离，拒绝清理缓存', 40900, 409);
                }
            }

            $cleared = (bool) $connection->command('flushdb');
            $message = $cleared ? '缓存已清理' : '缓存清理未成功';

            $this->operationLogs->write(
                userId: $actorId,
                userType: 'admin',
                action: 'redis.cache.flush',
                module: 'redis',
                targetId: null,
                detail: [
                    'status' => $cleared ? 'completed' : 'failed',
                    'database' => $cacheDatabase,
                ],
                ipAddress: $ipAddress,
            );

            return [
                'id' => 'redis-cache-flush',
                'status' => $cleared ? 'completed' : 'failed',
                'message' => $message,
                'detail' => [
                    'cleared' => $cleared,
                    'database' => $cacheDatabase,
                ],
            ];
        } catch (BusinessException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new BusinessException('缓存清理失败：'.$exception->getMessage(), 50000, 500);
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // 锁释放异常不覆盖主流程结果
            }
        }
    }

    /** @return array{string, int} */
    private function liveDatabase(Connection $connection): array
    {
        $client = $connection->client();
        $db = $client instanceof \Redis ? $client->getDBNum() : null;
        if (! is_int($db)) {
            $identity = $connection->command('client', ['INFO']);
            $db = is_string($identity) && preg_match('/(?:^|\s)db=(\d+)(?:\s|$)/', $identity, $match) === 1
                ? (int) $match[1]
                : null;
        }
        $server = (string) ($this->info($connection, 'server')['run_id'] ?? '');
        if ($server === '' || $db === null) {
            throw new BusinessException('无法核验 Redis 实际连接和数据库索引，拒绝清理缓存', 40900, 409);
        }

        return [$server, $db];
    }

    /**
     * 各连接的连通性摘要。任一连接不可用不应让整个页面 500，因此逐个降级。
     *
     * @return list<array{name: string, database: int, connected: bool, message: string}>
     */
    private function connectionSummaries(): array
    {
        $connections = [];

        foreach (['default', 'cache', 'volatile'] as $name) {
            $connection = $this->connection($name);

            if ($connection === null) {
                $connections[] = [
                    'name' => $name,
                    'database' => 0,
                    'connected' => false,
                    'message' => '未配置',
                ];

                continue;
            }

            $connected = false;
            $message = '';

            try {
                $connected = (bool) $connection->command('ping');
                $message = $connected ? '正常' : '无响应';
            } catch (Throwable $exception) {
                $message = $exception->getMessage();
            }

            $connections[] = [
                'name' => $name,
                'database' => $this->connectionDatabaseIndex($name),
                'connected' => $connected,
                'message' => $message,
            ];
        }

        return $connections;
    }

    /**
     * 执行 INFO <section>。
     *
     * Laravel 的 Connection::command() 第二个参数必须是数组：PhpRedisConnection
     * 会把它展开成 $arguments，PredisConnection 则原样透传。传字符串会在
     * phpredis 下抛 TypeError，曾被下面的 catch 吞掉，导致版本、内存、命中率
     * 等指标在生产上全部静默为空。
     *
     * @return array<string, mixed>
     */
    private function info(Connection $connection, string $section): array
    {
        try {
            $info = $connection->command('info', [$section]);
        } catch (Throwable) {
            return [];
        }

        return is_array($info) ? $info : [];
    }

    /**
     * @return array<string, string>
     */
    private function serverInfo(): array
    {
        $connection = $this->connection('default');

        if ($connection === null) {
            return [];
        }

        return collect($this->info($connection, 'server'))
            ->filter(static fn (mixed $value): bool => is_scalar($value))
            ->map(static fn (mixed $value): string => (string) $value)
            ->all();
    }

    /**
     * @return list<array{database: string, keys: int, expires: int, avg_ttl: int}>
     */
    private function keyspaceInfo(): array
    {
        $connection = $this->connection('default');

        if ($connection === null) {
            return [];
        }

        $raw = $this->info($connection, 'keyspace');

        $rows = [];

        foreach ($raw as $key => $value) {
            if (! is_string($key) || ! str_starts_with($key, 'db') || ! is_string($value)) {
                continue;
            }

            $keys = 0;
            $expires = 0;
            $avgTtl = 0;

            // INFO keyspace 返回 "keys=12,expires=3,avg_ttl=0" 形式的紧凑串。
            foreach (explode(',', $value) as $pair) {
                [$pairKey, $pairValue] = array_pad(explode('=', $pair, 2), 2, '0');

                match ($pairKey) {
                    'keys' => $keys = (int) $pairValue,
                    'expires' => $expires = (int) $pairValue,
                    'avg_ttl' => $avgTtl = (int) $pairValue,
                    default => null,
                };
            }

            $rows[] = [
                'database' => substr($key, 2),
                'keys' => $keys,
                'expires' => $expires,
                'avg_ttl' => $avgTtl,
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, float>
     */
    private function memoryInfo(): array
    {
        $connection = $this->connection('default');

        if ($connection === null) {
            return [];
        }

        $raw = $this->info($connection, 'memory');

        return [
            'used_memory_human' => (string) ($raw['used_memory_human'] ?? ''),
            'used_memory_peak_human' => (string) ($raw['used_memory_peak_human'] ?? ''),
            'maxmemory_human' => (string) ($raw['maxmemory_human'] ?? ''),
            'mem_fragmentation_ratio' => (float) ($raw['mem_fragmentation_ratio'] ?? 0),
        ];
    }

    /**
     * @return array<string, float|int>
     */
    private function serverStats(): array
    {
        $connection = $this->connection('default');

        if ($connection === null) {
            return [];
        }

        $raw = $this->info($connection, 'stats');

        $hits = (float) ($raw['keyspace_hits'] ?? 0);
        $misses = (float) ($raw['keyspace_misses'] ?? 0);
        $total = $hits + $misses;

        return [
            'uptime_in_days' => (int) ($raw['uptime_in_days'] ?? 0),
            'connected_clients' => (int) ($raw['connected_clients'] ?? 0),
            'keyspace_hits' => $hits,
            'keyspace_misses' => $misses,
            // 命中率为 0 时无意义，用 null 语义（0）表达并由前端隐藏。
            'hit_rate' => $total > 0 ? round($hits / $total, 4) : 0.0,
        ];
    }

    private function connection(string $name): ?Connection
    {
        try {
            /** @var Connection $connection */
            $connection = Redis::connection($name);

            return $connection;
        } catch (Throwable) {
            return null;
        }
    }

    private function connectionDatabaseIndex(string $name): int
    {
        $value = config('database.redis.'.$name.'.database', 0);

        return is_numeric($value) ? (int) $value : 0;
    }

    private function extensionLoaded(): bool
    {
        return extension_loaded('redis');
    }
}
