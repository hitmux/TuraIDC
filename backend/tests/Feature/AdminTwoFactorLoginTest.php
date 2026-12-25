<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Role;
use App\Models\UserTwoFactor;
use App\Models\UserTwoFactorRecoveryCode;
use App\Models\WebAuthnCredential;
use App\Services\Admin\Rbac\AdminStaffService;
use App\Services\Auth\BrowserSessionService;
use App\Services\Auth\LoginRiskControlService;
use App\Services\Auth\TwoFactor\TotpService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 管理端两步验证登录链路 + 超管重置通道。
 *
 * 管理端是权限最高的入口，所以额外覆盖：
 * - 挑战阶段不得写 last_login、不得写 admin.login 审计；
 * - 超管重置必须吊销目标管理员已签发的 token，并留下审计；
 * - 关闭 2FA 后该账号的既有 token 全部失效。
 */
class AdminTwoFactorLoginTest extends TestCase
{
    use DatabaseTransactions;

    private const PASSWORD = 'Temp@123456';

    private TotpService $totp;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('user_two_factors') || ! Schema::hasTable('user_two_factor_recovery_codes')) {
            $this->markTestSkipped('两步验证相关表不存在，请先在测试库执行 migrate');
        }

        $this->totp = app(TotpService::class);
        Cache::store('redis_volatile')->flush();
        RateLimiter::clear('admin-2fa:127.0.0.1');
    }

    public function test_admin_login_without_two_factor_returns_token_directly(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);

        $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '')
            ->assertJsonMissingPath('data.requires_2fa');
    }

    public function test_admin_login_with_two_factor_returns_challenge_and_defers_audit(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $this->enableTwoFactor($admin);
        $admin->update(['last_login_at' => null]);

        $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('data.requires_2fa', true)
            ->assertJsonPath('data.token', '')
            ->assertJsonPath('data.methods', ['totp', 'recovery']);

        // 挑战阶段还不能算登录成功
        $this->assertSame(0, DB::table('personal_access_tokens')
            ->where('tokenable_type', AdminUser::class)
            ->where('tokenable_id', $admin->id)
            ->count());
        $this->assertNull($admin->fresh()->last_login_at);
        $this->assertSame(0, DB::table('operation_logs')
            ->where('action', 'admin.login')
            ->where('user_id', $admin->id)
            ->count());
    }

    public function test_admin_second_step_issues_token_and_writes_login_audit(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $secret = $this->enableTwoFactor($admin);

        $challenge = (string) $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => self::PASSWORD,
        ])->json('data.challenge_token');

        $response = $this->postJson('/api/v2/admin/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.admin.id', (int) $admin->id)
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '');

        $this->assertSame(
            1,
            DB::table('operation_logs')->where('action', 'admin.login')->where('user_id', $admin->id)->count()
        );
        $this->assertNotNull($admin->fresh()->last_login_at);

        // 换出的 token 必须真的能用
        $token = (string) $response->json('data.token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/v2/admin/auth/info')
            ->assertOk()
            ->assertJsonPath('data.admin.id', (int) $admin->id);
    }

    public function test_admin_wrong_code_is_rejected_without_token(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $secret = $this->enableTwoFactor($admin);
        $valid = $this->totp->codeForTimestamp($secret, time());
        $wrong = $valid === '000000' ? '111111' : '000000';

        $challenge = (string) $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => self::PASSWORD,
        ])->json('data.challenge_token');

        $this->postJson('/api/v2/admin/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $wrong,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->assertSame(1, (int) UserTwoFactor::query()
            ->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $admin->id)
            ->value('failed_attempts'));
        $this->assertSame(0, DB::table('personal_access_tokens')
            ->where('tokenable_id', $admin->id)
            ->where('tokenable_type', AdminUser::class)
            ->count());
    }

    public function test_super_admin_can_reset_staff_two_factor_and_audit_it(): void
    {
        $operator = $this->createAdmin([AdminPermissions::ALL]);
        $target = $this->createAdmin([AdminPermissions::STAFF_LIST]);
        $this->enableTwoFactor($target);
        $target->createToken('admin-token');

        Sanctum::actingAs($operator);

        $this->deleteJson('/api/v2/admin/staff/'.$target->id.'/2fa')
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertFalse(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $target->id)->exists()
        );
        // 记录被重置后，管理员已签发的会话必须同时失效
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $target->id)->count());

        $this->assertDatabaseHas('operation_logs', [
            'action' => 'admin.staff.two_factor.reset',
            'user_id' => (int) $operator->id,
            // 表里的列是 subject_id（context 存 detail 数组），不是 target_id
            'subject_id' => (int) $target->id,
        ]);
    }

    public function test_admin_without_staff_manage_cannot_reset_others_two_factor(): void
    {
        $operator = $this->createAdmin([AdminPermissions::STAFF_LIST]);
        $target = $this->createAdmin([AdminPermissions::STAFF_LIST]);
        $this->enableTwoFactor($target);

        Sanctum::actingAs($operator);

        $this->deleteJson('/api/v2/admin/staff/'.$target->id.'/2fa')->assertForbidden();

        $this->assertTrue(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $target->id)->exists()
        );
    }

    public function test_sub_admin_with_staff_manage_cannot_reset_super_admin_two_factor(): void
    {
        $subAdmin = $this->createAdmin([AdminPermissions::STAFF_MANAGE]);
        $superAdmin = $this->createAdmin([AdminPermissions::ALL]);
        $this->enableTwoFactor($superAdmin);

        Sanctum::actingAs($subAdmin);

        $this->deleteJson('/api/v2/admin/staff/'.$superAdmin->id.'/2fa')
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        $this->assertTrue(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $superAdmin->id)->exists()
        );
    }

    public function test_admin_two_factor_login_blocks_disabled_admin_and_issues_browser_session_cookie(): void
    {
        config([
            'app.url' => 'https://api.example.test',
            'app.admin_url' => 'https://admin.example.test',
            'sanctum.expiration' => 1440,
        ]);

        // 1. 挑战签发后管理员被禁用：第二步必须 403 拒绝且不签发 token
        $disabledAdmin = $this->createAdmin([AdminPermissions::ALL]);
        $disabledSecret = $this->enableTwoFactor($disabledAdmin);

        $challenge1 = (string) $this->postJson('/api/v2/admin/login', [
            'username' => $disabledAdmin->username,
            'password' => self::PASSWORD,
        ])->json('data.challenge_token');

        $disabledAdmin->update(['status' => 0]);

        $this->postJson('/api/v2/admin/login/2fa', [
            'challenge_token' => $challenge1,
            'code' => $this->totp->codeForTimestamp($disabledSecret, time()),
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        $this->assertSame(0, DB::table('personal_access_tokens')
            ->where('tokenable_type', AdminUser::class)
            ->where('tokenable_id', (int) $disabledAdmin->id)
            ->count());

        // 2. 正常管理员通过浏览器模式完成 2FA：剥离明文 token 并下发 HttpOnly Cookie
        RateLimiter::clear('admin-2fa:127.0.0.1');
        $activeAdmin = $this->createAdmin([AdminPermissions::ALL]);
        $activeSecret = $this->enableTwoFactor($activeAdmin);

        $challenge2 = (string) $this->withHeaders([
            'X-Browser-Session' => 'v1',
            'Origin' => 'https://admin.example.test',
        ])->postJson('/api/v2/admin/login', [
            'username' => $activeAdmin->username,
            'password' => self::PASSWORD,
        ])->json('data.challenge_token');

        $response = $this->withHeaders([
            'X-Browser-Session' => 'v1',
            'Origin' => 'https://admin.example.test',
        ])->postJson('/api/v2/admin/login/2fa', [
            'challenge_token' => $challenge2,
            'code' => $this->totp->codeForTimestamp($activeSecret, time()),
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonMissingPath('data.token')
            ->assertJsonPath('data.browser_session.authenticated', true);

        $cookieName = app(BrowserSessionService::class)->cookieName('admin');
        $sessionCookie = collect($response->headers->getCookies())
            ->first(static fn ($cookie): bool => $cookie->getName() === $cookieName);
        $this->assertNotNull($sessionCookie, '管理端 2FA 浏览器登录必须下发 HttpOnly Cookie');
        $this->assertTrue($sessionCookie->isHttpOnly());
    }

    public function test_admin_disable_revokes_existing_sessions(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $secret = $this->enableTwoFactor($admin);
        $admin->createToken('admin-token');

        Sanctum::actingAs($admin);

        $this->postJson('/api/v2/admin/auth/2fa/disable', [
            'password' => self::PASSWORD,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertCouldNotLoginAfterDisable($admin);
    }

    public function test_sub_admin_cannot_reset_higher_or_peer_staff_or_self_two_factor_but_can_reset_subordinate(): void
    {
        $subAdmin = $this->createAdmin([AdminPermissions::STAFF_MANAGE, AdminPermissions::USER_LIST]);
        $higherNonSuperAdmin = $this->createAdmin([AdminPermissions::STAFF_MANAGE, AdminPermissions::FINANCE_REPORT]);
        $subordinate = $this->createAdmin([AdminPermissions::USER_LIST]);

        $this->enableTwoFactor($subAdmin);
        $this->enableTwoFactor($higherNonSuperAdmin);
        $this->enableTwoFactor($subordinate);

        Sanctum::actingAs($subAdmin);

        // 不能用员工重置接口重置自己（防绕过 step-up）
        $this->deleteJson('/api/v2/admin/staff/'.$subAdmin->id.'/2fa')
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        // 不能重置拥有超出自身权限的非超管管理员
        $this->deleteJson('/api/v2/admin/staff/'.$higherNonSuperAdmin->id.'/2fa')
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        $this->assertTrue(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $subAdmin->id)->exists()
        );
        $this->assertTrue(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $higherNonSuperAdmin->id)->exists()
        );

        // 可以重置权限为自身子集的低权员工
        $this->deleteJson('/api/v2/admin/staff/'.$subordinate->id.'/2fa')
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertFalse(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $subordinate->id)->exists()
        );
    }

    public function test_password_change_invalidates_inflight_admin_two_factor_challenge(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $secret = $this->enableTwoFactor($admin);

        $challenge = (string) $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => self::PASSWORD,
        ])->json('data.challenge_token');

        // 挑战在途期间管理员修改了密码
        $admin->update(['password' => 'ChangedPass@123']);

        $this->postJson('/api/v2/admin/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 挑战已被作废，再次提交应 410
        RateLimiter::clear('admin-2fa:127.0.0.1');
        $this->postJson('/api/v2/admin/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_admin_disable_and_recovery_codes_enforce_password_risk_lockout_and_throttle(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $secret = $this->enableTwoFactor($admin);
        Sanctum::actingAs($admin);

        $code = $this->totp->codeForTimestamp($secret, time());

        // 连续 5 次密码错误触发风控锁（同时路由层 throttle:5,1 在第 6 次也会拦截）
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v2/admin/auth/2fa/disable', [
                'password' => 'wrong-password-'.$i,
                'code' => $code,
            ])->assertStatus(422);
        }

        // 第 6 次即便用正确密码也因路由限流或密码风控锁定返回 429
        $this->postJson('/api/v2/admin/auth/2fa/disable', [
            'password' => self::PASSWORD,
            'code' => $code,
        ])->assertStatus(429);

        // 更换端点到 recovery-codes（新路由桶），仍会被密码风控锁定返回 429
        $this->postJson('/api/v2/admin/auth/2fa/recovery-codes', [
            'password' => self::PASSWORD,
            'code' => $code,
        ])
            ->assertStatus(429)
            ->assertJsonPath('code', 42900);
    }

    public function test_hard_deleting_disabled_staff_cleans_up_two_factor_and_passkey_records(): void
    {
        $operator = $this->createAdmin([AdminPermissions::ALL]);
        $target = $this->createAdmin([AdminPermissions::STAFF_LIST]);
        $this->enableTwoFactor($target);

        if (Schema::hasTable('webauthn_credentials')) {
            WebAuthnCredential::query()->create([
                'user_type' => UserTwoFactor::TYPE_ADMIN,
                'user_id' => (int) $target->id,
                'credential_id' => 'staff-delete-cred',
                'credential_hash' => hash('sha256', 'staff-delete-cred'),
                'public_key' => "-----BEGIN PUBLIC KEY-----\nZmFrZQ==\n-----END PUBLIC KEY-----\n",
                'sign_count' => 0,
                'label' => 'Staff Key',
                'transports' => ['internal'],
            ]);
        }

        $target->update(['status' => 0]);

        app(AdminStaffService::class)->deleteDisabled($target, $operator, '127.0.0.1');

        $this->assertFalse(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $target->id)->exists()
        );
        $this->assertFalse(
            UserTwoFactorRecoveryCode::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $target->id)->exists()
        );
        if (Schema::hasTable('webauthn_credentials')) {
            $this->assertFalse(
                WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $target->id)->exists()
            );
        }
    }

    public function test_admin_first_step_two_factor_challenge_preserves_failure_count_until_second_step_succeeds(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $secret = $this->enableTwoFactor($admin);
        $normalizedUsername = mb_strtolower((string) $admin->username);
        $failureKey = 'admin-login-fail:account:'.sha1($normalizedUsername);
        $adminIp = '10.20.30.41';
        $riskAccountIpKey = 'login-risk:account-ip:'.sha1(LoginRiskControlService::SCOPE_ADMIN.'|'.$normalizedUsername.'|'.$adminIp);
        RateLimiter::clear($riskAccountIpKey);

        for ($i = 0; $i < 4; $i++) {
            RateLimiter::clear('v2-admin-login:'.$adminIp);
            $this->withServerVariables(['REMOTE_ADDR' => $adminIp])
                ->postJson('/api/v2/admin/login', [
                    'username' => $admin->username,
                    'password' => 'WrongAdminPass@'.$i,
                ])
                ->assertStatus(401);
        }

        $this->assertSame(4, (int) Cache::store('redis_volatile')->get($failureKey, 0));
        $this->assertSame(4, RateLimiter::attempts($riskAccountIpKey));

        // 第一步密码正确进入 2FA 挑战阶段：不得清空管理员失败计数与 SCOPE_ADMIN 风控计数
        RateLimiter::clear('v2-admin-login:'.$adminIp);
        $challenge = (string) $this->withServerVariables(['REMOTE_ADDR' => $adminIp])
            ->postJson('/api/v2/admin/login', [
                'username' => $admin->username,
                'password' => self::PASSWORD,
            ])
            ->assertOk()
            ->assertJsonPath('data.requires_2fa', true)
            ->json('data.challenge_token');

        $this->assertSame(4, (int) Cache::store('redis_volatile')->get($failureKey, 0));
        $this->assertSame(4, RateLimiter::attempts($riskAccountIpKey));

        // 第二步 2FA 校验通过后，失败计数与 SCOPE_ADMIN 风控计数同步清零
        RateLimiter::clear('admin-2fa:'.$adminIp);
        $this->withServerVariables(['REMOTE_ADDR' => $adminIp])
            ->postJson('/api/v2/admin/login/2fa', [
                'challenge_token' => $challenge,
                'code' => $this->totp->codeForTimestamp($secret, time()),
            ])
            ->assertOk();

        $this->assertSame(0, (int) Cache::store('redis_volatile')->get($failureKey, 0));
        $this->assertSame(0, RateLimiter::attempts($riskAccountIpKey));
    }

    public function test_admin_setup_requires_password_step_up(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        Sanctum::actingAs($admin);

        $this->postJson('/api/v2/admin/auth/2fa/setup', [])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '请输入当前登录密码');

        $this->postJson('/api/v2/admin/auth/2fa/setup', [
            'password' => self::PASSWORD.'-wrong',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '登录密码错误');

        $this->postJson('/api/v2/admin/auth/2fa/setup', [
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonStructure([
                'data' => ['secret', 'otpauth_uri', 'recovery_codes', 'setup_token', 'expires_in'],
            ]);
    }

    private function assertCouldNotLoginAfterDisable(AdminUser $admin): void
    {
        $this->assertSame(
            0,
            DB::table('personal_access_tokens')->where('tokenable_id', $admin->id)->count(),
            '关闭两步验证后必须吊销该管理员全部 token'
        );

        $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '');
    }

    private function enableTwoFactor(AdminUser $admin): string
    {
        $service = app(TwoFactorService::class);

        $setup = $service->setup(
            UserTwoFactor::TYPE_ADMIN,
            (int) $admin->id,
            (string) $admin->username,
            'TuraIDC Test',
            self::PASSWORD,
            '127.0.0.1',
        );

        $service->enable(
            UserTwoFactor::TYPE_ADMIN,
            (int) $admin->id,
            $setup['setup_token'],
            $this->totp->codeForTimestamp($setup['secret'], time() - 30),
            '127.0.0.1',
        );

        return $setup['secret'];
    }

    /**
     * @param  string[]  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $role = Role::query()->create([
            'name' => 'two-factor-role-'.bin2hex(random_bytes(4)),
            'label' => 'Two Factor Role',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'two-factor-admin-'.bin2hex(random_bytes(4)),
            'password' => self::PASSWORD,
            'nickname' => 'Two Factor Admin',
            'email' => 'two-factor-'.bin2hex(random_bytes(4)).'@example.com',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
    }
}
