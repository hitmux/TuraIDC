<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Exceptions\BusinessException;
use App\Jobs\SyncBlockedIpToEdgeJob;
use App\Models\SecurityIpBlock;
use App\Support\IpAllowlistMatcher;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 高性能危险 IP 拦截服务。
 *
 * 热路径设计（0 SQL 查询）：
 * 1. 先检查安全白名单（回环 + 配置 allowlist），防止管理员自锁；
 * 2. Layer 1：OPcache 静态威胁库（exact IP Hash Map O(1) + 预排序 IPv4 区间二分 O(log N) + IPv6 CIDR）；
 * 3. Layer 2：redis_volatile 单键临时封禁（原生 TTL，单次 GET 约 0.2ms）；
 * 4. Layer 3：缓存的动态数据库编译索引（按版本号缓存，管理端变更立即失效）。
 * 命中计数只写 redis_volatile 缓冲，由运维命令批量刷回 MySQL，避免攻击流量打穿数据库。
 */
class IpBlockService
{
    public const BLOCKED_ERROR_CODE = 40309;

    private const DYNAMIC_INDEX_CACHE_KEY = 'sec:ip:dynamic_index:v2';

    private const DYNAMIC_INDEX_TTL_SECONDS = 300;

    private const TEMP_BAN_PREFIX = 'sec:ip:temp:';

    private const THREAT_WINDOW_PREFIX = 'sec:ip:threat:';

    private const HIT_BUFFER_KEY = 'sec:ip:hit_buffer:v1';

    private const MIN_IPV4_CIDR_PREFIX = 16;

    private const MIN_IPV6_CIDR_PREFIX = 48;

    /** @var list<string> 回环、未指定地址、RFC1918 私网、CGNAT、IPv6 ULA 与链路本地保护网段，防止误封内网/宿主机/容器 */
    private const PROTECTED_SPECIAL_NETWORKS = [
        '0.0.0.0/8',
        '127.0.0.0/8',
        '::/128',
        '::1',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '100.64.0.0/10',
        '169.254.0.0/16',
        'fc00::/7',
        'fe80::/10',
    ];

    /** @var list<string> Cloudflare 官方回源网段（与 deploy/security/nginx-turaidc-edge-real-ip.conf.example 对齐） */
    private const CLOUDFLARE_ORIGIN_NETWORKS = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /** @var array<string, array{mtime: int, data: array<string, mixed>}> */
    private static array $feedFileCache = [];

    /** @var array{exact: array<string, array<string, mixed>>, ipv4_ranges: list<array<string, mixed>>, ipv6_cidrs: list<array<string, mixed>>}|null */
    private ?array $requestDynamicIndex = null;

    public static function flushLocalCache(): void
    {
        self::$feedFileCache = [];
    }

    public function invalidateDynamicCache(): void
    {
        $this->requestDynamicIndex = null;
        try {
            Cache::store('redis_volatile')->forget(self::DYNAMIC_INDEX_CACHE_KEY);
        } catch (\Throwable) {
            // 忽略缓存不可用，避免影响写库主流程
        }
    }

    public function isAllowlisted(?string $ip): bool
    {
        $normalized = $this->normalizeIp($ip);
        if ($normalized === null) {
            return false;
        }

        return IpAllowlistMatcher::matchesAny($normalized, $this->protectedNetworks());
    }

    public function isProtectedOrOverbroad(string $target): bool
    {
        $parsed = $this->parseTarget($target);
        if ($parsed === null) {
            return true;
        }

        return $this->targetIntersectsProtectedNetwork($parsed['target'], null);
    }

    /**
     * @return list<string>
     */
    private function protectedNetworks(): array
    {
        $configured = array_merge(
            (array) config('security_access.ip_block.allowlist', []),
            (array) config('trustedproxy.proxies', [])
        );

        $filtered = [];
        foreach ($configured as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            $trimmed = trim($entry);
            if ($trimmed === '' || $trimmed === '*' || $trimmed === '**') {
                continue;
            }
            $filtered[] = $trimmed;
        }

        return array_values(array_unique(array_merge(
            self::PROTECTED_SPECIAL_NETWORKS,
            self::CLOUDFLARE_ORIGIN_NETWORKS,
            $filtered
        )));
    }

    private function targetIntersectsProtectedNetwork(string $target, ?string $operatorIp): bool
    {
        $targetIp = explode('/', $target, 2)[0];
        $protected = $this->protectedNetworks();
        if ($operatorIp !== null) {
            $protected[] = $operatorIp;
        }

        foreach ($protected as $network) {
            if (IpAllowlistMatcher::matches(explode('/', $network, 2)[0], $target)
                || IpAllowlistMatcher::matches($targetIp, $network)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 检查 IP 是否命中危险拦截。
     *
     * @return array{blocked: bool, source: string, reason: string, target: string, block_id: int|null}|null
     */
    public function inspect(?string $ip): ?array
    {
        $normalized = $this->normalizeIp($ip);
        if ($normalized === null || $this->isAllowlisted($normalized)) {
            return null;
        }

        // Layer 1：OPcache 静态威胁库（亚微秒，0 RTT）
        $feedHit = $this->matchStaticFeed($normalized);
        if ($feedHit !== null) {
            return $feedHit;
        }

        // Layer 2：redis_volatile 单键动态临时封禁（自动过期）
        $tempHit = $this->matchTempBan($normalized);
        if ($tempHit !== null) {
            $this->recordHitBuffer($tempHit['block_id']);

            return $tempHit;
        }

        // Layer 3：缓存的持久化黑名单索引（精确 IP + IPv4 二分 + IPv6 CIDR）
        $dynamicHit = $this->matchDynamicIndex($normalized);
        if ($dynamicHit !== null) {
            $this->recordHitBuffer($dynamicHit['block_id']);

            return $dynamicHit;
        }

        return null;
    }

    /**
     * 添加或更新持久化 IP / CIDR 封禁。
     */
    public function blockTarget(
        string $rawTarget,
        string $source = SecurityIpBlock::SOURCE_MANUAL,
        string $reason = '',
        ?CarbonInterface $expiresAt = null,
        ?int $createdBy = null,
        bool $syncToEdge = false,
        ?string $operatorIp = null,
    ): SecurityIpBlock {
        $parsed = $this->parseTarget($rawTarget);
        if ($parsed === null) {
            throw new BusinessException('请输入合法的 IP 地址或 CIDR 网段（IPv4 前缀至少 /16，IPv6 前缀至少 /48）', 42200, 422);
        }

        if ($this->targetIntersectsProtectedNetwork($parsed['target'], $operatorIp)) {
            throw new BusinessException('目标 IP 位于安全白名单中，禁止封禁以免自锁', 42200, 422);
        }

        $hash = SecurityIpBlock::buildHash($parsed['match_type'], $parsed['target']);
        $cleanReason = mb_substr(trim($reason), 0, 255);
        $enabledDestinations = $syncToEdge
            ? array_values(array_filter(
                ['safeline', 'cloudflare'],
                static fn (string $destination): bool => (bool) config('security_access.edge_sync.'.$destination.'.enabled', false)
            ))
            : [];
        $initialEdgeStatus = null;
        if ($enabledDestinations !== []) {
            $nowText = now()->toDateTimeString();
            $initialEdgeStatus = [];
            foreach ($enabledDestinations as $destination) {
                $initialEdgeStatus[$destination] = [
                    'status' => 'pending',
                    'synced_at' => null,
                    'message' => null,
                    'updated_at' => $nowText,
                ];
            }
        }

        $block = SecurityIpBlock::query()->updateOrCreate(
            ['target_hash' => $hash],
            [
                'match_type' => $parsed['match_type'],
                'target' => $parsed['target'],
                'source' => $source,
                'reason' => $cleanReason,
                'status' => 1,
                'expires_at' => $expiresAt,
                'created_by' => $createdBy,
                'edge_sync_generation' => $enabledDestinations !== [] ? (string) Str::uuid() : null,
                'edge_sync_status' => $initialEdgeStatus,
                'edge_synced_at' => null,
            ]
        );

        if ($parsed['match_type'] === SecurityIpBlock::TYPE_IP && $expiresAt !== null && $expiresAt->isFuture()) {
            $ttl = max(1, (int) now()->diffInSeconds($expiresAt, false));
            $this->putTempBan($parsed['target'], $source, $cleanReason, $ttl, (int) $block->id);
        }

        $this->invalidateDynamicCache();

        if ($enabledDestinations !== []) {
            foreach ($enabledDestinations as $destination) {
                try {
                    SyncBlockedIpToEdgeJob::dispatch($parsed['target'], $cleanReason, (int) $block->id, $destination, $block->edge_sync_generation)->afterCommit();
                } catch (\Throwable $exception) {
                    Log::warning('[安全封禁] 无法派发边缘同步', [
                        'block_id' => $block->id, 'destination' => $destination, 'exception' => $exception::class,
                    ]);
                    $states = is_array($block->edge_sync_status) ? $block->edge_sync_status : [];
                    $states[$destination] = [
                        'status' => 'dispatch_failed',
                        'synced_at' => null,
                        'message' => mb_substr($exception->getMessage(), 0, 255),
                        'updated_at' => now()->toDateTimeString(),
                    ];
                    $block->forceFill(['edge_sync_status' => $states, 'edge_synced_at' => null])->save();
                }
            }
        }

        return $block;
    }

    /**
     * 解封指定 IP / CIDR（同时清理临时封禁键与动态索引缓存）。
     */
    public function unblockTarget(string $rawTarget): bool
    {
        $parsed = $this->parseTarget($rawTarget);
        if ($parsed === null) {
            return false;
        }

        $hash = SecurityIpBlock::buildHash($parsed['match_type'], $parsed['target']);
        $updated = SecurityIpBlock::query()
            ->where('target_hash', $hash)
            ->update(['status' => 0]);

        if ($parsed['match_type'] === SecurityIpBlock::TYPE_IP) {
            $this->forgetTempBan($parsed['target']);
        }

        $this->invalidateDynamicCache();

        return $updated > 0;
    }

    public function unblockById(int $id): bool
    {
        $block = SecurityIpBlock::query()->find($id);
        if (! $block instanceof SecurityIpBlock) {
            return false;
        }

        $block->update(['status' => 0]);

        if ($block->match_type === SecurityIpBlock::TYPE_IP) {
            $this->forgetTempBan($block->target);
        }

        $this->invalidateDynamicCache();

        return true;
    }

    public function clearTempBan(string $ip): void
    {
        $normalized = $this->normalizeIp($ip);
        if ($normalized !== null) {
            $this->forgetTempBan($normalized);
        }
    }

    /**
     * 记录一次安全威胁事件；在滑动窗口内达到阈值后自动晋升为临时 IP 封禁并异步回推边缘 WAF。
     */
    public function recordThreatEvent(
        ?string $ip,
        string $source,
        string $reason,
        int $threshold,
        int $windowSeconds,
        int $banSeconds,
    ): bool {
        $normalized = $this->normalizeIp($ip);
        if ($normalized === null || $this->isAllowlisted($normalized) || $threshold <= 0) {
            return false;
        }

        $windowKey = self::THREAT_WINDOW_PREFIX.sha1($source.'|'.$normalized);
        $count = 1;

        try {
            $store = Cache::store('redis_volatile');
            $existing = $store->get($windowKey);
            $count = is_numeric($existing) ? ((int) $existing + 1) : 1;
            $store->put($windowKey, $count, now()->addSeconds(max(10, $windowSeconds)));
        } catch (\Throwable) {
            return false;
        }

        if ($count < $threshold) {
            return false;
        }

        $ttl = max(60, $banSeconds);
        $expiresAt = now()->addSeconds($ttl);

        try {
            $block = $this->blockTarget(
                rawTarget: $normalized,
                source: $source,
                reason: $reason,
                expiresAt: $expiresAt,
                createdBy: null,
                syncToEdge: true,
            );
            $this->putTempBan($normalized, $source, $reason, $ttl, (int) $block->id);
        } catch (\Throwable $exception) {
            // 即使 DB 短暂不可用，也确保临时封禁立即在内存/Redis 生效
            $this->putTempBan($normalized, $source, $reason, $ttl, null);
            Log::warning('[security:ip-block] 自动封禁落库失败，已写入临时封禁缓存', [
                'source' => $source,
                'message' => $exception->getMessage(),
            ]);
        }

        return true;
    }

    public function recordWafHit(?string $ip, string $ruleName, string $severity): bool
    {
        if (! (bool) config('security_access.ip_block.waf_auto_ban_enabled', true)) {
            return false;
        }

        if (! in_array(strtolower(trim($severity)), ['high', 'critical'], true)) {
            return false;
        }

        return $this->recordThreatEvent(
            ip: $ip,
            source: SecurityIpBlock::SOURCE_WAF,
            reason: 'WAF 高危规则连续命中：'.$ruleName,
            threshold: (int) config('security_access.ip_block.waf_auto_ban_threshold', 3),
            windowSeconds: (int) config('security_access.ip_block.waf_auto_ban_window_seconds', 600),
            banSeconds: (int) config('security_access.ip_block.waf_auto_ban_duration_seconds', 86400),
        );
    }

    public function recordEmailBanHit(?string $ip): bool
    {
        if (! (bool) config('security_access.email_ban.auto_ban_ip_enabled', true)) {
            return false;
        }

        return $this->recordThreatEvent(
            ip: $ip,
            source: SecurityIpBlock::SOURCE_EMAIL_BAN,
            reason: '连续使用黑名单邮箱触发认证请求',
            threshold: (int) config('security_access.email_ban.auto_ban_ip_threshold', 5),
            windowSeconds: (int) config('security_access.email_ban.auto_ban_ip_window_seconds', 600),
            banSeconds: (int) config('security_access.email_ban.auto_ban_ip_duration_seconds', 86400),
        );
    }

    /**
     * 将缓冲在 redis_volatile 中的拦截命中次数批量刷回 MySQL。
     */
    public function flushHitCounts(): int
    {
        try {
            $store = Cache::store('redis_volatile');
            $buffer = $store->get(self::HIT_BUFFER_KEY);
            if (! is_array($buffer) || $buffer === []) {
                return 0;
            }
            $store->forget(self::HIT_BUFFER_KEY);
        } catch (\Throwable) {
            return 0;
        }

        $updatedRows = 0;
        $now = now();
        foreach ($buffer as $blockId => $delta) {
            $id = (int) $blockId;
            $inc = (int) $delta;
            if ($id <= 0 || $inc <= 0) {
                continue;
            }

            $affected = SecurityIpBlock::query()
                ->where('id', $id)
                ->update([
                    'hit_count' => DB::raw('hit_count + '.(int) $inc),
                    'last_hit_at' => $now,
                ]);
            if ($affected > 0) {
                $updatedRows++;
            }
        }

        return $updatedRows;
    }

    /**
     * 离线编译静态 OPcache 危险 IP/CIDR 威胁库文件（原子 rename 替换）。
     *
     * @param  iterable<string>  $rawLines
     * @return array{exact_count: int, ipv4_cidr_count: int, ipv6_cidr_count: int, path: string}
     */
    public function compileFeedFile(iterable $rawLines, ?string $outputPath = null): array
    {
        $exact = [];
        $ipv4Ranges = [];
        $ipv6Cidrs = [];

        foreach ($rawLines as $line) {
            $cleaned = trim(preg_replace('/[#;].*$/', '', (string) $line) ?? '');
            if ($cleaned === '') {
                continue;
            }

            $parsed = $this->parseTarget($cleaned);
            if ($parsed === null || $this->isProtectedOrOverbroad($parsed['target'])) {
                continue;
            }

            if ($parsed['match_type'] === SecurityIpBlock::TYPE_IP) {
                $exact[$parsed['target']] = true;

                continue;
            }

            $range = $this->ipv4CidrToRange($parsed['target']);
            if ($range !== null) {
                $ipv4Ranges[$range['start'].':'.$range['end']] = [
                    'start' => $range['start'],
                    'end' => $range['end'],
                    'target' => $parsed['target'],
                ];
            } else {
                $ipv6Cidrs[$parsed['target']] = $parsed['target'];
            }
        }

        $sortedIpv4 = array_values($ipv4Ranges);
        $sortedIpv4 = $this->indexIpv4Ranges($sortedIpv4);

        $payload = [
            'generated_at' => now()->toIso8601String(),
            'exact' => $exact,
            'ipv4_ranges' => $sortedIpv4,
            'ipv6_cidrs' => array_values($ipv6Cidrs),
        ];

        $path = $outputPath ?? (string) config('security_access.ip_ban_feed_path');
        $directory = dirname($path);
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $export = "<?php\n\n// Auto-generated static dangerous IP feed (OPcache O(1)/O(log N) lookup).\nreturn "
            .var_export($payload, true).";\n";

        $tmpPath = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        file_put_contents($tmpPath, $export, LOCK_EX);
        rename($tmpPath, $path);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        unset(self::$feedFileCache[$path]);

        return [
            'exact_count' => count($exact),
            'ipv4_cidr_count' => count($sortedIpv4),
            'ipv6_cidr_count' => count($ipv6Cidrs),
            'path' => $path,
        ];
    }

    /**
     * @return array{match_type: string, target: string}|null
     */
    public function parseTarget(string $raw): ?array
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > 64) {
            return null;
        }

        if (! str_contains($trimmed, '/')) {
            $normalizedIp = $this->normalizeIp($trimmed);

            return $normalizedIp === null
                ? null
                : ['match_type' => SecurityIpBlock::TYPE_IP, 'target' => $normalizedIp];
        }

        [$subnet, $bitsRaw] = explode('/', $trimmed, 2);
        if (! preg_match('/\A[0-9]+\z/', trim($bitsRaw))) {
            return null;
        }

        $normalizedSubnet = $this->normalizeIp($subnet);
        $bits = (int) trim($bitsRaw);
        if ($normalizedSubnet !== null && ! str_contains($normalizedSubnet, ':') && str_contains($subnet, ':')) {
            // 任何前缀 < 96 的 IPv4-mapped IPv6 CIDR（如 ::ffff:0:0/95）都会覆盖全量 IPv4 映射空间，直接拒绝
            if ($bits < 96) {
                return null;
            }
            $bits -= 96;
            if ($bits === 0) {
                return null;
            }
        }
        if ($normalizedSubnet === null) {
            return null;
        }

        $bin = @inet_pton($normalizedSubnet);
        if ($bin === false) {
            return null;
        }

        $maxBits = strlen($bin) * 8;
        $minBits = $maxBits === 32 ? self::MIN_IPV4_CIDR_PREFIX : self::MIN_IPV6_CIDR_PREFIX;
        if ($bits < $minBits || $bits > $maxBits) {
            return null;
        }

        return [
            'match_type' => SecurityIpBlock::TYPE_CIDR,
            'target' => $normalizedSubnet.'/'.$bits,
        ];
    }

    public function normalizeIp(?string $ip): ?string
    {
        if (! is_string($ip)) {
            return null;
        }

        return IpAllowlistMatcher::normalizeIp($ip);
    }

    /**
     * @return array{blocked: bool, source: string, reason: string, target: string, block_id: int|null}|null
     */
    private function matchStaticFeed(string $ip): ?array
    {
        $path = trim((string) config('security_access.ip_ban_feed_path', ''));
        if ($path === '' || ! is_file($path)) {
            return null;
        }

        $mtime = (int) (@filemtime($path) ?: 0);
        if (! isset(self::$feedFileCache[$path]) || self::$feedFileCache[$path]['mtime'] !== $mtime) {
            $loaded = require $path;
            if (is_array($loaded)) {
                foreach (array_keys((array) ($loaded['exact'] ?? [])) as $address) {
                    $normalizedAddress = $this->normalizeIp((string) $address);
                    if ($normalizedAddress !== null) {
                        $loaded['exact'][$normalizedAddress] = true;
                    }
                }
                $ranges = (array) ($loaded['ipv4_ranges'] ?? []);
                foreach ((array) ($loaded['ipv6_cidrs'] ?? []) as $cidr) {
                    $parsed = $this->parseTarget((string) $cidr);
                    $range = $this->ipv4CidrToRange($parsed['target'] ?? '');
                    if ($range !== null) {
                        $ranges[] = $range + ['target' => $parsed['target']];
                    }
                }
                $loaded['ipv4_ranges'] = $this->indexIpv4Ranges($ranges);
            }
            self::$feedFileCache[$path] = [
                'mtime' => $mtime,
                'data' => is_array($loaded) ? $loaded : [],
            ];
        }

        $data = self::$feedFileCache[$path]['data'];
        if (isset($data['exact'][$ip]) && $data['exact'][$ip] === true) {
            return [
                'blocked' => true,
                'source' => SecurityIpBlock::SOURCE_FEED,
                'reason' => '命中静态危险 IP 威胁库',
                'target' => $ip,
                'block_id' => null,
            ];
        }

        if (str_contains($ip, ':')) {
            $cidrs = is_array($data['ipv6_cidrs'] ?? null) ? $data['ipv6_cidrs'] : [];
            foreach ($cidrs as $cidr) {
                if (is_string($cidr) && IpAllowlistMatcher::matches($ip, $cidr)) {
                    return [
                        'blocked' => true,
                        'source' => SecurityIpBlock::SOURCE_FEED,
                        'reason' => '命中静态危险 IPv6 网段威胁库',
                        'target' => $cidr,
                        'block_id' => null,
                    ];
                }
            }

            return null;
        }

        $ipInt = $this->ipv4ToUnsignedInt($ip);
        $ranges = is_array($data['ipv4_ranges'] ?? null) ? $data['ipv4_ranges'] : [];
        if ($ipInt !== null && $ranges !== []) {
            $matched = $this->binarySearchIpv4Range($ranges, $ipInt);
            if ($matched !== null) {
                return [
                    'blocked' => true,
                    'source' => SecurityIpBlock::SOURCE_FEED,
                    'reason' => '命中静态危险 IPv4 网段威胁库',
                    'target' => (string) ($matched['target'] ?? $ip),
                    'block_id' => null,
                ];
            }
        }

        return null;
    }

    /**
     * @return array{blocked: bool, source: string, reason: string, target: string, block_id: int|null}|null
     */
    private function matchTempBan(string $ip): ?array
    {
        try {
            $record = Cache::store('redis_volatile')->get(self::TEMP_BAN_PREFIX.sha1($ip));
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($record)) {
            return null;
        }

        return [
            'blocked' => true,
            'source' => (string) ($record['source'] ?? SecurityIpBlock::SOURCE_WAF),
            'reason' => (string) ($record['reason'] ?? '临时危险 IP 拦截'),
            'target' => $ip,
            'block_id' => isset($record['block_id']) && is_int($record['block_id']) ? $record['block_id'] : null,
        ];
    }

    /**
     * @return array{blocked: bool, source: string, reason: string, target: string, block_id: int|null}|null
     */
    private function matchDynamicIndex(string $ip): ?array
    {
        $index = $this->loadDynamicIndex();
        $nowTs = time();

        if (isset($index['exact'][$ip])) {
            $entry = $index['exact'][$ip];
            if ($entry['expires_ts'] === null || $entry['expires_ts'] > $nowTs) {
                return [
                    'blocked' => true,
                    'source' => (string) $entry['source'],
                    'reason' => (string) $entry['reason'],
                    'target' => $ip,
                    'block_id' => (int) $entry['id'],
                ];
            }
        }

        if (str_contains($ip, ':')) {
            foreach ($index['ipv6_cidrs'] as $entry) {
                if (($entry['expires_ts'] === null || $entry['expires_ts'] > $nowTs)
                    && IpAllowlistMatcher::matches($ip, (string) $entry['target'])) {
                    return [
                        'blocked' => true,
                        'source' => (string) $entry['source'],
                        'reason' => (string) $entry['reason'],
                        'target' => (string) $entry['target'],
                        'block_id' => (int) $entry['id'],
                    ];
                }
            }

            return null;
        }

        $ipInt = $this->ipv4ToUnsignedInt($ip);
        if ($ipInt !== null && $index['ipv4_ranges'] !== []) {
            $matched = $this->binarySearchIpv4Range($index['ipv4_ranges'], $ipInt, $nowTs);
            if ($matched !== null) {
                return [
                    'blocked' => true,
                    'source' => (string) $matched['source'],
                    'reason' => (string) $matched['reason'],
                    'target' => (string) $matched['target'],
                    'block_id' => (int) $matched['id'],
                ];
            }
        }

        return null;
    }

    /**
     * @return array{exact: array<string, array<string, mixed>>, ipv4_ranges: list<array<string, mixed>>, ipv6_cidrs: list<array<string, mixed>>}
     */
    private function loadDynamicIndex(): array
    {
        if ($this->requestDynamicIndex !== null) {
            return $this->requestDynamicIndex;
        }

        try {
            $cached = Cache::store('redis_volatile')->get(self::DYNAMIC_INDEX_CACHE_KEY);
            if (is_array($cached) && isset($cached['exact'], $cached['ipv4_ranges'], $cached['ipv6_cidrs'])) {
                return $this->requestDynamicIndex = $cached;
            }
        } catch (\Throwable) {
            // 缓存不可用时安全降级为空，不阻塞热路径去压垮 DB
            return $this->requestDynamicIndex = ['exact' => [], 'ipv4_ranges' => [], 'ipv6_cidrs' => []];
        }

        $index = ['exact' => [], 'ipv4_ranges' => [], 'ipv6_cidrs' => []];

        try {
            $rows = SecurityIpBlock::query()
                ->active()
                ->select(['id', 'match_type', 'target', 'source', 'reason', 'expires_at'])
                ->get();

            foreach ($rows as $row) {
                $expiresTs = $row->expires_at?->getTimestamp();
                $meta = [
                    'id' => (int) $row->id,
                    'target' => (string) $row->target,
                    'source' => (string) $row->source,
                    'reason' => (string) $row->reason,
                    'expires_ts' => $expiresTs,
                ];

                $parsed = $this->parseTarget((string) $row->target);
                if ($parsed === null) {
                    continue;
                }
                if ($parsed['match_type'] === SecurityIpBlock::TYPE_IP) {
                    $index['exact'][$parsed['target']] = $meta;

                    continue;
                }

                $range = $this->ipv4CidrToRange($parsed['target']);
                if ($range !== null) {
                    $index['ipv4_ranges'][] = array_merge($meta, $range);
                } else {
                    $index['ipv6_cidrs'][] = $meta;
                }
            }

            $index['ipv4_ranges'] = $this->indexIpv4Ranges($index['ipv4_ranges']);
            Cache::store('redis_volatile')->put(
                self::DYNAMIC_INDEX_CACHE_KEY,
                $index,
                now()->addSeconds(self::DYNAMIC_INDEX_TTL_SECONDS)
            );
        } catch (\Throwable) {
            // 首次迁移前或 DB 异常时 fail-open
        }

        return $this->requestDynamicIndex = $index;
    }

    private function putTempBan(string $ip, string $source, string $reason, int $ttlSeconds, ?int $blockId): void
    {
        try {
            Cache::store('redis_volatile')->put(
                self::TEMP_BAN_PREFIX.sha1($ip),
                [
                    'source' => $source,
                    'reason' => $reason,
                    'block_id' => $blockId,
                ],
                now()->addSeconds(max(1, $ttlSeconds))
            );
        } catch (\Throwable) {
            // 忽略缓存写入失败
        }
    }

    private function forgetTempBan(string $ip): void
    {
        try {
            Cache::store('redis_volatile')->forget(self::TEMP_BAN_PREFIX.sha1($ip));
        } catch (\Throwable) {
            // 忽略
        }
    }

    private function recordHitBuffer(?int $blockId): void
    {
        if ($blockId === null || $blockId <= 0) {
            return;
        }

        try {
            $store = Cache::store('redis_volatile');
            $buffer = (array) $store->get(self::HIT_BUFFER_KEY, []);
            $buffer[$blockId] = ((int) ($buffer[$blockId] ?? 0)) + 1;
            $store->put(self::HIT_BUFFER_KEY, $buffer, now()->addMinutes(10));
        } catch (\Throwable) {
            // 忽略计数缓冲失败
        }
    }

    private function ipv4ToUnsignedInt(string $ip): ?int
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }

        $long = ip2long($ip);
        if ($long === false) {
            return null;
        }

        return (int) sprintf('%u', $long);
    }

    /**
     * @return array{start: int, end: int}|null
     */
    private function ipv4CidrToRange(string $cidr): ?array
    {
        if (! str_contains($cidr, '/')) {
            return null;
        }

        [$subnet, $bitsRaw] = explode('/', $cidr, 2);
        $ipInt = $this->ipv4ToUnsignedInt(trim($subnet));
        if ($ipInt === null || ! preg_match('/\A[0-9]+\z/', trim($bitsRaw))) {
            return null;
        }

        $bits = (int) trim($bitsRaw);
        if ($bits < 1 || $bits > 32) {
            return null;
        }

        $hostBits = 32 - $bits;
        $mask = (0xFFFFFFFF << $hostBits) & 0xFFFFFFFF;
        $start = $ipInt & $mask;
        $end = $start | ((1 << $hostBits) - 1);

        return ['start' => $start, 'end' => $end];
    }

    private function indexIpv4Ranges(array $ranges): array
    {
        usort($ranges, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $maxEnd = 0;
        foreach ($ranges as &$range) {
            $maxEnd = max($maxEnd, $range['end']);
            $range['max_end'] = $maxEnd;
        }

        return $ranges;
    }

    /**
     * 对按 start 升序的 IPv4 区间执行二分查找（并向前回扫处理重叠网段）。
     *
     * @param  list<array<string, mixed>>  $ranges
     * @return array<string, mixed>|null
     */
    private function binarySearchIpv4Range(array $ranges, int $ipInt, ?int $nowTs = null): ?array
    {
        $low = 0;
        $high = count($ranges) - 1;
        $candidate = -1;

        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            if ($ranges[$mid]['start'] <= $ipInt) {
                $candidate = $mid;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        for ($i = $candidate; $i >= 0; $i--) {
            $range = $ranges[$i];
            if ($range['end'] >= $ipInt) {
                $expiresTs = $range['expires_ts'] ?? null;
                if ($nowTs === null || $expiresTs === null || $expiresTs > $nowTs) {
                    return $range;
                }
            }
            if (($range['max_end'] ?? PHP_INT_MAX) < $ipInt) {
                break;
            }
        }

        return null;
    }
}
