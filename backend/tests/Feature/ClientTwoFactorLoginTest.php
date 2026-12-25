<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Role;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Services\Auth\AuthService;
use App\Services\Auth\BrowserSessionService;
use App\Services\Auth\GeeTestService;
use App\Services\Auth\LoginRiskControlService;
use App\Services\Auth\TwoFactor\LoginChallengeService;
use App\Services\Auth\TwoFactor\TotpService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\Auth\VerificationCodeService;
use App\Services\System\NotificationService;
use App\Services\System\SmsService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 客户侧两步验证登录链路。
 *
 * 核心不变量（每一条都对应一种真实的绕过路径）：
 * - 启用 2FA 后，密码/验证码/第三方登录都不得直接签发 token；
 * - challenge 由服务端解出身份，请求体里的任何账号标识都不起作用；
 * - 验证码连错 5 次锁定 5 分钟，恢复码一次性，challenge 一次性且绑定 UA；
 * - 关闭 2FA 必须密码 + 验证码 step-up，并吊销该账号全部 token。
 */
class ClientTwoFactorLoginTest extends TestCase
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
        RateLimiter::clear('client-2fa:127.0.0.1');
    }

    public function test_password_login_without_two_factor_issues_token_directly(): void
    {
        $user = $this->createClient();

        $this->postJson('/api/v2/client/login', [
            'account' => $user->email,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '')
            ->assertJsonMissingPath('data.requires_2fa')
            ->assertJsonPath('data.user.id', (int) $user->id);
    }

    public function test_password_login_with_two_factor_returns_challenge_without_token(): void
    {
        $user = $this->createClient();
        $this->enableTwoFactor($user);

        $response = $this->postJson('/api/v2/client/login', [
            'account' => $user->email,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('data.requires_2fa', true)
            ->assertJsonPath('data.token', '')
            ->assertJsonPath('data.methods', ['totp', 'recovery'])
            ->assertJsonPath('data.login_method', 'password')
            ->assertJsonPath('data.can_self_recover', true);

        $challenge = (string) $response->json('data.challenge_token');
        $this->assertNotSame('', $challenge);

        // 最关键的断言：挑战阶段一个 token 都不许签发
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
        // 也不算「登录成功」，不改 last_login
        $this->assertNull($user->fresh()->last_login_at);
    }

    public function test_totp_code_completes_login_and_issues_token(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);

        $challenge = $this->requestChallenge($user);

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.user.id', (int) $user->id)
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '');

        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_client_two_factor_login_blocks_disabled_account_and_issues_browser_session_cookie(): void
    {
        config([
            'app.url' => 'https://api.example.test',
            'app.client_console_url' => 'https://console.example.test',
            'sanctum.expiration' => 1440,
        ]);

        // 1. 挑战签发后账号被禁用：第二步必须 403 拒绝且不签发 token
        $disabledUser = $this->createClient();
        $disabledSecret = $this->enableTwoFactor($disabledUser);
        $challenge1 = $this->requestChallenge($disabledUser);
        $disabledUser->update(['status' => 0]);

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge1,
            'code' => $this->totp->codeForTimestamp($disabledSecret, time()),
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $disabledUser->id)->count());

        // 2. 正常客户在浏览器模式下完成 2FA：剥离明文 token 并下发 HttpOnly Cookie
        RateLimiter::clear('client-2fa:127.0.0.1');
        $activeUser = $this->createClient();
        $activeSecret = $this->enableTwoFactor($activeUser);
        $challenge2 = $this->requestChallenge($activeUser);

        $response = $this->withHeaders([
            'X-Browser-Session' => 'v1',
            'Origin' => 'https://console.example.test',
        ])->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge2,
            'code' => $this->totp->codeForTimestamp($activeSecret, time()),
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonMissingPath('data.token')
            ->assertJsonPath('data.browser_session.authenticated', true)
            ->assertJsonPath('data.user.id', (int) $activeUser->id);

        $cookieName = app(BrowserSessionService::class)->cookieName('client');
        $sessionCookie = collect($response->headers->getCookies())
            ->first(static fn ($cookie): bool => $cookie->getName() === $cookieName);
        $this->assertNotNull($sessionCookie, '客户端 2FA 浏览器登录必须下发 HttpOnly Cookie');
        $this->assertTrue($sessionCookie->isHttpOnly());
    }

    public function test_wrong_code_counts_failures_and_locks_after_five_attempts(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);
        $valid = $this->totp->codeForTimestamp($secret, time());
        $wrong = $valid === '000000' ? '111111' : '000000';

        $challenge = $this->requestChallenge($user);

        for ($attempt = 1; $attempt <= UserTwoFactor::MAX_FAILED_ATTEMPTS; $attempt++) {
            RateLimiter::clear('client-2fa:127.0.0.1');

            $this->postJson('/api/v2/client/login/2fa', [
                'challenge_token' => $challenge,
                'code' => $wrong,
            ])
                ->assertStatus(422)
                ->assertJsonPath('code', 42200);
        }

        $record = UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->firstOrFail();
        $this->assertNotNull($record->locked_until, '连续失败 5 次必须写入锁定时间');
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());

        // 锁定期间即便验证码正确也不放行
        RateLimiter::clear('client-2fa:127.0.0.1');
        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertStatus(429)
            ->assertJsonPath('code', 42900);
    }

    public function test_recovery_code_is_single_use(): void
    {
        $user = $this->createClient();
        // enableTwoFactor 只返回 secret 字符串，拿恢复码列表要走完整 capture
        $fixture = $this->enableAndCapture($user);
        $recoveryCode = (string) $fixture['recovery_codes'][0];

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $this->requestChallenge($user),
            'recovery_code' => $recoveryCode,
        ])
            ->assertOk()
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '');

        // 同一个恢复码再换一次 token 必须失败（used_at 已置位）
        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $this->requestChallenge($user),
            'recovery_code' => $recoveryCode,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 未用过的另一个码仍然有效（说明只作废了被消费的那一条）
        RateLimiter::clear('client-2fa:127.0.0.1');
        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $this->requestChallenge($user),
            'recovery_code' => strtolower((string) $fixture['recovery_codes'][1]),
        ])
            ->assertOk()
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '');
    }

    public function test_challenge_cannot_be_replayed(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);
        $challenge = $this->requestChallenge($user);

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])->assertOk();

        RateLimiter::clear('client-2fa:127.0.0.1');

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_expired_challenge_is_rejected(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);
        $challenge = $this->requestChallenge($user);

        // 模拟 TTL 到期（redis_volatile 在测试里是 array store，直接清空等效于全部过期）
        Cache::store('redis_volatile')->flush();

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_challenge_bound_to_user_agent(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);

        $challenge = $this->withHeaders(['User-Agent' => 'browser-a'])
            ->postJson('/api/v2/client/login', ['account' => $user->email, 'password' => self::PASSWORD])
            ->json('data.challenge_token');

        $this->withHeaders(['User-Agent' => 'browser-b'])
            ->postJson('/api/v2/client/login/2fa', [
                'challenge_token' => (string) $challenge,
                'code' => $this->totp->codeForTimestamp($secret, time()),
            ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_request_body_cannot_choose_the_identity(): void
    {
        $user = $this->createClient();
        $this->enableTwoFactor($user);
        $victim = $this->createClient();
        $victimSecret = $this->enableTwoFactor($victim);

        $challenge = $this->requestChallenge($user);

        // 请求体里塞别人的 user_id / account 必须被忽略：身份只从 challenge 解出
        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($victimSecret, time()),
            'user_id' => (int) $victim->id,
            'user_type' => UserTwoFactor::TYPE_ADMIN,
            'account' => $victim->email,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $victim->id)->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_code_login_is_also_challenged(): void
    {
        $user = $this->createClient();
        $this->enableTwoFactor($user);

        app(VerificationCodeService::class)->storeEmailCode('guest', (string) $user->email, '123456', 10, 'login');

        $this->postJson('/api/v2/client/auth/login-by-code', [
            'account' => $user->email,
            'code' => '123456',
        ])
            ->assertOk()
            ->assertJsonPath('data.requires_2fa', true)
            ->assertJsonPath('data.token', '')
            ->assertJsonPath('data.login_method', 'code')
            ->assertJsonPath('data.can_self_recover', false);

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_self_recovery_rejects_code_and_social_challenges_and_password_reset_cooldown(): void
    {
        $capturedCode = '';
        $notificationMock = $this->mock(NotificationService::class);
        $notificationMock->shouldReceive('sendEmailCode')
            ->once()
            ->andReturnUsing(function (string $email, string $code) use (&$capturedCode): void {
                $capturedCode = $code;
            });

        $user = $this->createClient();
        $this->enableTwoFactor($user);
        $user->createToken('existing-device');

        // 1. 验证码登录触发的挑战不得走邮箱/手机自助恢复（阻断单因素清空 2FA）
        app(VerificationCodeService::class)->storeEmailCode('guest', (string) $user->email, '123456', 10, 'login');
        $codeChallenge = (string) $this->postJson('/api/v2/client/auth/login-by-code', [
            'account' => $user->email,
            'code' => '123456',
        ])->json('data.challenge_token');

        $this->postJson('/api/v2/client/auth/2fa/recover/email', [
            'challenge_token' => $codeChallenge,
            'email' => $user->email,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->postJson('/api/v2/client/auth/2fa/recover/phone', [
            'challenge_token' => $codeChallenge,
            'phone' => $user->phone,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 2. 社交登录触发的挑战同样拒绝自助恢复
        $socialChallenge = app(LoginChallengeService::class)->issue(
            UserTwoFactor::TYPE_CLIENT,
            (int) $user->id,
            'social',
            '127.0.0.1',
            null,
            hash('sha256', (string) $user->password),
        )['challenge_token'];

        $this->postJson('/api/v2/client/auth/2fa/recover/email', [
            'challenge_token' => $socialChallenge,
            'email' => $user->email,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 3. 刚重置过密码（24 小时冷却期内），即便密码登录触发的挑战也拒绝自助清空 2FA
        $newPassword = 'ResetPass@123';
        app(AuthService::class)->resetClientPassword($user, $newPassword);
        $user->refresh();

        $postResetChallenge = (string) $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->postJson('/api/v2/client/login', [
                'account' => $user->email,
                'password' => $newPassword,
            ])->json('data.challenge_token');

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->postJson('/api/v2/client/auth/2fa/recover/email', [
                'challenge_token' => $postResetChallenge,
                'email' => $user->email,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 仅清除易失 Redis 缓存后，持久化在 DB 中的 recovery_blocked_until 仍必须阻断自助恢复
        Cache::store('redis_volatile')->forget(AuthService::passwordResetCooldownKey((int) $user->id));
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->postJson('/api/v2/client/auth/2fa/recover/email', [
                'challenge_token' => $postResetChallenge,
                'email' => $user->email,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 清除持久化冷却期后，正常密码登录触发的挑战才可以通过邮箱验证码完成恢复并吊销所有 token
        UserTwoFactor::query()
            ->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)
            ->update(['recovery_blocked_until' => null]);
        $user->createToken('before-recovery-token');

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])
            ->postJson('/api/v2/client/auth/2fa/recover/email', [
                'challenge_token' => $postResetChallenge,
                'email' => $user->email,
            ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertMatchesRegularExpression('/^\d{6}$/', $capturedCode);

        // 紧接着同一目标再次发码应被 MessageRateLimitService 拦截（1 分钟 1 条）
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])
            ->postJson('/api/v2/client/auth/2fa/recover/email', [
                'challenge_token' => $postResetChallenge,
                'email' => $user->email,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])
            ->postJson('/api/v2/client/auth/2fa/recover/email/verify', [
                'challenge_token' => $postResetChallenge,
                'email' => $user->email,
                'code' => $capturedCode,
            ])
            ->assertOk()
            ->assertJsonPath('data.recovered', true);

        $this->assertFalse(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists()
        );
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_password_change_invalidates_inflight_client_two_factor_challenge(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);
        $challenge = $this->requestChallenge($user);

        // 在途期间修改密码
        $user->update(['password' => 'UpdatedPass@123']);

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 挑战已作废，再次尝试返回 410
        RateLimiter::clear('client-2fa:127.0.0.1');
        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_client_disable_and_recovery_codes_enforce_password_risk_lockout_and_captcha_independent_2fa_lock(): void
    {
        // 即便人机验证插件处于启用态，2FA 与密码二次确认风控也绝不失效（captchaActive: false）
        $geeTestMock = $this->mock(GeeTestService::class);
        $geeTestMock->shouldReceive('isEnabled')->andReturn(true);

        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);
        Sanctum::actingAs($user);
        $code = $this->totp->codeForTimestamp($secret, time());

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v2/client/auth/2fa/disable', [
                'password' => 'wrong-pass-'.$i,
                'code' => $code,
            ])->assertStatus(422);
        }

        // 第 6 次命中限流/风控 429
        $this->postJson('/api/v2/client/auth/2fa/disable', [
            'password' => self::PASSWORD,
            'code' => $code,
        ])->assertStatus(429);

        // 换到 recovery-codes 端点，密码风控锁同样生效
        $this->postJson('/api/v2/client/auth/2fa/recovery-codes', [
            'password' => self::PASSWORD,
            'code' => $code,
        ])
            ->assertStatus(429)
            ->assertJsonPath('code', 42900);
    }

    public function test_disable_requires_password_step_up_and_revokes_every_token(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);
        $user->createToken('client-token');
        $user->createToken('another-device');

        Sanctum::actingAs($user);

        // 密码错：直接拒绝，且 2FA 仍然有效
        $this->postJson('/api/v2/client/auth/2fa/disable', [
            'password' => 'wrong-password',
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])->assertStatus(422);

        $this->assertTrue(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists()
        );

        // 只有密码、没有验证码：422（step-up 两个因素都要）
        $this->postJson('/api/v2/client/auth/2fa/disable', [
            'password' => self::PASSWORD,
        ])->assertStatus(422);

        // 同时提交 code 与 recovery_code：422（严禁一次尝试双凭据）
        $this->postJson('/api/v2/client/auth/2fa/disable', [
            'password' => self::PASSWORD,
            'code' => $this->totp->codeForTimestamp($secret, time()),
            'recovery_code' => 'ABCDE12345',
        ])->assertStatus(422);

        $this->postJson('/api/v2/client/auth/2fa/disable', [
            'password' => self::PASSWORD,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertFalse(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists()
        );
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_setup_returns_secret_once_with_recovery_codes(): void
    {
        $user = $this->createClient();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v2/client/auth/2fa/setup', [
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('data.recovery_codes', fn (mixed $codes): bool => is_array($codes) && count($codes) === 10);

        $payload = (array) $response->json('data');
        $this->assertArrayHasKey('secret', $payload);
        $this->assertStringContainsString('otpauth://totp/', (string) $payload['otpauth_uri']);
        $this->assertNotSame('', (string) $payload['setup_token']);

        // 库里的密钥必须是密文，且不等于明文
        $record = UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->firstOrFail();
        $this->assertNull($record->enabled_at, '未确认前不得标记为已启用');
        $this->assertNotSame($payload['secret'], (string) DB::table('user_two_factors')->where('id', $record->id)->value('secret_cipher'));

        // 状态接口只暴露 enabled / 剩余恢复码数，绝不回显密钥
        $this->getJson('/api/v2/client/auth/2fa/status')
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.pending_setup', true)
            ->assertJsonPath('data.recovery_codes_remaining', 10)
            ->assertJsonMissingPath('data.secret');
    }

    public function test_enable_blocks_totp_replay_within_window_and_records_consumed_step(): void
    {
        $user = $this->createClient();
        Sanctum::actingAs($user);

        $setup = (array) $this->postJson('/api/v2/client/auth/2fa/setup', [
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->json('data');

        $secret = (string) $setup['secret'];
        $setupToken = (string) $setup['setup_token'];
        $code = $this->totp->codeForTimestamp($secret, time());
        $matchedStep = $this->totp->verifyCodeStep($secret, $code);
        $this->assertNotNull($matchedStep);

        // 1. 预置同时间步已消费标记：enable() 必须拦截重放且保持未启用
        $replayKey = sprintf('2fa:totp:used:%s:%d:%d', UserTwoFactor::TYPE_CLIENT, (int) $user->id, $matchedStep);
        Cache::store('redis_volatile')->add($replayKey, 1, 90);

        $this->postJson('/api/v2/client/auth/2fa/enable', [
            'setup_token' => $setupToken,
            'code' => $code,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '验证码已被使用，请等待下一个验证码后再试');

        $record = UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->firstOrFail();
        $this->assertNull($record->enabled_at);

        // 2. 移除标记后启用成功，并写入同时间步防重放标记阻断后续 login/2fa 重放
        Cache::store('redis_volatile')->forget($replayKey);

        $this->postJson('/api/v2/client/auth/2fa/enable', [
            'setup_token' => $setupToken,
            'code' => $code,
        ])->assertOk();

        $this->assertTrue(Cache::store('redis_volatile')->has($replayKey));

        $challenge = $this->requestChallenge($user);
        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $code,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
    }

    public function test_failed_recovery_code_and_analytics_requests_do_not_log_raw_secrets(): void
    {
        $rawRecoveryCode = 'SECRETRECV';
        $rawAnalyticsSnippet = '<script>window.__PRIVATE_ANALYTICS_TOKEN__="do-not-log";</script>';

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => 'missing-challenge-for-log-test',
            'recovery_code' => $rawRecoveryCode,
        ])->assertStatus(410);

        $this->postJson('/api/v2/admin/settings', [
            'group' => 'basic',
            'settings' => [
                'analytics_head_code' => $rawAnalyticsSnippet,
            ],
        ])->assertUnauthorized();

        $recentOpLogs = DB::table('operation_logs')
            ->orderByDesc('id')
            ->limit(10)
            ->pluck('context')
            ->implode("\n");
        $this->assertStringNotContainsString($rawRecoveryCode, $recentOpLogs);
        $this->assertStringNotContainsString('__PRIVATE_ANALYTICS_TOKEN__', $recentOpLogs);

        if (Schema::hasTable('activity_logs')) {
            $recentActivityLogs = DB::table('activity_logs')
                ->orderByDesc('id')
                ->limit(10)
                ->pluck('context')
                ->implode("\n");
            $this->assertStringNotContainsString($rawRecoveryCode, $recentActivityLogs);
            $this->assertStringNotContainsString('__PRIVATE_ANALYTICS_TOKEN__', $recentActivityLogs);
        }
    }

    public function test_first_bind_with_two_factor_requires_step_up_and_blocks_24h_self_recovery(): void
    {
        $user = User::query()->create([
            'email' => 'client-2fa-bind-'.bin2hex(random_bytes(4)).'@example.com',
            'password' => self::PASSWORD,
            'phone' => '',
            'status' => 1,
            'nickname' => 'Client 2FA Bind',
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
        ]);
        $secret = $this->enableTwoFactor($user);

        Sanctum::actingAs($user);

        // /auth/info 返回 has_password 与 two_factor_enabled
        $this->getJson('/api/v2/client/auth/info')
            ->assertOk()
            ->assertJsonPath('data.has_password', true)
            ->assertJsonPath('data.two_factor_enabled', true);

        $newPhone = '15'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        app(VerificationCodeService::class)->storePhoneCode((int) $user->id, $newPhone, '111111', purpose: 'bind_phone');

        // 已开 2FA 首次绑定：仅传密码不传 2FA 码必须 422 拒绝
        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $newPhone,
            'code' => '111111',
            'password' => self::PASSWORD,
        ])->assertStatus(422)->assertJsonPath('code', 42200);

        // 传入密码 + 2FA 码完成 Step-Up 后绑定成功
        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $newPhone,
            'code' => '111111',
            'password' => self::PASSWORD,
            'two_factor_code' => $this->totp->codeForTimestamp($secret, time()),
        ])->assertOk();

        $this->assertSame($newPhone, $user->fresh()->phone);
        $this->assertTrue(AuthService::hasContactChangeCooldown((int) $user->id));

        // 绑定后的 24 小时冷却期内，通过密码登录拿到的 2FA 挑战必须阻断邮箱/手机自助恢复
        $challenge = $this->requestChallenge($user);
        $this->postJson('/api/v2/client/auth/2fa/recover/phone', [
            'challenge_token' => $challenge,
            'phone' => $newPhone,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '手机或邮箱刚发生绑定或变更，24 小时内暂不可自助关闭两步验证，请使用恢复码或联系客服');

        $this->postJson('/api/v2/client/auth/2fa/recover/email', [
            'challenge_token' => $challenge,
            'email' => $user->email,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '手机或邮箱刚发生绑定或变更，24 小时内暂不可自助关闭两步验证，请使用恢复码或联系客服');
    }

    public function test_pure_oauth_user_cannot_setup_two_factor_and_admin_can_reset_client_two_factor(): void
    {
        // 1. 纯 OAuth 无可用密码账号（!oauth_unusable:）禁止开启 2FA
        $oauthUser = $this->createClient();
        DB::table('users')
            ->where('id', (int) $oauthUser->id)
            ->update(['password' => '!oauth_unusable:'.bin2hex(random_bytes(16))]);
        $oauthUser->refresh();

        Sanctum::actingAs($oauthUser);
        $this->getJson('/api/v2/client/auth/info')
            ->assertOk()
            ->assertJsonPath('data.has_password', false)
            ->assertJsonPath('data.two_factor_enabled', false);

        $this->postJson('/api/v2/client/auth/2fa/setup')
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '请先设置登录密码后再开启两步验证');

        // 2. 管理端重置客户 2FA：无 user.manage 权限返回 403；有权限则清空 2FA、吊销全部 token 并写审计
        $targetClient = $this->createClient();
        $this->enableTwoFactor($targetClient);
        $targetClient->createToken('client-session-1');

        $readOnlyRole = Role::query()->create([
            'name' => 'client-2fa-readonly-'.bin2hex(random_bytes(4)),
            'label' => 'Read Only',
            'permissions' => [AdminPermissions::USER_LIST],
        ]);
        $readOnlyAdmin = AdminUser::query()->create([
            'username' => 'client-2fa-ro-'.bin2hex(random_bytes(4)),
            'password' => self::PASSWORD,
            'nickname' => 'RO Admin',
            'email' => 'client-2fa-ro-'.bin2hex(random_bytes(4)).'@example.com',
            'role_id' => (int) $readOnlyRole->id,
            'status' => 1,
        ]);

        Sanctum::actingAs($readOnlyAdmin);
        $this->deleteJson('/api/v2/admin/users/'.$targetClient->id.'/2fa')
            ->assertForbidden();
        $this->assertTrue(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $targetClient->id)->exists()
        );

        $managerRole = Role::query()->create([
            'name' => 'client-2fa-mgr-'.bin2hex(random_bytes(4)),
            'label' => 'User Manager',
            'permissions' => [AdminPermissions::USER_MANAGE],
        ]);
        $managerAdmin = AdminUser::query()->create([
            'username' => 'client-2fa-mgr-'.bin2hex(random_bytes(4)),
            'password' => self::PASSWORD,
            'nickname' => 'User Manager Admin',
            'email' => 'client-2fa-mgr-'.bin2hex(random_bytes(4)).'@example.com',
            'role_id' => (int) $managerRole->id,
            'status' => 1,
        ]);

        Sanctum::actingAs($managerAdmin);
        $this->deleteJson('/api/v2/admin/users/'.$targetClient->id.'/2fa')
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertFalse(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $targetClient->id)->exists()
        );
        $this->assertSame(
            0,
            DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->where('tokenable_id', (int) $targetClient->id)
                ->count()
        );
        $this->assertDatabaseHas('operation_logs', [
            'action' => 'admin.user.two_factor.reset',
            'user_id' => (int) $managerAdmin->id,
            'subject_id' => (int) $targetClient->id,
        ]);
    }

    public function test_first_step_two_factor_challenge_preserves_ip_risk_bucket_until_second_step_succeeds(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);
        $clientIp = '10.20.30.40';
        $normalizedAccount = strtolower((string) $user->email);
        $ipBucketKey = 'login-risk:ip:'.sha1(LoginRiskControlService::SCOPE_CLIENT.'|'.$clientIp);
        $accountIpBucketKey = 'login-risk:account-ip:'.sha1(LoginRiskControlService::SCOPE_CLIENT.'|'.$normalizedAccount.'|'.$clientIp);
        RateLimiter::clear($ipBucketKey);
        RateLimiter::clear($accountIpBucketKey);

        // 先打 4 次错误密码累积 IP 与账号+IP 风控计数
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::clear('client-auth-login:'.$clientIp);
            $this->withServerVariables(['REMOTE_ADDR' => $clientIp])
                ->postJson('/api/v2/client/login', [
                    'account' => $user->email,
                    'password' => 'WrongPass@'.$i,
                ])
                ->assertStatus(422);
        }

        $this->assertSame(4, RateLimiter::attempts($ipBucketKey));
        $this->assertSame(4, RateLimiter::attempts($accountIpBucketKey));

        // 第一步密码正确但返回 requires_2fa=true：绝不能清零风控桶
        RateLimiter::clear('client-auth-login:'.$clientIp);
        $challenge = (string) $this->withServerVariables(['REMOTE_ADDR' => $clientIp])
            ->postJson('/api/v2/client/login', [
                'account' => $user->email,
                'password' => self::PASSWORD,
            ])
            ->assertOk()
            ->assertJsonPath('data.requires_2fa', true)
            ->json('data.challenge_token');

        $this->assertSame(4, RateLimiter::attempts($ipBucketKey), '第一步进入 2FA 挑战时不得清零 IP 风控桶');
        $this->assertSame(4, RateLimiter::attempts($accountIpBucketKey), '第一步进入 2FA 挑战时不得清零账号+IP 风控桶');

        // 第二步 2FA 校验通过后，风控桶才被清理
        RateLimiter::clear('client-2fa:'.$clientIp);
        $this->withServerVariables(['REMOTE_ADDR' => $clientIp])
            ->postJson('/api/v2/client/login/2fa', [
                'challenge_token' => $challenge,
                'code' => $this->totp->codeForTimestamp($secret, time()),
            ])
            ->assertOk();

        $this->assertSame(0, RateLimiter::attempts($ipBucketKey));
        $this->assertSame(0, RateLimiter::attempts($accountIpBucketKey));
    }

    public function test_setup_requires_password_step_up_and_enable_requires_verified_setup_token(): void
    {
        $user = $this->createClient();
        Sanctum::actingAs($user);

        // 缺少密码 -> 422
        $this->postJson('/api/v2/client/auth/2fa/setup', [])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '请输入当前登录密码');

        // 错误密码 -> 422
        $this->postJson('/api/v2/client/auth/2fa/setup', [
            'password' => self::PASSWORD.'-wrong',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '登录密码错误');

        // 正确密码 -> 200，且如果缓存中缺失 step_up_verified=true 标记，enable 必须 fail-closed 拒绝
        $setup = (array) $this->postJson('/api/v2/client/auth/2fa/setup', [
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->json('data');

        $setupToken = (string) $setup['setup_token'];
        $secret = (string) $setup['secret'];
        Cache::store('redis_volatile')->put('2fa:setup:'.sha1($setupToken), [
            'user_type' => UserTwoFactor::TYPE_CLIENT,
            'user_id' => (int) $user->id,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ], now()->addMinutes(5));

        $this->postJson('/api/v2/client/auth/2fa/enable', [
            'setup_token' => $setupToken,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_phone_recovery_normalizes_country_code_and_separators(): void
    {
        $capturedSmsCode = '';
        $smsMock = $this->mock(SmsService::class);
        $smsMock->shouldReceive('sendVerifyCode')
            ->once()
            ->andReturnUsing(function (string $phone, string $code) use (&$capturedSmsCode): void {
                $capturedSmsCode = $code;
            });

        $user = $this->createClient();
        $this->enableTwoFactor($user);
        $challenge = $this->requestChallenge($user);

        $formattedPhone = '+86 '.substr((string) $user->phone, 0, 3).'-'.substr((string) $user->phone, 3, 4).'-'.substr((string) $user->phone, 7);

        $this->postJson('/api/v2/client/auth/2fa/recover/phone', [
            'challenge_token' => $challenge,
            'phone' => $formattedPhone,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertMatchesRegularExpression('/^\d{6}$/', $capturedSmsCode);

        $this->postJson('/api/v2/client/auth/2fa/recover/phone/verify', [
            'challenge_token' => $challenge,
            'phone' => $formattedPhone,
            'code' => $capturedSmsCode,
        ])
            ->assertOk()
            ->assertJsonPath('data.recovered', true);

        $this->assertFalse(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists()
        );
    }

    private function createClient(): User
    {
        return User::query()->create([
            'email' => 'client-2fa-'.bin2hex(random_bytes(4)).'@example.com',
            'password' => self::PASSWORD,
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Client 2FA',
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
        ]);
    }

    /**
     * 走真实的服务层完成绑定（与前端扫描二维码 + 输码同一条路径）。
     *
     * @return string 明文 secret，用于在测试里算当前验证码
     */
    private function enableTwoFactor(User $user): string
    {
        return $this->enableAndCapture($user)['secret'];
    }

    /**
     * @return array{secret: string, recovery_codes: list<string>}
     */
    private function enableAndCapture(User $user): array
    {
        $service = app(TwoFactorService::class);

        $setup = $service->setup(
            UserTwoFactor::TYPE_CLIENT,
            (int) $user->id,
            (string) $user->email,
            'TuraIDC Test',
            self::PASSWORD,
            '127.0.0.1',
        );

        $service->enable(
            UserTwoFactor::TYPE_CLIENT,
            (int) $user->id,
            $setup['setup_token'],
            // 使用前一个有效时间步（window=1）完成绑定，避免enable防重放消耗掉当前时间步影响后续断言
            $this->totp->codeForTimestamp($setup['secret'], time() - 30),
            '127.0.0.1',
        );

        return [
            'secret' => $setup['secret'],
            'recovery_codes' => $setup['recovery_codes'],
        ];
    }

    private function requestChallenge(User $user): string
    {
        RateLimiter::clear('client-auth-login:127.0.0.1');

        return (string) $this->postJson('/api/v2/client/login', [
            'account' => $user->email,
            'password' => self::PASSWORD,
        ])->json('data.challenge_token');
    }
}
