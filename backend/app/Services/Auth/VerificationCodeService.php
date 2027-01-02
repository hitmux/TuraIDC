<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Support\CacheKey;
use Illuminate\Cache\RedisStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Cache;
use Throwable;

class VerificationCodeService
{
    private const MAX_VERIFY_ATTEMPTS = 5;

    private const ATTEMPT_TTL_SECONDS = 600;

    private const REDIS_VERIFY_AND_CONSUME_SCRIPT = <<<'LUA'
local current = redis.call('get', KEYS[1])
if not current then
    return 0
end

if current == ARGV[1] or current == ARGV[2] then
    redis.call('del', KEYS[1], KEYS[2])
    return 1
end

local raw_attempts = redis.call('get', KEYS[2])
local attempts = tonumber(raw_attempts)
if not attempts and raw_attempts then
    attempts = tonumber(string.match(raw_attempts, '^i:(%d+);'))
end
if not attempts and raw_attempts then
    attempts = tonumber(string.match(raw_attempts, '^s:%d+:"(%d+)";'))
end
attempts = (attempts or 0) + 1
redis.call('set', KEYS[2], attempts, 'EX', ARGV[3])

if attempts >= tonumber(ARGV[4]) then
    redis.call('del', KEYS[1], KEYS[2])
end

return 0
LUA;

    public static function normalizePurpose(?string $purpose): string
    {
        return match (strtolower(trim((string) $purpose))) {
            'login' => 'login',
            'register' => 'register',
            'reset', 'reset_password', 'password_reset' => 'reset_password',
            'verify_bound_email' => 'verify_bound_email',
            'change_email', 'bind_email' => 'change_email',
            'verify_bound_phone', 'verify_phone' => 'verify_bound_phone',
            'passkey_step_up' => 'passkey_step_up',
            'change_phone', 'phone_change', 'update_phone' => 'change_phone',
            'bind_phone', 'new_phone' => 'bind_phone',
            'alipay_account' => 'alipay_account',
            'two_factor_recovery' => 'two_factor_recovery',
            default => 'default',
        };
    }

    /**
     * 存储邮箱验证码
     */
    public function storeEmailCode(int|string $userId, string $email, string $code, int $minutes = 10, string $purpose = 'default'): void
    {
        $key = $this->emailCodeKey($userId, $email, $purpose);
        Cache::store('redis_volatile')->put(CacheKey::verificationCode($key), $code, now()->addMinutes($minutes));
        Cache::store('redis_volatile')->forget($this->emailCodeAttemptKey($userId, $email, $purpose));
    }

    /**
     * 验证邮箱验证码
     */
    public function verifyEmailCode(int|string $userId, string $email, string $code, string $purpose = 'default'): bool
    {
        $key = $this->emailCodeKey($userId, $email, $purpose);
        $cacheKey = CacheKey::verificationCode($key);
        $attemptKey = $this->emailCodeAttemptKey($userId, $email, $purpose);

        $atomicResult = $this->verifyAndConsumeOnRedis($cacheKey, $attemptKey, $code);
        if ($atomicResult !== null) {
            return $atomicResult;
        }

        $cached = Cache::store('redis_volatile')->get($cacheKey);

        if ($cached !== null && $cached === $code) {
            Cache::store('redis_volatile')->forget($cacheKey);
            Cache::store('redis_volatile')->forget($attemptKey);

            return true;
        }

        return $cached !== null && $this->recordFailedAttempt($attemptKey, $cacheKey);
    }

    /**
     * 存储手机验证码
     */
    public function storePhoneCode(int|string $userId, string $phone, string $code, int $minutes = 5, string $purpose = 'default'): void
    {
        $key = $this->phoneCodeKey($userId, $phone, $purpose);
        Cache::store('redis_volatile')->put(CacheKey::verificationCode($key), $code, now()->addMinutes($minutes));
        Cache::store('redis_volatile')->forget($this->phoneCodeAttemptKey($userId, $phone, $purpose));
    }

    /**
     * 验证手机验证码
     */
    public function verifyPhoneCode(int|string $userId, string $phone, string $code, string $purpose = 'default'): bool
    {
        $key = $this->phoneCodeKey($userId, $phone, $purpose);
        $cacheKey = CacheKey::verificationCode($key);
        $attemptKey = $this->phoneCodeAttemptKey($userId, $phone, $purpose);

        $atomicResult = $this->verifyAndConsumeOnRedis($cacheKey, $attemptKey, $code);
        if ($atomicResult !== null) {
            return $atomicResult;
        }

        $cached = Cache::store('redis_volatile')->get($cacheKey);

        if ($cached !== null && $cached === $code) {
            Cache::store('redis_volatile')->forget($cacheKey);
            Cache::store('redis_volatile')->forget($attemptKey);

            return true;
        }

        return $cached !== null && $this->recordFailedAttempt($attemptKey, $cacheKey);
    }

    /** 改密时清除账号在匿名和已登录场景中尚未消费的验证码。调用方须持有用户行锁。 */
    public function invalidateLoginCodes(int $userId, string $email, string $phone): void
    {
        $cache = Cache::store('redis_volatile');
        $purposes = [
            'login',
            'reset_password',
            'two_factor_recovery',
            'passkey_step_up',
            'verify_bound_email',
            'verify_bound_phone',
            'default',
        ];

        foreach (['guest', $userId] as $scope) {
            foreach ($purposes as $purpose) {
                if ($email !== '') {
                    $cache->forget(CacheKey::verificationCode($this->emailCodeKey($scope, $email, $purpose)));
                    $cache->forget($this->emailCodeAttemptKey($scope, $email, $purpose));
                }
                if ($phone !== '') {
                    $cache->forget(CacheKey::verificationCode($this->phoneCodeKey($scope, $phone, $purpose)));
                    $cache->forget($this->phoneCodeAttemptKey($scope, $phone, $purpose));
                }
            }
        }
    }

    /**
     * Redis 上使用 Lua 在同一个原子操作中比较验证码、累计错误次数并消费验证码。
     * 返回 null 表示当前测试或运行环境不是 Redis，交给兼容的 Cache 实现处理。
     */
    private function verifyAndConsumeOnRedis(string $cacheKey, string $attemptKey, string $code): ?bool
    {
        $repository = Cache::store('redis_volatile');
        $store = $repository->getStore();
        if (! $store instanceof RedisStore) {
            return null;
        }

        try {
            $connection = $store->connection();
            $arguments = [
                $store->getPrefix().$cacheKey,
                $store->getPrefix().$attemptKey,
                $code,
                serialize($code),
                self::ATTEMPT_TTL_SECONDS,
                self::MAX_VERIFY_ATTEMPTS,
            ];
            // command() 直接分发到底层客户端；phpredis 与 Predis 的 EVAL 参数形态不同。
            $result = $connection->command('eval', $connection instanceof PhpRedisConnection
                ? [self::REDIS_VERIFY_AND_CONSUME_SCRIPT, $arguments, 2]
                : [self::REDIS_VERIFY_AND_CONSUME_SCRIPT, 2, ...$arguments]);

            return (int) $result === 1;
        } catch (Throwable $exception) {
            // Redis 是验证码的唯一可信消费源。连接故障必须拒绝验证，不能回退到非原子读取。
            report($exception);

            return false;
        }
    }

    /**
     * 记录错误尝试，超过上限后作废验证码
     */
    private function recordFailedAttempt(string $attemptKey, string $cacheKey): bool
    {
        $attempts = (int) Cache::store('redis_volatile')->increment($attemptKey, 1);
        Cache::store('redis_volatile')->put($attemptKey, $attempts, now()->addSeconds(self::ATTEMPT_TTL_SECONDS));

        if ($attempts >= self::MAX_VERIFY_ATTEMPTS) {
            Cache::store('redis_volatile')->forget($cacheKey);
            Cache::store('redis_volatile')->forget($attemptKey);
        }

        return false;
    }

    private function emailCodeKey(int|string $userId, string $email, string $purpose = 'default'): string
    {
        return 'email_code:'.self::normalizePurpose($purpose).':'.$userId.':'.md5(mb_strtolower($email));
    }

    private function phoneCodeKey(int|string $userId, string $phone, string $purpose = 'default'): string
    {
        return 'phone_code:'.self::normalizePurpose($purpose).':'.$userId.':'.preg_replace('/\D+/', '', $phone);
    }

    private function emailCodeAttemptKey(int|string $userId, string $email, string $purpose = 'default'): string
    {
        return 'email_code_attempts:'.self::normalizePurpose($purpose).':'.$userId.':'.md5(mb_strtolower($email));
    }

    private function phoneCodeAttemptKey(int|string $userId, string $phone, string $purpose = 'default'): string
    {
        return 'phone_code_attempts:'.self::normalizePurpose($purpose).':'.$userId.':'.preg_replace('/\D+/', '', $phone);
    }
}
