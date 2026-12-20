<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Constants\ProductType;
use App\Exceptions\BusinessException;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\TicketUpstreamUploadThrottle;
use App\Http\Middleware\VerifyTicketUpstreamCallbackSignature;
use App\Jobs\SendLoginVerificationCodeJob;
use App\Models\AdminUser;
use App\Models\ApiKey;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\Role;
use App\Models\SecondProductGroup;
use App\Models\SecurityEmailBlock;
use App\Models\Setting;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\GeeTestService;
use App\Services\Auth\VerificationCodeService;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\Security\EmailPolicyService;
use App\Services\Site\SeoRenderService;
use App\Services\System\NotificationService;
use App\Services\System\SettingService;
use App\Services\System\SmsService;
use App\Services\Ticket\TicketDeliveryService;
use App\Services\ZjmfUpstream\UpstreamCredentialPolicy;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use TuraIDC\Plugins\Addons\ZjmfBridge\Logic\ZjmfBridge;
use TuraIDC\Plugins\Addons\ZjmfBridge\Models\AgentApplication;
use TuraIDC\Plugins\Addons\ZjmfBridge\Services\ZjmfSignatureService;

class AuthCallbackSeoBoundaryFixTest extends TestCase
{
    use DatabaseTransactions;

    private string $tempFeedPath = '';

    private string $shellPath = '';

    protected function setUp(): void
    {
        parent::setUp();

        app(PluginFileLoader::class)->ensureLoaded(
            app(PluginScanner::class)->requireManifest('addons', 'zjmf_bridge')
        );

        $this->tempFeedPath = sys_get_temp_dir().'/email-ban-boundary-'.bin2hex(random_bytes(4)).'.php';
        config()->set('security_access.email_ban_feed_path', $this->tempFeedPath);
        EmailPolicyService::flushLocalCache();
        Setting::forgetCachedGroup(SettingService::SECURITY_ACCESS_GROUP);
        Setting::forgetCachedGroup('ticket_upstream');
        Setting::setValues(SettingService::SECURITY_ACCESS_GROUP, [
            'email_domain_whitelist_enabled' => '0',
            'email_domain_whitelist' => '',
            'email_block_plus_alias' => '0',
            'email_block_gmail_dots' => '0',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->tempFeedPath !== '' && is_file($this->tempFeedPath)) {
            @unlink($this->tempFeedPath);
        }
        if ($this->shellPath !== '' && is_file($this->shellPath)) {
            @unlink($this->shellPath);
        }
        config()->set('security_access.admin_access.allowed_ips', []);
        EmailPolicyService::flushLocalCache();
        Setting::forgetCachedGroup(SettingService::SECURITY_ACCESS_GROUP);
        Setting::forgetCachedGroup('ticket_upstream');

        parent::tearDown();
    }

    public function test_gmail_reset_password_bypasses_registration_dedup_and_prevents_enumeration(): void
    {
        Bus::fake();

        Setting::setValues(SettingService::SECURITY_ACCESS_GROUP, [
            'email_domain_whitelist_enabled' => '1',
            'email_domain_whitelist' => 'qq.com',
            'email_block_plus_alias' => '1',
            'email_block_gmail_dots' => '1',
        ]);

        $registered = $this->createClientUser(['email' => 'reset.gmail.'.bin2hex(random_bytes(4)).'@gmail.com']);
        $unregistered = 'missing.gmail.'.bin2hex(random_bytes(4)).'@gmail.com';
        $dottedVariant = 'r.e.s.e.t+'.bin2hex(random_bytes(3)).'@gmail.com';

        $responses = [];
        foreach ([$registered->email, $unregistered, $dottedVariant] as $target) {
            RateLimiter::clear('client-auth-email-code|127.0.0.1');
            $res = $this->postJson('/api/v2/client/auth/email-code', [
                'email' => $target,
                'purpose' => 'reset_password',
            ])->assertOk()->assertJsonPath('code', 0)->json();
            unset($res['timestamp']);
            $responses[] = $res;
        }

        $this->assertSame($responses[0], $responses[1]);
        $this->assertSame($responses[0], $responses[2]);
        Bus::assertDispatchedAfterResponse(SendLoginVerificationCodeJob::class, 3);

        // 重置用途验证码在 Job 中必须存入 reset_password 命名空间，且不能跨用途用于登录
        $sentCode = '';
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())->method('sendEmailCode')
            ->willReturnCallback(function (string $account, string $code) use (&$sentCode): void {
                $sentCode = $code;
            });
        $sms = $this->createMock(SmsService::class);
        $sms->expects($this->never())->method('sendVerifyCode');

        (new SendLoginVerificationCodeJob('email', (string) $registered->email, 'guest', 'reset_password'))
            ->handle(app(AuthService::class), app(VerificationCodeService::class), $notifications, $sms);

        $this->assertNotSame('', $sentCode);
        $this->postJson('/api/v2/client/auth/login-by-code', [
            'account' => $registered->email,
            'code' => $sentCode,
        ])->assertStatus(422);

        $this->postJson('/api/v2/client/auth/reset-password', [
            'account' => $registered->email,
            'code' => $sentCode,
            'password' => 'ResetPass@123',
            'password_confirmation' => 'ResetPass@123',
        ])->assertOk();
    }

    public function test_phone_reset_password_uses_anonymous_response(): void
    {
        Bus::fake();
        $user = $this->createClientUser();
        $missingPhone = '139'.random_int(10000000, 99999999);

        RateLimiter::clear('client-auth-phone-code|127.0.0.1');
        $first = $this->postJson('/api/v2/client/auth/phone-code', [
            'phone' => $user->phone,
            'purpose' => 'reset_password',
        ])->assertOk()->json();
        unset($first['timestamp']);

        RateLimiter::clear('client-auth-phone-code|127.0.0.1');
        $second = $this->postJson('/api/v2/client/auth/phone-code', [
            'phone' => $missingPhone,
            'purpose' => 'reset_password',
        ])->assertOk()->json();
        unset($second['timestamp']);

        $this->assertSame($first, $second);
        Bus::assertDispatchedAfterResponse(SendLoginVerificationCodeJob::class, 2);
    }

    public function test_password_update_soft_lock_and_admin_login_as_mutation_block(): void
    {
        // 即使行为验证插件开启，已登录改密与支付宝改绑也必须强制启用软锁定
        $this->mock(GeeTestService::class)->shouldReceive('isEnabled')->andReturnTrue();

        $user = $this->createClientUser();
        Sanctum::actingAs($user);

        $passwordThrottleKey = 'client-auth-password-update'.sha1((string) $user->id);

        for ($i = 0; $i < 5; $i++) {
            RateLimiter::clear($passwordThrottleKey);
            $this->putJson('/api/v2/client/password', [
                'oldPassword' => 'WrongOldPass@'.$i,
                'newPassword' => 'TestValidPass@123',
                'confirmPassword' => 'TestValidPass@123',
            ])->assertStatus(422);
        }

        RateLimiter::clear($passwordThrottleKey);
        $this->putJson('/api/v2/client/password', [
            'oldPassword' => 'Temp@123456',
            'newPassword' => 'TestValidPass@123',
            'confirmPassword' => 'TestValidPass@123',
        ])->assertStatus(429)
            ->assertJsonPath('code', 42900);

        // 管理员代登录签发的 token 权限收窄并禁止调用敏感账户变更接口
        config([
            'app.client_console_url' => 'https://console.example.test',
            'app.admin_url' => 'https://admin.example.test',
        ]);
        $issued = app(AuthService::class)->issueAdminLoginAsCode($user, [
            'ip_address' => '127.0.0.1',
            'user_agent' => 'AdminBrowser/1.0',
        ]);
        $exchanged = app(AuthService::class)->exchangeAdminLoginAsCode(
            $issued['login_code'],
            '127.0.0.1',
            'AdminBrowser/1.0'
        );
        $impersonationToken = (string) ($exchanged['token'] ?? '');
        $this->assertNotSame('', $impersonationToken);

        RateLimiter::clear($passwordThrottleKey);
        app('auth')->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$impersonationToken)
            ->putJson('/api/v2/client/password', [
                'oldPassword' => 'Temp@123456',
                'newPassword' => 'TestValidPass@123',
                'confirmPassword' => 'TestValidPass@123',
            ])->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$impersonationToken)
            ->putJson('/api/v2/client/auth/alipay-account', [
                'real_name' => '张三',
                'account' => '13800138000',
                'code' => '123456',
                'password' => 'Temp@123456',
            ])->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$impersonationToken)
            ->putJson('/api/v2/client/auth/phone', [
                'phone' => '13800138001',
                'code' => '123456',
            ])->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$impersonationToken)
            ->putJson('/api/v2/client/auth/email', [
                'email' => 'changed-'.bin2hex(random_bytes(4)).'@example.com',
                'code' => '123456',
            ])->assertStatus(403);
    }

    public function test_admin_update_own_password_enforces_soft_lock(): void
    {
        $this->mock(GeeTestService::class)->shouldReceive('isEnabled')->andReturnTrue();

        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'admin-soft-lock-'.$suffix,
            'label' => 'Admin Soft Lock',
            'permissions' => [AdminPermissions::ALL],
        ]);
        $admin = AdminUser::query()->create([
            'username' => 'admin-lock-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
        Sanctum::actingAs($admin);

        for ($i = 0; $i < 5; $i++) {
            RateLimiter::clear('admin-auth-password-update|'.(int) $admin->id);
            RateLimiter::clear('admin-auth-password-update|127.0.0.1');
            $this->putJson('/api/v2/admin/auth/password', [
                'current_password' => 'WrongPass@'.$i,
                'password' => 'NewAdmin@123456',
                'password_confirmation' => 'NewAdmin@123456',
            ])->assertStatus(422);
        }

        RateLimiter::clear('admin-auth-password-update|'.(int) $admin->id);
        RateLimiter::clear('admin-auth-password-update|127.0.0.1');
        $this->putJson('/api/v2/admin/auth/password', [
            'current_password' => 'Temp@123456',
            'password' => 'NewAdmin@123456',
            'password_confirmation' => 'NewAdmin@123456',
        ])->assertStatus(429);
    }

    public function test_login_as_code_invalidates_on_password_change_admin_revocation_and_ip_mismatch(): void
    {
        config([
            'app.client_console_url' => 'https://console.example.test',
            'app.admin_url' => 'https://admin.example.test',
        ]);

        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'login-as-role-'.$suffix,
            'label' => 'Login As Role',
            'permissions' => [AdminPermissions::USER_LOGIN_AS],
        ]);
        $admin = AdminUser::query()->create([
            'username' => 'login-as-admin-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
        $user = $this->createClientUser();
        $auth = app(AuthService::class);

        // 1. IP 不匹配拒绝兑换
        $issued1 = $auth->issueAdminLoginAsCode($user, [
            'admin_id' => (int) $admin->id,
            'ip_address' => '198.51.100.10',
            'user_agent' => 'AdminBrowser/1.0',
        ]);
        try {
            $auth->exchangeAdminLoginAsCode($issued1['login_code'], '203.0.113.99', 'AdminBrowser/1.0');
            $this->fail('IP 不匹配不得兑换');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
        }

        // 2. 目标用户改密后旧代登录凭证作废
        $issued2 = $auth->issueAdminLoginAsCode($user, [
            'admin_id' => (int) $admin->id,
            'ip_address' => '198.51.100.10',
            'user_agent' => 'AdminBrowser/1.0',
        ]);
        $user->forceFill(['password' => 'ChangedPass@123'])->save();
        try {
            $auth->exchangeAdminLoginAsCode($issued2['login_code'], '198.51.100.10', 'AdminBrowser/1.0');
            $this->fail('目标用户改密后代登录凭证必须失效');
        } catch (BusinessException $exception) {
            $this->assertSame(41000, $exception->getErrorCode());
        }

        // 3. 签发管理员被撤权后旧代登录凭证拒绝兑换
        $issued3 = $auth->issueAdminLoginAsCode($user, [
            'admin_id' => (int) $admin->id,
            'ip_address' => '198.51.100.10',
            'user_agent' => 'AdminBrowser/1.0',
        ]);
        $role->update(['permissions' => [AdminPermissions::USER_LIST]]);
        try {
            $auth->exchangeAdminLoginAsCode($issued3['login_code'], '198.51.100.10', 'AdminBrowser/1.0');
            $this->fail('签发管理员失去权限后代登录凭证不得兑换');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
        }
    }

    public function test_banned_email_and_non_bcrypt_login_oracle_guards(): void
    {
        $user = $this->createClientUser();
        DB::table('users')->where('id', (int) $user->id)->update(['password' => '###'.md5('legacy')]);
        $user->refresh();

        // 非 bcrypt 迁移账号在密码登录时不再提前泄露“旧站迁移账号”差异文案
        RateLimiter::clear('client-auth-login|127.0.0.1');
        $this->postJson('/api/v2/client/login', [
            'account' => $user->email,
            'password' => 'WrongPassword123',
        ])->assertStatus(422)->assertJsonPath('message', '账号或密码错误');

        // 封禁邮箱同时拦住 UpstreamCredentialPolicy、AuthenticateApiKey 与 ZjmfBridge::apiLogin
        app(EmailPolicyService::class)->ban(
            (string) $user->email,
            SecurityEmailBlock::TYPE_EXACT,
            '封禁测试',
            enforceExistingUsers: false
        );

        $user->forceFill([
            'status' => 1,
            'api_access_status' => 'approved',
            'api_open' => 1,
            'api_access_version' => 1,
        ])->save();

        $this->assertNotSame('', app(UpstreamCredentialPolicy::class)->rejectionReason($user, '127.0.0.1'));

        $rawApiKey = 'bridge-ban-key-'.bin2hex(random_bytes(8));
        AgentApplication::query()->forceCreate([
            'user_id' => (int) $user->id,
            'status' => 'approved',
            'api_key_hash' => hash('sha256', $rawApiKey),
            'api_key_ciphertext' => $rawApiKey,
            'api_access_version' => 1,
        ]);
        config(['zjmf_bridge.secret' => 'bridge-ban-secret']);
        $bridgeResp = app(ZjmfBridge::class)->execute([
            'action' => 'zjmf.dispatch',
            'payload' => ['route_name' => 'auth.api_login', 'body' => ['api_key' => $rawApiKey]],
        ]);
        $this->assertFalse($bridgeResp['success']);
        $this->assertSame('该邮箱已被永久封禁，无法访问', $bridgeResp['message'] ?? null);

        $secret = 'open-key-secret-'.bin2hex(random_bytes(8));
        ApiKey::query()->create([
            'api_access_version' => 1,
            'user_id' => (int) $user->id,
            'name' => 'ban-check',
            'key_prefix' => 'tura_ban',
            'secret_hash' => hash('sha256', $secret),
            'secret_last4' => '9999',
            'scopes' => ['services:read'],
            'status' => ApiKey::STATUS_ENABLED,
        ]);
        config(['open_api.enabled' => true]);
        $req = Request::create('/api/v2/open/services', 'GET', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$secret,
        ]);
        $resp = app(AuthenticateApiKey::class)->handle($req, fn () => response('ok'), 'services', 'read');
        $this->assertSame(403, $resp->getStatusCode());
    }

    public function test_callback_signature_and_upload_ipv6_allowlist_hardening(): void
    {
        // 1. 未知回调路径 fail-closed 返回 403
        $middleware = new VerifyTicketUpstreamCallbackSignature(app(TicketDeliveryService::class));
        $unknownResp = $middleware->handle(
            Request::create('/api/unknown/upstream/callback', 'POST'),
            fn () => response('ok')
        );
        $this->assertSame(403, $unknownResp->getStatusCode());

        // 2. modern 回调带 timestamp / nonce 时校验新鲜度与防重放
        $secret = bin2hex(random_bytes(16));
        config(['ticket_upstream.callback_secret' => $secret]);

        $signModern = static function (array $payload) use ($secret): array {
            $sort = static function (array &$arr) use (&$sort): void {
                if (! array_is_list($arr)) {
                    ksort($arr);
                }
                foreach ($arr as &$v) {
                    if (is_array($v)) {
                        $sort($v);
                    }
                }
                unset($v);
            };
            $signed = $payload;
            $sort($signed);
            $payload['signature'] = hash_hmac('sha256', (string) json_encode($signed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $secret);

            return $payload;
        };

        $expired = $signModern([
            'tid' => '100',
            'timestamp' => (string) (time() - 600),
            'nonce' => 'n-expired-'.bin2hex(random_bytes(4)),
        ]);
        $expiredResp = $middleware->handle(
            Request::create('/api/v2/client/tickets/upstream/replies', 'POST', $expired),
            fn () => response('ok')
        );
        $this->assertSame(401, $expiredResp->getStatusCode());

        $fresh = $signModern([
            'tid' => '100',
            'meta' => ['z' => 1, 'a' => 2],
            'timestamp' => (string) time(),
            'nonce' => 'n-fresh-'.bin2hex(random_bytes(4)),
        ]);
        $okResp = $middleware->handle(
            Request::create('/api/v2/client/tickets/upstream/replies', 'POST', $fresh),
            fn () => response('ok')
        );
        $this->assertSame(200, $okResp->getStatusCode());

        $replayResp = $middleware->handle(
            Request::create('/api/v2/client/tickets/upstream/replies', 'POST', $fresh),
            fn () => response('ok')
        );
        $this->assertSame(401, $replayResp->getStatusCode());

        // 同 nonce 在不同 tid 维度独立隔离
        $otherTid = $signModern([
            'tid' => '101',
            'meta' => ['z' => 1, 'a' => 2],
            'timestamp' => $fresh['timestamp'],
            'nonce' => $fresh['nonce'],
        ]);
        $this->assertSame(200, $middleware->handle(
            Request::create('/api/v2/client/tickets/upstream/replies', 'POST', $otherTid),
            fn () => response('ok')
        )->getStatusCode());

        // 下游瞬时 5xx 或抛异常时释放 nonce，允许上游在 10 分钟内合法重试
        $retryable = $signModern([
            'tid' => '102',
            'timestamp' => (string) time(),
            'nonce' => 'n-retry-'.bin2hex(random_bytes(4)),
        ]);
        $this->assertSame(503, $middleware->handle(
            Request::create('/api/v2/client/tickets/upstream/replies', 'POST', $retryable),
            fn () => response('transient error', 503)
        )->getStatusCode());
        try {
            $middleware->handle(
                Request::create('/api/v2/client/tickets/upstream/replies', 'POST', $retryable),
                static function (): never {
                    throw new \RuntimeException('db lock timeout');
                }
            );
            $this->fail('应向上抛出下游异常');
        } catch (\RuntimeException $exception) {
            $this->assertSame('db lock timeout', $exception->getMessage());
        }
        $this->assertSame(200, $middleware->handle(
            Request::create('/api/v2/client/tickets/upstream/replies', 'POST', $retryable),
            fn () => response('ok')
        )->getStatusCode());
        $this->assertSame(401, $middleware->handle(
            Request::create('/api/v2/client/tickets/upstream/replies', 'POST', $retryable),
            fn () => response('ok')
        )->getStatusCode());

        // 3. 上传节流支持 IPv6 CIDR 白名单
        Setting::setValues('ticket_upstream', [
            'upload_image_enabled' => '1',
            'allowed_ips' => '2001:db8::/32',
            'block_non_whitelisted' => '1',
            'rate_limit' => '1',
        ]);
        $uploadThrottle = new TicketUpstreamUploadThrottle;
        $ipv6Allowed = Request::create('/upload_image', 'POST', server: ['REMOTE_ADDR' => '2001:db8:abcd::1']);
        $this->assertSame(200, $uploadThrottle->handle($ipv6Allowed, fn () => response('ok'))->getStatusCode());

        $ipv6Blocked = Request::create('/upload_image', 'POST', server: ['REMOTE_ADDR' => '2001:db9::1']);
        $blockedPayload = json_decode((string) $uploadThrottle->handle($ipv6Blocked, fn () => response('ok'))->getContent(), true);
        $this->assertSame(403, $blockedPayload['status'] ?? null);

        // 4. ZjmfSignatureService nonce TTL 为 tolerance * 2
        config([
            'zjmf_bridge.secret' => 'bridge-ttl-secret',
            'zjmf_bridge.app_id' => 'bridge-ttl-app',
            'zjmf_bridge.allowed_ips' => ['127.0.0.1'],
            'zjmf_bridge.signature_tolerance' => 300,
        ]);
        $ts = time();
        $nonce = 'nonce-ttl-'.bin2hex(random_bytes(4));
        $sigService = new ZjmfSignatureService;
        $sigReq = Request::create('/zjmf/v1/user', 'GET', server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_ZJMF_APP_ID' => 'bridge-ttl-app',
            'HTTP_X_ZJMF_TIMESTAMP' => (string) $ts,
            'HTTP_X_ZJMF_NONCE' => $nonce,
        ]);
        $sigReq->headers->set('X-ZJMF-Signature', $sigService->sign($sigReq, 'bridge-ttl-secret', $ts, $nonce));
        $originalCache = Cache::getFacadeRoot();
        try {
            Cache::shouldReceive('add')
                ->once()
                ->withArgs(static fn (string $key, mixed $value, int $ttl): bool => str_starts_with($key, 'zjmf_bridge:nonce:') && $value === true && $ttl === 600)
                ->andReturn(true);
            $this->assertTrue($sigService->verify($sigReq)['ok']);
        } finally {
            Cache::swap($originalCache);
        }
    }

    public function test_seo_four_segment_product_solutions_detail_404_and_cache_key_safety(): void
    {
        $this->shellPath = (string) tempnam(sys_get_temp_dir(), 'seo-boundary-shell-');
        file_put_contents($this->shellPath, '<!DOCTYPE html><html><head><title>默认</title></head><body><div id="app"></div></body></html>');
        config(['idc.seo.frontend_shell_url' => 'file://'.$this->shellPath]);
        Cache::flush();

        $seo = app(SeoRenderService::class);

        // solutions/{key} 渲染详情，未知 key 与多段静态页返回 404
        $solutionOk = $seo->render('solutions/ecommerce');
        $this->assertSame(200, $solutionOk['status']);
        $this->assertStringContainsString('/solutions/ecommerce', $solutionOk['html']);
        $this->assertSame(404, $seo->render('solutions/not-exists')['status']);
        $this->assertSame(404, $seo->render('about/extra')['status']);
        $this->assertSame(404, $seo->render('notices/not-a-number')['status']);
        $this->assertSame(404, $seo->render('products/999999999')['status']);

        // 构造层级商品校验 4 段路径渲染与规范 canonical
        $suffix = bin2hex(random_bytes(4));
        $first = FirstProductGroup::query()->where('code', 'vps')->first();
        $createdFirst = false;
        if (! $first) {
            $first = FirstProductGroup::query()->create([
                'code' => 'vps',
                'product_type' => ProductType::normalizeBusinessValueFromMenuCode('vps'),
                'name' => ProductType::labelOf('vps'),
                'slug' => 'vps',
                'description' => '',
                'sort_order' => 0,
                'is_visible' => 1,
                'is_system' => 1,
            ]);
            $createdFirst = true;
        }
        $second = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $first->id,
            'name' => 'SEO4Seg-'.$suffix,
            'slug' => 'seo4seg-'.$suffix,
            'description' => '',
            'sort_order' => 0,
            'is_visible' => 1,
        ]);
        $third = ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $second->id,
            'name' => 'SEO4Child-'.$suffix,
            'slug' => 'seo4child-'.$suffix,
            'description' => '',
            'sort_order' => 0,
            'is_visible' => 1,
        ]);
        $product = Product::query()->create([
            'name' => 'SEO 4-Segment Product',
            'product_type' => 'vps',
            'product_group_id' => (int) $third->id,
            'service_type_code' => ProductType::businessValueForFirstGroup($first, $first->product_type),
            'remark' => '四段商品路径测试说明',
            'description' => '<p>四段路径详情正文</p>',
            'pricing' => ['monthly' => '99.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 2,
            'status' => 1,
            'sort_order' => 0,
            'auto_setup' => 1,
        ]);

        try {
            $typeSlug = trim((string) ($first->slug ?: $first->code));
            $fourSegPath = "products/{$typeSlug}/{$second->id}/{$third->id}/{$product->id}";
            $rendered = $seo->render($fourSegPath);
            $this->assertSame(200, $rendered['status']);
            $this->assertStringContainsString('/'.$fourSegPath, $rendered['html']);
            $this->assertStringContainsString('四段路径详情正文', $rendered['html']);

            // 错配分组 ID 必须返回 404
            $this->assertSame(404, $seo->render("products/{$typeSlug}/999999/{$third->id}/{$product->id}")['status']);

            // /seo/www/{path} 挂载安全响应头
            $this->get('/seo/www/about')
                ->assertOk()
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        } finally {
            $product->forceDelete();
            $third->delete();
            $second->delete();
            if ($createdFirst) {
                $first->delete();
            }
        }
    }

    public function test_admin_ip_allowlist_and_untrusted_proxy_protection(): void
    {
        config()->set('security_access.admin_access.allowed_ips', ['198.51.100.0/24', '2001:db8:cafe::/48']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
            ->postJson('/api/v2/admin/login', ['username' => 'nobody', 'password' => 'bad'])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        // 默认不信任公网或任意内网 IP（仅信任 127.0.0.1, ::1）伪造 X-Forwarded-For
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.10'])
            ->postJson('/api/v2/admin/login', ['username' => 'nobody', 'password' => 'bad'])
            ->assertStatus(403);

        // 白名单内直连放行进入常规鉴权（非 403 IP 拦截）
        RateLimiter::clear('v2-admin-login|198.51.100.10');
        $allowedResponse = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->postJson('/api/v2/admin/login', ['username' => 'missing-admin-'.bin2hex(random_bytes(3)), 'password' => 'bad']);
        $this->assertNotSame(403, $allowedResponse->getStatusCode());

        config()->set('trustedproxy.proxies', ['10.1.2.3']);
        $proxiedResponse = $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.20'])
            ->postJson('/api/v2/admin/login', ['username' => 'missing-admin-'.bin2hex(random_bytes(3)), 'password' => 'bad']);
        $this->assertNotSame(403, $proxiedResponse->getStatusCode());
    }

    private function createClientUser(array $attributes = []): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create(array_merge([
            'email' => "sec-fix-{$suffix}@example.com",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => '边界测试用户',
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
            'login_email_alert' => 0,
            'login_notify' => 0,
            'login_location_alert' => 0,
            'password_change_alert' => 0,
            'phone_change_alert' => 0,
            'email_change_alert' => 0,
            'marketing_alert' => 0,
        ], $attributes));
    }
}
