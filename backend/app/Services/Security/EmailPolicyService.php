<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Exceptions\BusinessException;
use App\Models\ApiKey;
use App\Models\SecurityEmailBlock;
use App\Models\User;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Support\EmailCanonicalizer;
use App\Support\SqlLike;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 邮箱准入策略与高性能黑名单彻底禁封服务。
 *
 * 1. 高性能邮箱黑名单（0 SQL 热路径）：
 *    - Layer 1：OPcache 静态 PHP 哈希表（bootstrap/cache/banned_emails_feeds.php），亚微秒 O(1) isset()；
 *    - Layer 2：redis_volatile 缓存的动态黑名单（exact / canonical / domain 含父域逐级匹配）。
 * 2. 彻底封禁联动：
 *    - 拉黑时立即事务停用全部匹配存量账号（status=0）、吊销全部 Sanctum Token、
 *      自增 api_access_version 并禁用所有 ApiKey、记录审计日志。
 * 3. 邮箱后缀白名单 + 防并发 Gmail 马甲：
 *    - 精确匹配白名单域名、可选禁用 + 子地址与 Gmail 本地部点号/双引号；
 *    - 借助 users.canonical_email 索引 + Cache::lock 防止同源 Gmail 并发注册马甲。
 */
class EmailPolicyService
{
    public const BANNED_ERROR_CODE = 40308;

    public const POLICY_REJECTED_ERROR_CODE = 42200;

    private const DYNAMIC_INDEX_CACHE_KEY = 'sec:email:dynamic_index:v1';

    private const DYNAMIC_INDEX_TTL_SECONDS = 300;

    /** @var array<string, array{mtime: int, map: array<string, bool>}> */
    private static array $feedFileCache = [];

    /** @var array{exact: array<string, array<string, mixed>>, canonical: array<string, array<string, mixed>>, domain: array<string, array<string, mixed>>}|null */
    private ?array $requestDynamicIndex = null;

    public function __construct(
        private readonly SettingService $settings,
        private readonly IpBlockService $ipBlocks,
        private readonly OperationLogService $operationLogs,
    ) {}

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
            // 忽略缓存清理异常
        }
    }

    /**
     * @return array{
     *     email_domain_whitelist_enabled: bool,
     *     email_domain_whitelist: list<string>,
     *     email_block_plus_alias: bool,
     *     email_block_gmail_dots: bool
     * }
     */
    public function whitelistConfig(): array
    {
        return $this->settings->getEmailAccessPolicyConfig();
    }

    /**
     * 快速判定邮箱是否命中永久/动态黑名单（0 SQL 热路径）。
     */
    public function isBanned(?string $email): bool
    {
        return $this->inspectBan($email) !== null;
    }

    /**
     * @return array{source: string, match_type: string, pattern: string, reason: string}|null
     */
    public function inspectBan(?string $email): ?array
    {
        $normalized = EmailCanonicalizer::normalize($email);
        $canonical = EmailCanonicalizer::canonical($email);
        if ($normalized === null || $canonical === null) {
            return null;
        }

        // Layer 1：OPcache 静态威胁库（亚微秒 O(1) isset 查找）
        $feedMap = $this->loadStaticFeedMap();
        if (isset($feedMap[$canonical]) && $feedMap[$canonical] === true) {
            return [
                'source' => SecurityEmailBlock::SOURCE_FEED,
                'match_type' => SecurityEmailBlock::TYPE_CANONICAL,
                'pattern' => $canonical,
                'reason' => '命中永久封禁邮箱威胁库',
            ];
        }

        // Layer 2：动态黑名单索引（exact / canonical / domain 含父域）
        $index = $this->loadDynamicIndex();
        $nowTs = time();

        if (isset($index['exact'][$normalized])) {
            $entry = $index['exact'][$normalized];
            if ($entry['expires_ts'] === null || $entry['expires_ts'] > $nowTs) {
                return [
                    'source' => (string) $entry['source'],
                    'match_type' => SecurityEmailBlock::TYPE_EXACT,
                    'pattern' => $normalized,
                    'reason' => (string) $entry['reason'],
                ];
            }
        }

        if (isset($index['canonical'][$canonical])) {
            $entry = $index['canonical'][$canonical];
            if ($entry['expires_ts'] === null || $entry['expires_ts'] > $nowTs) {
                return [
                    'source' => (string) $entry['source'],
                    'match_type' => SecurityEmailBlock::TYPE_CANONICAL,
                    'pattern' => $canonical,
                    'reason' => (string) $entry['reason'],
                ];
            }
        }

        $domain = EmailCanonicalizer::extractDomain($normalized);
        foreach (EmailCanonicalizer::domainHierarchy($domain) as $candidateDomain) {
            if (isset($index['domain'][$candidateDomain])) {
                $entry = $index['domain'][$candidateDomain];
                if ($entry['expires_ts'] === null || $entry['expires_ts'] > $nowTs) {
                    return [
                        'source' => (string) $entry['source'],
                        'match_type' => SecurityEmailBlock::TYPE_DOMAIN,
                        'pattern' => $candidateDomain,
                        'reason' => (string) $entry['reason'],
                    ];
                }
            }
        }

        return null;
    }

    /**
     * 断言邮箱未被黑名单封禁；若命中则抛 40308，并联动记录 IP 撞黑名单次数。
     */
    public function assertNotBanned(?string $email, ?string $ip = null): void
    {
        if ($email === null || trim($email) === '') {
            return;
        }

        if ($this->isBanned($email)) {
            $this->ipBlocks->recordEmailBanHit($ip);

            throw new BusinessException('该邮箱已被永久封禁，无法注册或登录', self::BANNED_ERROR_CODE, 403);
        }
    }

    /**
     * 新注册 / 绑定新邮箱 / 换绑新邮箱的统一准入校验：
     * 1. 优先校验邮箱黑名单；
     * 2. 若开启邮箱后缀白名单，执行精确域名匹配、+ 子地址拦截、Gmail 点号/引号拦截；
     * 3. 校验 Gmail 同源 canonical_email 是否已被存量账号占用（可选并发锁保护）。
     *
     * @return Lock|null 若 $acquireLock 为 true 且为 Gmail，返回需由调用方释放的锁
     */
    public function assertNewEmailAllowed(
        string $email,
        ?string $ip = null,
        ?int $ignoreUserId = null,
        bool $acquireLock = false,
    ): ?Lock {
        $this->assertNotBanned($email, $ip);

        $trimmed = trim($email);
        if ($trimmed === '' || strlen($trimmed) > 254 || substr_count($trimmed, '@') !== 1
            || filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
            throw new BusinessException('请输入正确的邮箱地址', self::POLICY_REJECTED_ERROR_CODE, 422);
        }

        $config = $this->whitelistConfig();
        $domain = EmailCanonicalizer::extractDomain($trimmed);
        $canonical = EmailCanonicalizer::canonical($trimmed);

        if ($domain === null || $canonical === null) {
            throw new BusinessException('请输入正确的邮箱地址', self::POLICY_REJECTED_ERROR_CODE, 422);
        }

        if ($config['email_domain_whitelist_enabled']) {
            $allowedDomains = $config['email_domain_whitelist'];
            if ($allowedDomains === [] || ! in_array($domain, $allowedDomains, true)) {
                throw new BusinessException(
                    '当前仅支持以下邮箱后缀：'.implode('、', $allowedDomains),
                    self::POLICY_REJECTED_ERROR_CODE,
                    422
                );
            }

            if ($config['email_block_plus_alias'] && EmailCanonicalizer::hasPlusAlias($trimmed)) {
                throw new BusinessException('不支持包含 + 别名的邮箱地址', self::POLICY_REJECTED_ERROR_CODE, 422);
            }

            if ($config['email_block_gmail_dots']
                && in_array($domain, ['gmail.com', 'googlemail.com'], true)
                && (EmailCanonicalizer::hasLocalDot($trimmed) || EmailCanonicalizer::hasQuotedLocal($trimmed))) {
                throw new BusinessException('Gmail 邮箱不支持使用点号或引号变体注册', self::POLICY_REJECTED_ERROR_CODE, 422);
            }
        }

        // Gmail 同源防马甲去重：走 users.canonical_email 索引，避免全表扫描
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $lock = null;
            if ($acquireLock) {
                $lock = Cache::lock('sec:email:gmail_dedup:'.sha1($canonical), 10);
                if (! $lock->get()) {
                    throw new BusinessException('注册请求处理中，请稍后重试', 42900, 429);
                }
            }

            try {
                $exists = User::query()
                    ->where('canonical_email', $canonical)
                    ->when($ignoreUserId !== null, fn ($query) => $query->where('id', '!=', $ignoreUserId))
                    ->exists();

                if ($exists) {
                    throw new BusinessException('该邮箱已被注册', self::POLICY_REJECTED_ERROR_CODE, 422);
                }
            } catch (\Throwable $exception) {
                $lock?->release();

                throw $exception;
            }

            return $lock;
        }

        return null;
    }

    /**
     * 拉黑单个邮箱或整域，并立即联动封杀所有关联存量账号。
     *
     * @return array{block: SecurityEmailBlock, disabled_users: int, revoked_tokens: int, disabled_api_keys: int}
     */
    public function ban(
        string $rawTarget,
        string $matchType = SecurityEmailBlock::TYPE_CANONICAL,
        string $source = SecurityEmailBlock::SOURCE_MANUAL,
        string $reason = '',
        ?CarbonInterface $expiresAt = null,
        ?int $createdBy = null,
        bool $enforceExistingUsers = true,
    ): array {
        $type = strtolower(trim($matchType));
        if (! in_array($type, [
            SecurityEmailBlock::TYPE_EXACT,
            SecurityEmailBlock::TYPE_CANONICAL,
            SecurityEmailBlock::TYPE_DOMAIN,
        ], true)) {
            throw new BusinessException('不支持的黑名单匹配类型', 42200, 422);
        }

        $pattern = match ($type) {
            SecurityEmailBlock::TYPE_DOMAIN => EmailCanonicalizer::normalizeDomain($rawTarget),
            SecurityEmailBlock::TYPE_EXACT => EmailCanonicalizer::normalize($rawTarget),
            SecurityEmailBlock::TYPE_CANONICAL => EmailCanonicalizer::canonical($rawTarget),
        };

        if ($pattern === null) {
            throw new BusinessException(
                $type === SecurityEmailBlock::TYPE_DOMAIN ? '请输入合法的邮箱域名' : '请输入合法的邮箱地址',
                42200,
                422
            );
        }

        $hash = SecurityEmailBlock::buildHash($type, $pattern);
        $cleanReason = mb_substr(trim($reason), 0, 255);

        $block = SecurityEmailBlock::query()->updateOrCreate(
            ['pattern_hash' => $hash],
            [
                'match_type' => $type,
                'pattern' => $pattern,
                'source' => $source,
                'reason' => $cleanReason,
                'status' => 1,
                'expires_at' => $expiresAt,
                'created_by' => $createdBy,
            ]
        );

        $this->invalidateDynamicCache();

        $enforcement = ['disabled_users' => 0, 'revoked_tokens' => 0, 'disabled_api_keys' => 0];
        if ($enforceExistingUsers) {
            $enforcement = $this->enforceBanForPattern($type, $pattern, $cleanReason, $createdBy);
        }

        return [
            'block' => $block,
            ...$enforcement,
        ];
    }

    /**
     * 停用指定黑名单条目（不会自动解封已被停用的历史账号，避免误放）。
     */
    public function unbanById(int $id): bool
    {
        $block = SecurityEmailBlock::query()->find($id);
        if (! $block instanceof SecurityEmailBlock) {
            return false;
        }

        $block->update(['status' => 0]);
        $this->invalidateDynamicCache();

        return true;
    }

    /**
     * 扫描全量活跃用户，对命中静态威胁库或动态黑名单的存量账号执行彻底封杀（迁服后必跑）。
     *
     * @return array{scanned: int, disabled_users: int, revoked_tokens: int, disabled_api_keys: int}
     */
    public function enforceAllBannedUsers(?int $operatorAdminId = null): array
    {
        $stats = [
            'scanned' => 0,
            'disabled_users' => 0,
            'revoked_tokens' => 0,
            'disabled_api_keys' => 0,
        ];

        User::query()
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->chunkById(200, function ($users) use (&$stats, $operatorAdminId): void {
                foreach ($users as $user) {
                    $stats['scanned']++;
                    $hit = $this->inspectBan((string) $user->email);
                    if ($hit === null) {
                        continue;
                    }

                    $res = $this->revokeAndDisableUser($user, $hit['reason'] !== '' ? $hit['reason'] : '命中邮箱黑名单', $operatorAdminId);
                    $stats['disabled_users'] += $res['disabled'] ? 1 : 0;
                    $stats['revoked_tokens'] += $res['revoked_tokens'];
                    $stats['disabled_api_keys'] += $res['disabled_api_keys'];
                }
            });

        return $stats;
    }

    /**
     * 回填存量用户的 canonical_email 列（旧站迁服后必跑）。
     */
    public function backfillCanonicalEmails(): int
    {
        $updated = 0;

        User::query()
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->where(function ($query): void {
                $query->whereNull('canonical_email')->orWhere('canonical_email', '');
            })
            ->chunkById(200, function ($users) use (&$updated): void {
                foreach ($users as $user) {
                    $canonical = EmailCanonicalizer::canonical((string) $user->email);
                    if ($canonical === null) {
                        continue;
                    }

                    User::query()
                        ->where('id', (int) $user->id)
                        ->update(['canonical_email' => $canonical]);
                    $updated++;
                }
            });

        return $updated;
    }

    /**
     * 离线编译静态 OPcache 邮箱黑名单哈希表文件（原子 rename 替换）。
     *
     * @param  iterable<string>  $rawLines
     * @return array{count: int, path: string}
     */
    public function compileFeedFile(iterable $rawLines, ?string $outputPath = null): array
    {
        $map = [];

        foreach ($rawLines as $line) {
            $cleaned = trim(preg_replace('/[#;].*$/', '', (string) $line) ?? '');
            if ($cleaned === '') {
                continue;
            }

            // 兼容 CSV/TSV 格式：取首个含 @ 的字段
            $parts = preg_split('/[\s,;]+/', $cleaned) ?: [$cleaned];
            foreach ($parts as $part) {
                if (! str_contains($part, '@')) {
                    continue;
                }
                $canonical = EmailCanonicalizer::canonical($part);
                if ($canonical !== null) {
                    $map[$canonical] = true;
                }
            }
        }

        ksort($map);

        $path = $outputPath ?? (string) config('security_access.email_ban_feed_path');
        $directory = dirname($path);
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $lines = ["<?php\n", "// Auto-generated canonical permanent email ban map (OPcache O(1) isset lookup).\n", "return [\n"];
        foreach ($map as $email => $ignored) {
            $lines[] = '    '.var_export($email, true)." => true,\n";
        }
        $lines[] = "];\n";

        $tmpPath = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        file_put_contents($tmpPath, implode('', $lines), LOCK_EX);
        rename($tmpPath, $path);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        unset(self::$feedFileCache[$path]);

        return [
            'count' => count($map),
            'path' => $path,
        ];
    }

    /**
     * @return array{disabled_users: int, revoked_tokens: int, disabled_api_keys: int}
     */
    private function enforceBanForPattern(string $matchType, string $pattern, string $reason, ?int $operatorAdminId): array
    {
        $query = User::query()->whereNotNull('email')->where('email', '!=', '');

        if ($matchType === SecurityEmailBlock::TYPE_EXACT) {
            $query->where('email', $pattern);
        } elseif ($matchType === SecurityEmailBlock::TYPE_CANONICAL) {
            $query->where(function ($builder) use ($pattern): void {
                $builder->where('canonical_email', $pattern)
                    ->orWhere('email', $pattern);
            });
        } else {
            // 整域匹配：同时覆盖根域与子域，并在循环内用 domainHierarchy 精确二次核对
            $query->where(function ($builder) use ($pattern): void {
                $builder->where('email', 'like', SqlLike::contains('@'.$pattern))
                    ->orWhere('email', 'like', SqlLike::contains('.'.$pattern));
            });
        }

        $stats = ['disabled_users' => 0, 'revoked_tokens' => 0, 'disabled_api_keys' => 0];

        $query->chunkById(100, function ($users) use (&$stats, $matchType, $pattern, $reason, $operatorAdminId): void {
            foreach ($users as $user) {
                if ($matchType === SecurityEmailBlock::TYPE_DOMAIN) {
                    $domain = EmailCanonicalizer::extractDomain((string) $user->email);
                    if (! in_array($pattern, EmailCanonicalizer::domainHierarchy($domain), true)) {
                        continue;
                    }
                }
                $res = $this->revokeAndDisableUser($user, $reason !== '' ? $reason : '邮箱黑名单彻底禁封', $operatorAdminId);
                $stats['disabled_users'] += $res['disabled'] ? 1 : 0;
                $stats['revoked_tokens'] += $res['revoked_tokens'];
                $stats['disabled_api_keys'] += $res['disabled_api_keys'];
            }
        });

        return $stats;
    }

    /**
     * 对单个命中黑名单的存量账号执行全渠道彻底封杀。
     *
     * @return array{disabled: bool, revoked_tokens: int, disabled_api_keys: int}
     */
    private function revokeAndDisableUser(User $user, string $reason, ?int $operatorAdminId): array
    {
        return DB::transaction(function () use ($user, $reason, $operatorAdminId): array {
            $locked = User::query()->lockForUpdate()->find((int) $user->id);
            if (! $locked instanceof User) {
                return ['disabled' => false, 'revoked_tokens' => 0, 'disabled_api_keys' => 0];
            }

            $wasActive = (int) $locked->status === 1;
            $locked->forceFill([
                'status' => 0,
                'api_access_version' => ((int) ($locked->api_access_version ?? 0)) + 1,
            ])->save();

            $revokedTokens = (int) $locked->tokens()->delete();
            $disabledKeys = (int) ApiKey::query()
                ->where('user_id', (int) $locked->id)
                ->where('status', '!=', ApiKey::STATUS_DISABLED)
                ->update(['status' => ApiKey::STATUS_DISABLED]);

            $this->operationLogs->write(
                userId: $operatorAdminId,
                userType: $operatorAdminId !== null ? 'admin' : 'system',
                action: 'security.email_ban.enforce_user',
                module: 'security',
                targetId: (int) $locked->id,
                detail: [
                    'reason' => $reason,
                    'revoked_tokens' => $revokedTokens,
                    'disabled_api_keys' => $disabledKeys,
                ],
                ipAddress: null,
            );

            return [
                'disabled' => $wasActive,
                'revoked_tokens' => $revokedTokens,
                'disabled_api_keys' => $disabledKeys,
            ];
        });
    }

    /**
     * @return array<string, bool>
     */
    private function loadStaticFeedMap(): array
    {
        $path = trim((string) config('security_access.email_ban_feed_path', ''));
        if ($path === '' || ! is_file($path)) {
            return [];
        }

        $mtime = (int) (@filemtime($path) ?: 0);
        if (! isset(self::$feedFileCache[$path]) || self::$feedFileCache[$path]['mtime'] !== $mtime) {
            $loaded = require $path;
            self::$feedFileCache[$path] = [
                'mtime' => $mtime,
                'map' => is_array($loaded) ? $loaded : [],
            ];
        }

        return self::$feedFileCache[$path]['map'];
    }

    /**
     * @return array{exact: array<string, array<string, mixed>>, canonical: array<string, array<string, mixed>>, domain: array<string, array<string, mixed>>}
     */
    private function loadDynamicIndex(): array
    {
        if ($this->requestDynamicIndex !== null) {
            return $this->requestDynamicIndex;
        }

        try {
            $cached = Cache::store('redis_volatile')->get(self::DYNAMIC_INDEX_CACHE_KEY);
            if (is_array($cached) && isset($cached['exact'], $cached['canonical'], $cached['domain'])) {
                return $this->requestDynamicIndex = $cached;
            }
        } catch (\Throwable) {
            // 缓存不可用时从数据库查询实际规则。
        }

        $index = ['exact' => [], 'canonical' => [], 'domain' => []];

        try {
            $rows = SecurityEmailBlock::query()
                ->active()
                ->select(['id', 'match_type', 'pattern', 'source', 'reason', 'expires_at'])
                ->get();
        } catch (QueryException) {
            throw new BusinessException('邮箱准入规则暂不可用，请稍后重试', 50300, 503);
        }

        foreach ($rows as $row) {
            $bucket = match ($row->match_type) {
                SecurityEmailBlock::TYPE_EXACT => 'exact',
                SecurityEmailBlock::TYPE_DOMAIN => 'domain',
                default => 'canonical',
            };

            $index[$bucket][strtolower((string) $row->pattern)] = [
                'id' => (int) $row->id,
                'source' => (string) $row->source,
                'reason' => (string) $row->reason,
                'expires_ts' => $row->expires_at?->getTimestamp(),
            ];
        }

        try {
            Cache::store('redis_volatile')->put(
                self::DYNAMIC_INDEX_CACHE_KEY,
                $index,
                now()->addSeconds(self::DYNAMIC_INDEX_TTL_SECONDS)
            );
        } catch (\Throwable) {
            // 下次请求可继续直接查询数据库。
        }

        return $this->requestDynamicIndex = $index;
    }
}
