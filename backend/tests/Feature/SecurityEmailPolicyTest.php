<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Jobs\SendLoginVerificationCodeJob;
use App\Models\ApiKey;
use App\Models\SecurityEmailBlock;
use App\Models\Setting;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\GeeTestService;
use App\Services\Auth\VerificationCodeService;
use App\Services\Security\EmailPolicyService;
use App\Services\Security\IpBlockService;
use App\Services\System\NotificationService;
use App\Services\System\SettingService;
use App\Services\System\SmsService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SecurityEmailPolicyTest extends TestCase
{
    use DatabaseTransactions;

    private string $tempFeedPath = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempFeedPath = sys_get_temp_dir().'/turaidc-email-feed-'.bin2hex(random_bytes(6)).'.php';
        config()->set('security_access.email_ban_feed_path', $this->tempFeedPath);
        config()->set('security_access.email_ban.auto_ban_ip_enabled', false);
        EmailPolicyService::flushLocalCache();
        app(EmailPolicyService::class)->invalidateDynamicCache();

        // 关闭验证码插件以聚焦邮箱白名单与黑名单逻辑
        $captchaMock = $this->createMock(GeeTestService::class);
        $captchaMock->method('isEnabled')->willReturn(false);
        $this->app->instance(GeeTestService::class, $captchaMock);
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        EmailPolicyService::flushLocalCache();
        if ($this->tempFeedPath !== '' && is_file($this->tempFeedPath)) {
            @unlink($this->tempFeedPath);
        }

        parent::tearDown();
    }

    public function test_whitelist_blocks_disallowed_domain_plus_alias_gmail_dots_and_duplicate_gmail(): void
    {
        Setting::setValues(SettingService::SECURITY_ACCESS_GROUP, [
            'email_domain_whitelist_enabled' => '1',
            'email_domain_whitelist' => 'qq.com,gmail.com',
            'email_block_plus_alias' => '1',
            'email_block_gmail_dots' => '1',
        ]);

        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())->method('sendEmailCode');
        $this->app->instance(NotificationService::class, $notifications);

        // 1. 伪后缀 evilqq.com 必须被精确匹配拦截，不能按 ends_with 放行
        $this->postJson('/api/v2/client/auth/email-code', [
            'email' => 'attacker@evilqq.com',
            'purpose' => 'register',
        ])->assertStatus(422)->assertJsonPath('code', 42200);

        // 2. + 子地址别名被拦截
        $this->postJson('/api/v2/client/auth/email-code', [
            'email' => 'alice+tag@qq.com',
            'purpose' => 'register',
        ])->assertStatus(422)->assertJsonPath('code', 42200);

        // 3. Gmail 本地部点号变体被拦截
        $this->postJson('/api/v2/client/auth/email-code', [
            'email' => 'a.l.i.c.e@gmail.com',
            'purpose' => 'register',
        ])->assertStatus(422)->assertJsonPath('code', 42200);

        // 4. 合法白名单邮箱发码放行（阳性对照）
        $suffix = bin2hex(random_bytes(4));
        $allowedEmail = "valid{$suffix}@qq.com";
        RateLimiter::clear('client-auth-email-code|127.0.0.1');
        $this->postJson('/api/v2/client/auth/email-code', [
            'email' => $allowedEmail,
            'purpose' => 'register',
        ])->assertOk()->assertJsonPath('code', 0);

        // 5. Gmail 同源防马甲：即便关闭点号开关，已存在 canonical_email 时变体注册仍被拦截
        Setting::setValues(SettingService::SECURITY_ACCESS_GROUP, [
            'email_domain_whitelist_enabled' => '1',
            'email_domain_whitelist' => 'qq.com,gmail.com',
            'email_block_plus_alias' => '0',
            'email_block_gmail_dots' => '0',
        ]);

        $gmailBase = 'dedup'.bin2hex(random_bytes(4));
        $this->createClientUser(['email' => $gmailBase.'@gmail.com']);

        $variantEmail = substr($gmailBase, 0, 3).'.'.substr($gmailBase, 3).'@gmail.com';
        app(VerificationCodeService::class)->storeEmailCode('guest', $variantEmail, '123456', purpose: 'register');

        $this->postJson('/api/v2/client/register', [
            'account' => $variantEmail,
            'password' => 'StrongPass@123',
            'code' => '123456',
        ])->assertStatus(422)->assertJsonPath('code', 42200);
    }

    public function test_dynamic_blocks_are_loaded_from_database_when_cache_reads_fail(): void
    {
        SecurityEmailBlock::query()->create([
            'match_type' => SecurityEmailBlock::TYPE_DOMAIN,
            'pattern' => 'blocked.example.test',
            'pattern_hash' => SecurityEmailBlock::buildHash(SecurityEmailBlock::TYPE_DOMAIN, 'blocked.example.test'),
            'status' => 1,
            'source' => SecurityEmailBlock::SOURCE_MANUAL,
            'reason' => '测试规则',
        ]);
        Cache::shouldReceive('store')->with('redis_volatile')->andThrow(new \RuntimeException('缓存暂时不可用'));

        $this->assertTrue(app(EmailPolicyService::class)->isBanned('client@blocked.example.test'));
        $this->assertFalse(app(EmailPolicyService::class)->isBanned('client@allowed.example.test'));
    }

    public function test_unavailable_database_does_not_disable_email_policy(): void
    {
        Setting::setValue(SettingService::SECURITY_ACCESS_GROUP, 'email_domain_whitelist_enabled', '1');
        Cache::shouldReceive('get')->andThrow(new \RuntimeException('缓存暂时不可用'));
        Cache::shouldReceive('store')->with('redis_volatile')->andThrow(new \RuntimeException('缓存暂时不可用'));
        $connection = DB::connection();
        $connection->beforeExecuting(function (string $query, array $bindings) use ($connection): void {
            if (str_contains($query, 'from `settings`') || str_contains($query, 'from `security_email_blocks`')) {
                throw new QueryException($connection->getName(), $query, $bindings, new \RuntimeException('暂时无法查询'));
            }
        });

        $policy = app(EmailPolicyService::class);
        foreach ([$policy->whitelistConfig(...), fn () => $policy->isBanned('client@fixture.test')] as $check) {
            try {
                $check();
                $this->fail('无法读取准入规则时必须拒绝继续');
            } catch (BusinessException $exception) {
                $this->assertSame(503, $exception->render()->getStatusCode());
            }
        }
    }

    public function test_static_opcache_feed_blocks_all_canonical_variants_across_auth_endpoints(): void
    {
        $base = 'feedban'.bin2hex(random_bytes(4));
        app(EmailPolicyService::class)->compileFeedFile([
            "{$base}@gmail.com",
        ], $this->tempFeedPath);

        $variants = [
            "{$base}@gmail.com",
            strtoupper($base).'@GMAIL.COM',
            substr($base, 0, 3).'.'.substr($base, 3).'+tag@googlemail.com',
        ];

        foreach ($variants as $variant) {
            RateLimiter::clear('client-auth-login|127.0.0.1');
            $this->postJson('/api/v2/client/login', [
                'account' => $variant,
                'password' => 'StrongPass@123',
            ])->assertStatus(403)->assertJsonPath('code', EmailPolicyService::BANNED_ERROR_CODE);

            RateLimiter::clear('client-auth-email-code|127.0.0.1');
            $this->postJson('/api/v2/client/auth/email-code', [
                'email' => $variant,
                'purpose' => 'register',
            ])->assertStatus(403)->assertJsonPath('code', EmailPolicyService::BANNED_ERROR_CODE);

            RateLimiter::clear('client-auth-reset-password|127.0.0.1');
            $this->postJson('/api/v2/client/auth/reset-password', [
                'account' => $variant,
                'code' => '123456',
                'password' => 'NewPass@123456',
                'password_confirmation' => 'NewPass@123456',
            ])->assertStatus(403)->assertJsonPath('code', EmailPolicyService::BANNED_ERROR_CODE);
        }
    }

    public function test_banning_email_completely_revokes_existing_user_and_blocks_phone_login_bypass(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $email = "abusive{$suffix}@example.test";
        $phone = '138'.str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
        $user = $this->createClientUser([
            'email' => $email,
            'phone' => $phone,
            'password' => 'StrongPass@123',
        ]);

        // 预先签发 Sanctum Token 与启用态 API Key
        $plainToken = $user->createToken('client-token')->plainTextToken;
        $initialVersion = (int) ($user->api_access_version ?? 0);
        $apiKey = ApiKey::query()->create([
            'api_access_version' => $initialVersion,
            'user_id' => (int) $user->id,
            'name' => 'test-key',
            'key_prefix' => 'tura_test',
            'secret_hash' => hash('sha256', 'secret-'.$suffix),
            'secret_last4' => '1234',
            'scopes' => ['services:read'],
            'status' => ApiKey::STATUS_ENABLED,
        ]);

        // 拉黑该邮箱（规范化）
        $result = app(EmailPolicyService::class)->ban(
            rawTarget: $email,
            matchType: SecurityEmailBlock::TYPE_CANONICAL,
            reason: '批量恶意滥用',
        );

        $this->assertSame(1, $result['disabled_users']);
        $this->assertSame(1, $result['revoked_tokens']);
        $this->assertSame(1, $result['disabled_api_keys']);

        $user->refresh();
        $apiKey->refresh();
        $this->assertSame(0, (int) $user->status);
        $this->assertSame($initialVersion + 1, (int) $user->api_access_version);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(ApiKey::STATUS_DISABLED, $apiKey->status);

        // 旧 Bearer Token 立即失效
        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->getJson('/api/v2/client/auth/info')
            ->assertStatus(401);

        // 防手机号登录绕过：即使用手机号登录同一账号，也会因关联邮箱在黑名单被 40308 拒掉
        RateLimiter::clear('client-auth-login|127.0.0.1');
        $this->postJson('/api/v2/client/login', [
            'account' => $phone,
            'password' => 'StrongPass@123',
        ])->assertStatus(403)->assertJsonPath('code', EmailPolicyService::BANNED_ERROR_CODE);
    }

    public function test_domain_ban_blocks_subdomains_and_suppresses_anonymous_login_code_delivery(): void
    {
        $domain = 'disposable-'.bin2hex(random_bytes(4)).'.test';
        $user = $this->createClientUser(['email' => "u1@sub.{$domain}"]);

        // 整域拉黑（暂不改 status，验证 EnsureClientAuthenticated 实时 O(1) 兜底与发码静默拦截）
        app(EmailPolicyService::class)->ban(
            rawTarget: $domain,
            matchType: SecurityEmailBlock::TYPE_DOMAIN,
            reason: '一次性邮箱域名',
            enforceExistingUsers: false,
        );

        // 在线会话即刻被 EnsureClientAuthenticated 拦截
        Sanctum::actingAs($user);
        $this->getJson('/api/v2/client/auth/info')
            ->assertStatus(403)
            ->assertJsonPath('code', EmailPolicyService::BANNED_ERROR_CODE);

        // 匿名登录发码后台 Job 不发送邮件
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->never())->method('sendEmailCode');
        $sms = $this->createMock(SmsService::class);
        $sms->expects($this->never())->method('sendVerifyCode');

        (new SendLoginVerificationCodeJob('email', (string) $user->email, 'guest'))
            ->handle(app(AuthService::class), app(VerificationCodeService::class), $notifications, $sms);
    }

    public function test_auto_bans_ip_after_repeated_banned_email_probes(): void
    {
        config()->set('security_access.email_ban.auto_ban_ip_enabled', true);
        config()->set('security_access.email_ban.auto_ban_ip_threshold', 2);
        config()->set('security_access.email_ban.auto_ban_ip_window_seconds', 600);
        config()->set('security_access.email_ban.auto_ban_ip_duration_seconds', 3600);

        $attackerIp = '203.0.113.45';
        $bannedEmail = 'probe'.bin2hex(random_bytes(4)).'@example.test';
        app(EmailPolicyService::class)->ban($bannedEmail, SecurityEmailBlock::TYPE_CANONICAL, enforceExistingUsers: false);

        for ($i = 0; $i < 2; $i++) {
            RateLimiter::clear('client-auth-login|'.$attackerIp);
            $this->withServerVariables(['REMOTE_ADDR' => $attackerIp])
                ->postJson('/api/v2/client/login', [
                    'account' => $bannedEmail,
                    'password' => 'AnyPass@123',
                ])->assertStatus(403)->assertJsonPath('code', EmailPolicyService::BANNED_ERROR_CODE);
        }

        // 第 3 次请求已被前置 BlockDangerousIps 中间件挡在 40309
        $this->withServerVariables(['REMOTE_ADDR' => $attackerIp])
            ->getJson('/api/v2/site/product-types')
            ->assertStatus(403)
            ->assertJsonPath('code', IpBlockService::BLOCKED_ERROR_CODE);

        app(IpBlockService::class)->clearTempBan($attackerIp);
        app(IpBlockService::class)->unblockTarget($attackerIp);
    }

    private function createClientUser(array $attributes = []): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create(array_merge([
            'email' => "sec-test-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => '安全测试用户',
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
        ], $attributes));
    }
}
