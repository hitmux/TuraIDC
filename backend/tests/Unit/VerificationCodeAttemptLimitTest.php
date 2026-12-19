<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Auth\VerificationCodeService;
use App\Support\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class VerificationCodeAttemptLimitTest extends TestCase
{
    private array $redisKeys = [];

    public function test_phone_code_is_invalidated_after_five_wrong_attempts(): void
    {
        $service = app(VerificationCodeService::class);
        $service->storePhoneCode('guest', '13800138000', '123456');

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($service->verifyPhoneCode('guest', '13800138000', '000000'));
        }

        // 正确验证码也已作废
        $this->assertFalse($service->verifyPhoneCode('guest', '13800138000', '123456'));
    }

    public function test_phone_code_succeeds_before_attempt_limit(): void
    {
        $service = app(VerificationCodeService::class);
        $service->storePhoneCode('guest', '13800138000', '123456');

        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($service->verifyPhoneCode('guest', '13800138000', '000000'));
        }

        $this->assertTrue($service->verifyPhoneCode('guest', '13800138000', '123456'));
    }

    public function test_resending_phone_code_resets_attempt_counter(): void
    {
        $service = app(VerificationCodeService::class);
        $service->storePhoneCode('guest', '13800138000', '123456');

        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($service->verifyPhoneCode('guest', '13800138000', '000000'));
        }

        $service->storePhoneCode('guest', '13800138000', '654321');
        $this->assertTrue($service->verifyPhoneCode('guest', '13800138000', '654321'));
    }

    public function test_email_code_consumed_after_success_and_invalidated_after_limit(): void
    {
        $service = app(VerificationCodeService::class);
        $service->storeEmailCode('guest', 'attempt@example.com', '654321');

        $this->assertTrue($service->verifyEmailCode('guest', 'attempt@example.com', '654321'));
        // 已消费
        $this->assertFalse($service->verifyEmailCode('guest', 'attempt@example.com', '654321'));

        $service->storeEmailCode('guest', 'attempt@example.com', '111222');
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($service->verifyEmailCode('guest', 'attempt@example.com', '000000'));
        }

        $this->assertFalse($service->verifyEmailCode('guest', 'attempt@example.com', '111222'));
    }

    public function test_real_redis_rejects_wrong_code_and_consumes_once(): void
    {
        $this->useIsolatedRedis();
        $service = app(VerificationCodeService::class);
        $phone = '13900000001';
        $this->trackPhoneKeys($phone);
        $service->storePhoneCode('guest', $phone, '012345');
        $this->assertFalse($service->verifyPhoneCode('guest', $phone, '999999'));
        $this->assertTrue($service->verifyPhoneCode('guest', $phone, '012345'));
        $this->assertFalse($service->verifyPhoneCode('guest', $phone, '012345'));

        $service->storePhoneCode('guest', $phone, '654321');
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($service->verifyPhoneCode('guest', $phone, '999999'));
        }
        $this->assertFalse($service->verifyPhoneCode('guest', $phone, '654321'));
    }

    public function test_real_redis_two_processes_cannot_consume_the_same_code(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('stream_socket_pair')) {
            $this->markTestSkipped('并发 Lua 验证需要 pcntl 与 socket pair');
        }
        $this->useIsolatedRedis();
        $phone = '13900000002';
        $this->trackPhoneKeys($phone);
        app(VerificationCodeService::class)->storePhoneCode('guest', $phone, '123456');
        Cache::purge('redis_volatile');
        Redis::purge('volatile');
        DB::disconnect();

        $workers = [];
        for ($i = 0; $i < 2; $i++) {
            $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $this->assertNotFalse($sockets);
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                fclose($sockets[0]);
                stream_set_timeout($sockets[1], 5);
                fread($sockets[1], 1);
                $result = app(VerificationCodeService::class)->verifyPhoneCode('guest', $phone, '123456');
                fwrite($sockets[1], $result ? '1' : '0');
                fclose($sockets[1]);
                exit(0);
            }
            fclose($sockets[1]);
            stream_set_timeout($sockets[0], 5);
            $workers[] = [$pid, $sockets[0]];
        }
        foreach ($workers as [$pid, $socket]) {
            fwrite($socket, 'x');
        }
        $results = [];
        foreach ($workers as [$pid, $socket]) {
            $results[] = fread($socket, 1);
            fclose($socket);
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        sort($results);
        $this->assertSame(['0', '1'], $results);
    }

    public function test_redis_connection_failure_rejects_verification_without_consuming_code(): void
    {
        $this->useIsolatedRedis();
        $phone = '13900000003';
        $this->trackPhoneKeys($phone);
        $service = app(VerificationCodeService::class);
        $service->storePhoneCode('guest', $phone, '123456');
        config(['database.redis.otp_unavailable' => [
            'host' => '127.0.0.1', 'port' => 0, 'database' => 0,
            'timeout' => 0.1, 'read_timeout' => 0.1,
        ]]);
        config(['cache.stores.redis_volatile.connection' => 'otp_unavailable']);
        Cache::purge('redis_volatile');
        try {
            $this->assertFalse($service->verifyPhoneCode('guest', $phone, '123456'));
        } finally {
            config(['cache.stores.redis_volatile.connection' => 'volatile']);
            Cache::purge('redis_volatile');
        }
        $this->assertTrue($service->verifyPhoneCode('guest', $phone, '123456'));
    }

    public function test_otp_codes_are_isolated_by_purpose_and_normalized(): void
    {
        $service = app(VerificationCodeService::class);
        $email = 'purpose-'.bin2hex(random_bytes(4)).'@example.com';
        $phone = '13900001234';

        $this->assertSame('reset_password', VerificationCodeService::normalizePurpose('reset'));
        $this->assertSame('reset_password', VerificationCodeService::normalizePurpose('password_reset'));
        $this->assertSame('change_email', VerificationCodeService::normalizePurpose('bind_email'));
        $this->assertSame('default', VerificationCodeService::normalizePurpose('unexpected_purpose'));

        $service->storeEmailCode('guest', $email, '123456', purpose: 'login');
        $this->assertFalse($service->verifyEmailCode('guest', $email, '123456', purpose: 'reset_password'));
        $this->assertFalse($service->verifyEmailCode('guest', $email, '123456', purpose: 'register'));
        $this->assertTrue($service->verifyEmailCode('guest', $email, '123456', purpose: 'login'));

        $service->storeEmailCode(10, $email, '654321', purpose: 'verify_bound_email');
        $this->assertFalse($service->verifyEmailCode(10, $email, '654321', purpose: 'change_email'));
        $this->assertTrue($service->verifyEmailCode(10, $email, '654321', purpose: 'verify_bound_email'));

        $service->storePhoneCode('guest', $phone, '111222', purpose: 'reset_password');
        $service->storeEmailCode('guest', $email, '333444', purpose: 'login');
        $service->invalidateLoginCodes(10, $email, $phone);
        $this->assertFalse($service->verifyPhoneCode('guest', $phone, '111222', purpose: 'reset_password'));
        $this->assertFalse($service->verifyEmailCode('guest', $email, '333444', purpose: 'login'));
    }

    private function useIsolatedRedis(): void
    {
        try {
            Redis::connection('volatile')->ping();
        } catch (\Throwable) {
            $this->markTestSkipped('本地测试 Redis 不可用');
        }
        config(['cache.stores.redis_volatile.driver' => 'redis',
            'cache.stores.redis_volatile.prefix' => 'otp-regression:'.bin2hex(random_bytes(12)).':',
        ]);
        Cache::purge('redis_volatile');
    }

    private function trackPhoneKeys(string $phone): void
    {
        $this->redisKeys[] = CacheKey::verificationCode('phone_code:default:guest:'.$phone);
        $this->redisKeys[] = 'phone_code_attempts:default:guest:'.$phone;
    }

    protected function tearDown(): void
    {
        foreach ($this->redisKeys as $key) {
            Cache::store('redis_volatile')->forget($key);
        }
        parent::tearDown();
    }
}
