<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Models\VerificationHistory;
use App\Services\Auth\VerificationService;
use App\Services\Integrations\Plugins\IntegrationDriverBindingResolver;
use App\Services\Verification\Contracts\VerificationDriver;
use App\Services\Verification\Data\VerificationInitializeRequest;
use App\Services\Verification\Data\VerificationInitializeResult;
use App\Services\Verification\Data\VerificationScanUrlResult;
use App\Services\Verification\Data\VerificationStatusResult;
use App\Services\Verification\VerificationDriverManager;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 实名状态查询与落库语义：网络错误不得误判为认证失败；轮询状态无变化时跳过写库。
 */
class VerificationStatusSyncTest extends TestCase
{
    public function test_query_status_network_error_fallback_returns_network_error_status(): void
    {
        $service = $this->makeService();

        $result = $service->queryStatus('cert-network');

        // 驱动持续网络错误时，兜底必须返回网络错误状态(3)，而不是业务失败(2)。
        $this->assertSame(3, $result['status']);
        $this->assertStringContainsString('网络请求失败', $result['msg']);
    }

    public function test_network_error_does_not_mark_user_as_failed(): void
    {
        $user = $this->createUser('verification-network');
        $user->forceFill([
            'verification_status' => 4,
            'verification_message' => '等待认证',
            'verification_certify_id' => 'cert-network',
        ])->save();
        $service = $this->makeService();

        $service->syncUserStatus(
            $user,
            ['status' => 3, 'msg' => '网络请求失败，请刷新页面重试'],
            'cert-network'
        );

        $fresh = $user->fresh();
        // 网络错误应保留待认证状态，不得落库为“认证失败”(3)。
        $this->assertSame(4, (int) $fresh->verification_status);
        $this->assertNotSame(3, (int) $fresh->verification_status);
    }

    public function test_repeated_poll_with_same_status_skips_db_write(): void
    {
        $user = $this->createUser('verification-poll');
        $service = $this->makeService();

        $user->forceFill([
            'verification_status' => 4,
            'verification_message' => '认证处理中',
            'verification_certify_id' => 'cert-poll',
        ])->save();

        $updateCount = 0;
        DB::listen(function ($query) use (&$updateCount): void {
            $sql = strtolower((string) $query->sql);
            if (str_starts_with($sql, 'update') && str_contains($sql, '`users`')) {
                $updateCount++;
            }
        });

        // 第二次同步：状态、消息、会话均未变化 → 应跳过写库。
        $service->syncUserStatus(
            $user->fresh(),
            ['status' => 4, 'msg' => '认证处理中'],
            'cert-poll'
        );

        $this->assertSame(0, $updateCount, '状态未变化时不应再次写入 users 表');
    }

    public function test_pending_status_change_still_persists(): void
    {
        $user = $this->createUser('verification-poll-change');
        $service = $this->makeService();

        $user->forceFill([
            'verification_status' => 4,
            'verification_message' => '认证处理中',
            'verification_certify_id' => 'cert-change',
        ])->save();

        // 消息变化（如审核通过）仍应写库，跳过逻辑不能吞掉真实状态迁移。
        // 注意：status=1 为驱动层“成功”内部码，syncUserStatus 会落库为业务状态 2。
        $service->syncUserStatus(
            $user->fresh(),
            ['status' => 1, 'msg' => '审核通过'],
            'cert-change'
        );

        $fresh = $user->fresh();
        $this->assertSame(2, (int) $fresh->verification_status);
        $this->assertSame(1, (int) $fresh->is_verified);
        $this->assertNotNull($fresh->verified_at);
    }

    public function test_old_session_cannot_overwrite_the_current_session_or_downgrade_success(): void
    {
        $user = $this->createUser('verification-stale-session');
        $user->forceFill(['verification_status' => 4, 'verification_certify_id' => 'cert-current'])->save();
        $service = $this->makeService();

        $old = $service->syncUserStatus($user, ['status' => 2, 'msg' => '旧会话失败'], 'cert-old');
        $this->assertSame(4, (int) $old->verification_status);
        $this->assertSame('cert-current', $old->verification_certify_id);

        $verified = $service->syncUserStatus($user, ['status' => 1, 'msg' => '审核通过'], 'cert-current');
        $late = $service->syncUserStatus($user, ['status' => 2, 'msg' => '迟到的失败'], 'cert-current');

        $this->assertSame(2, (int) $late->verification_status);
        $this->assertSame(1, (int) $late->is_verified);
        $this->assertNotNull($late->verified_at);
        $this->assertEquals($verified->verified_at, $late->verified_at);
    }

    public function test_history_write_failure_rolls_back_verification_status(): void
    {
        $user = $this->createUser('verification-history-write');
        $user->forceFill(['verification_status' => 4, 'verification_certify_id' => 'cert-history-write'])->save();
        VerificationHistory::creating(static function (): void {
            throw new \RuntimeException('History write failed');
        });

        try {
            $this->makeService()->syncUserStatus($user, ['status' => 1], 'cert-history-write');
            $this->fail('实名历史写入失败时必须回滚状态');
        } catch (BusinessException $exception) {
            $this->assertSame(500, $exception->getCode());
        }

        $this->assertSame(4, (int) $user->fresh()->verification_status);
    }

    private function makeService(): VerificationService
    {
        $resolver = new class extends IntegrationDriverBindingResolver
        {
            public function verificationDriverCandidates(): array
            {
                return ['verification-status-test'];
            }

            public function verificationContext(?string $driverKey = null): array
            {
                return ['plugin_id' => null, 'driver_key' => $driverKey ?: 'verification-status-test'];
            }
        };

        $driver = new class implements VerificationDriver
        {
            public function key(): string
            {
                return 'verification-status-test';
            }

            public function label(): string
            {
                return '实名状态测试驱动';
            }

            public function initialize(VerificationInitializeRequest $request): VerificationInitializeResult
            {
                return new VerificationInitializeResult(200, '初始化成功', 'status-test-certify-id');
            }

            public function generateScanUrl(string $certifyId): VerificationScanUrlResult
            {
                return new VerificationScanUrlResult(200, '获取成功', 'https://example.test/verification');
            }

            public function queryStatus(string $certifyId): VerificationStatusResult
            {
                return new VerificationStatusResult(3, '网络错误');
            }
        };

        return new VerificationService(
            new VerificationDriverManager([$driver], $resolver),
            null,
            $resolver,
        );
    }

    private function createUser(string $prefix): User
    {
        return User::query()->create([
            'email' => $prefix.'-'.bin2hex(random_bytes(4)).'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'is_verified' => 0,
            'verification_status' => 0,
        ]);
    }
}
