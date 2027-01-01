<?php

declare(strict_types=1);

namespace App\Models;

use App\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class Setting extends Model
{
    public $timestamps = false;

    private const TABLE_NAME = 'settings';

    private const ENCRYPTED_PREFIX = 'enc:';

    public const SITE_NAME_CACHE_KEY = 'app:site_name:v1';

    private const CACHE_TTL_SECONDS = 600;

    // 魔方财务搬迁的历史模板里残留的品牌占位（IDC Finance），
    // 展示时统一替换为后台配置的当前站点名（app.name 在启动时被 settings.site_name 覆盖）。
    private const BRAND_PLACEHOLDER_PREFIX = 'IDC Finance';

    private const SENSITIVE_KEYS = [
        'verification_key',
        'email_password',
        'sms_access_key',
        'sms_secret_key',
        'geetest_captcha_key',
        'alipay_private_key',
        'alipay_public_key',
        // AI 网关密钥（group=ai）：只存密文，接口只回 has_value 与掩码
        'provider_api_key',
        // FFraud API Key（group=security）：只存密文，接口只回 has_api_key
        'ffraud_api_key',
    ];

    /**
     * @var array<string, bool>
     */
    private static array $tableExistsCache = [];

    public static function getValue(string $group, string $key, $default = null)
    {
        $values = self::getGroupRawValues($group);

        if (! array_key_exists($key, $values)) {
            return self::normalizeDisplayValue($key, $default);
        }

        return self::normalizeDisplayValue(
            $key,
            self::decodeValue($key, $values[$key])
        );
    }

    public static function setValue(string $group, string $key, $value): void
    {
        $normalizedGroup = trim($group);
        self::writeValue($normalizedGroup, $key, $value);
        self::forgetGroupCache($normalizedGroup);
    }

    /**
     * 批量写入同一分组的多个键值，只清一次缓存。
     *
     * 典型场景：后台保存整组设置、首次把默认配置回填到数据库。
     *
     * @param  array<string, mixed>  $values
     */
    public static function setValues(string $group, array $values): void
    {
        if ($values === []) {
            return;
        }

        $normalizedGroup = trim($group);

        DB::transaction(function () use ($normalizedGroup, $values) {
            foreach ($values as $key => $value) {
                self::writeValue($normalizedGroup, (string) $key, $value);
            }
        });

        self::forgetGroupCache($normalizedGroup);
    }

    public static function forgetCachedGroup(string $group): void
    {
        self::forgetGroupCache($group);
    }

    /**
     * 清掉所有已知分组的进程缓存。
     *
     * 设置整组走 Cache::remember（TTL 600s）。测试在同一进程里跑几百个用例、
     * 库会被各种方式改写（直接删行、事务回滚），缓存里的旧值会跨用例存活——
     * 典型症状是「单跑绿、整批红」，例如流量包总开关被前面的用例关掉后，
     * 后面的用例读到的仍是关闭状态。测试基类每个用例起点调用它。
     */
    public static function forgetAllCachedGroups(): void
    {
        $groups = DB::table(self::TABLE_NAME)
            ->select('group_key')
            ->distinct()
            ->pluck('group_key')
            ->map(fn ($group) => (string) $group)
            ->all();

        foreach ($groups as $group) {
            // self:: 而非 static::：forgetGroupCache 是 private，子类重写时 static:: 会解析到
            // 子类作用域而不可见，PHPStan 也会按「不安全调用」报错。
            self::forgetGroupCache($group);
        }
    }

    private static function writeValue(string $group, string $key, mixed $value): void
    {
        $group = trim($group);
        $key = trim($key);
        $encoded = self::encodeValue($key, self::normalizeDisplayValue($key, $value));

        DB::table(self::TABLE_NAME)->updateOrInsert(
            ['group_key' => $group, 'item_key' => $key],
            ['item_value' => $encoded]
        );
    }

    public static function isSensitiveKey(string $key): bool
    {
        return in_array(trim($key), self::SENSITIVE_KEYS, true);
    }

    private static function encodeValue(string $key, mixed $value): mixed
    {
        if (! static::isSensitiveKey($key)) {
            return $value;
        }

        $raw = (string) $value;
        if ($raw === '') {
            return '';
        }

        if (str_starts_with($raw, self::ENCRYPTED_PREFIX)) {
            return $raw;
        }

        return self::ENCRYPTED_PREFIX.Crypt::encryptString($raw);
    }

    private static function decodeValue(string $key, mixed $value): mixed
    {
        if (! static::isSensitiveKey($key)) {
            return $value;
        }

        $raw = (string) $value;
        if ($raw === '') {
            return '';
        }

        if (! str_starts_with($raw, self::ENCRYPTED_PREFIX)) {
            return $raw;
        }

        try {
            return Crypt::decryptString(substr($raw, strlen(self::ENCRYPTED_PREFIX)));
        } catch (\Throwable) {
            return '';
        }
    }

    private static function normalizeDisplayValue(string $key, mixed $value): mixed
    {
        // 统计代码等原样片段不做品牌占位替换：管理员粘贴的 JS 字符串里若恰好出现
        // 平台名占位字面量（注释、域名），被替换后会静默改写代码语义。
        if (self::isRawCodeKey($key) || static::isSensitiveKey($key) || ! is_string($value) || $value === '') {
            return $value;
        }

        $siteName = trim((string) config('app.name', ''));
        if ($siteName === '') {
            return $value;
        }

        return str_replace(
            [self::BRAND_PLACEHOLDER_PREFIX.' 平台', self::BRAND_PLACEHOLDER_PREFIX],
            [$siteName.'平台', $siteName],
            $value
        );
    }

    private static function isRawCodeKey(string $key): bool
    {
        return in_array(strtolower(trim($key)), ['analytics_head_code'], true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function getGroupRawValues(string $group, bool $required = false): array
    {
        if (! $required && ! self::settingsTableExists()) {
            return [];
        }

        $cacheKey = self::groupCacheKey($group);
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable) {
            // 缓存读取失败时继续查数据库。
        }

        try {
            $values = DB::table(self::TABLE_NAME)
                ->where('group_key', $group)
                ->orderBy('id')
                ->get(['item_key', 'item_value'])
                ->mapWithKeys(fn ($item) => [(string) ($item->item_key ?? '') => $item->item_value])
                ->all();
        } catch (QueryException $exception) {
            self::reportSettingsReadFailure($exception, $group);
            if ($required) {
                throw new BusinessException('邮箱准入设置暂不可用，请稍后重试', 50300, 503);
            }

            return [];
        }

        try {
            Cache::put($cacheKey, $values, now()->addSeconds(self::CACHE_TTL_SECONDS));
        } catch (\Throwable) {
            // 数据库返回的值也可以用于本次请求。
        }

        return $values;
    }

    /** @param array<string, mixed> $defaults */
    public static function getGroupValues(string $group, array $defaults = []): array
    {
        $raw = self::getGroupRawValues($group, required: false);
        if ($defaults === []) {
            $values = [];
            foreach ($raw as $key => $val) {
                $values[$key] = self::decodeValue((string) $key, $val);
            }

            return $values;
        }

        $values = [];
        foreach ($defaults as $key => $default) {
            $values[$key] = array_key_exists($key, $raw) ? self::decodeValue($key, $raw[$key]) : $default;
        }

        return $values;
    }

    /** @param array<string, mixed> $defaults */
    public static function getRequiredGroupValues(string $group, array $defaults): array
    {
        $raw = self::getGroupRawValues($group, required: true);
        $values = [];
        foreach ($defaults as $key => $default) {
            $values[$key] = array_key_exists($key, $raw) ? self::decodeValue($key, $raw[$key]) : $default;
        }

        return $values;
    }

    private static function settingsTableExists(): bool
    {
        $connectionName = (new self)->getConnectionName() ?: config('database.default', 'default');

        if (array_key_exists($connectionName, self::$tableExistsCache)) {
            return self::$tableExistsCache[$connectionName];
        }

        try {
            if (Schema::connection($connectionName)->hasTable(self::TABLE_NAME)) {
                return self::$tableExistsCache[$connectionName] = true;
            }

            return false;
        } catch (\Throwable $exception) {
            Log::warning('[settings] 检查 settings 表失败，回退到默认配置', [
                'connection' => $connectionName,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return false;
        }
    }

    private static function reportSettingsReadFailure(QueryException $exception, string $group): void
    {
        $connectionName = (new self)->getConnectionName() ?: config('database.default', 'default');
        unset(self::$tableExistsCache[$connectionName]);

        Log::warning('[settings] 读取 settings 表失败', [
            'group' => $group,
            'connection' => $connectionName,
            'message' => $exception->getMessage(),
            'exception' => $exception::class,
        ]);
    }

    private static function forgetGroupCache(string $group): void
    {
        Cache::forget(self::groupCacheKey($group));

        if ($group === 'basic') {
            Cache::forget(self::SITE_NAME_CACHE_KEY);
        }
    }

    private static function groupCacheKey(string $group): string
    {
        // 设置分组名都是代码硬编码的短英文常量（basic、notification 等），
        // 直接拼接即可：可读性更好，省一次 md5 运算
        return 'settings:group:'.$group;
    }
}
