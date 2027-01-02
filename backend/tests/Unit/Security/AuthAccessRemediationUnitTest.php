<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Contracts\Integrations\Social\SocialLoginProvider;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Admin\V2\UserController;
use App\Http\Controllers\Client\V2\PasskeyController as ClientPasskeyController;
use App\Http\Controllers\Client\V2\SocialAuthController;
use App\Http\Requests\Client\V2\Auth\RegisterRequest;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Services\Auth\AuthService;
use App\Services\Auth\GeeTestService;
use App\Services\Auth\LegacyPasswordVerifier;
use App\Services\Auth\LoginRiskControlService;
use App\Services\Auth\SocialLoginPluginResolver;
use App\Services\Auth\SocialLoginService;
use App\Services\Auth\TwoFactor\LoginChallengeService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\Auth\VerificationCodeService;
use App\Services\Auth\WebAuthn\WebAuthnService;
use App\Services\Integrations\Plugins\IntegrationDriverBindingResolver;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use App\Services\Referral\ReferralService;
use App\Services\System\NotificationService;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Services\User\AdminRoleBridgeService;
use App\Support\AdminPermissions;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;
use TuraIDC\Plugins\Captcha\Corptcha\Lib\CorptchaCaptchaService;
use TuraIDC\Plugins\Captcha\Turnstile\Lib\TurnstileCaptchaService;

/**
 * SEC-001 / SEC-002 / SEC-003 / SEC-006 / SEC-007 / SEC-008 / SEC-021 / SEC-022 / SEC-023
 * 离线单元测试（无 MySQL 依赖）：覆盖负向安全边界与正向防回归契约。
 */
final class AuthAccessRemediationUnitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.default', 'array');
        config()->set('cache.stores.redis_volatile', ['driver' => 'array', 'serialize' => false]);
        Cache::store('array')->flush();
        Cache::store('redis_volatile')->flush();
    }

    // ------------------------------------------------------------------ SEC-001

    public function test_sec_001_client_passkey_step_up_blocks_missing_factor_and_accepts_all_valid_factors(): void
    {
        $user = new User;
        $user->id = 101;
        $user->email = 'passkey-stepup@example.test';
        $user->phone = '13800138000';
        $user->status = 1;

        $twoFactor = Mockery::mock(TwoFactorService::class);
        $twoFactor->shouldReceive('enabledFor')->andReturn(false);
        $twoFactor->shouldReceive('verifyStepUp')
            ->once()
            ->with(UserTwoFactor::TYPE_CLIENT, 101, 'Secret@123', null, null, '198.51.100.1', true);

        $authService = $this->makeAuthService($twoFactor);
        $webAuthn = new WebAuthnService;

        // 负向：未提供任何验证因子必须 422 拒绝
        try {
            $authService->verifyClientPasskeyStepUp($user, [], '198.51.100.1', 'Mozilla/5.0', $twoFactor, $webAuthn);
            $this->fail('缺少 Step-Up 因子应被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // 正向 1：密码 Step-Up 通过
        $authService->verifyClientPasskeyStepUp(
            $user,
            ['password' => 'Secret@123'],
            '198.51.100.1',
            'Mozilla/5.0',
            $twoFactor,
            $webAuthn,
        );

        // 正向 2：无密码/纯 OAuth 用户使用一次性 Passkey Step-Up Proof 令牌通过，且严禁重放和跨 UA 使用
        $proof = $webAuthn->issueStepUpProof(UserTwoFactor::TYPE_CLIENT, 101, 'Mozilla/5.0');

        // 跨 UA 使用必须拒绝（不消费原令牌前先测试新令牌防干扰）
        $crossUaProof = $webAuthn->issueStepUpProof(UserTwoFactor::TYPE_CLIENT, 101, 'Mozilla/5.0');
        try {
            $authService->verifyClientPasskeyStepUp(
                $user,
                ['step_up_token' => $crossUaProof],
                '198.51.100.1',
                'Different-UA/1.0',
                $twoFactor,
                $webAuthn,
            );
            $this->fail('跨 UA 使用 step_up_token 应被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(41000, $exception->getErrorCode());
        }

        $authService->verifyClientPasskeyStepUp(
            $user,
            ['step_up_token' => $proof],
            '198.51.100.1',
            'Mozilla/5.0',
            $twoFactor,
            $webAuthn,
        );

        // 重放同一个 step_up_token 必须拒绝
        try {
            $authService->verifyClientPasskeyStepUp(
                $user,
                ['step_up_token' => $proof],
                '198.51.100.1',
                'Mozilla/5.0',
                $twoFactor,
                $webAuthn,
            );
            $this->fail('重放 step_up_token 应被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(41000, $exception->getErrorCode());
        }

        // 正向 3：无密码/纯 OAuth 用户使用已绑定邮箱验证码完成 Step-Up（严格仅接受 passkey_step_up，不回退 verify_bound_email）
        $codeService = Mockery::mock(VerificationCodeService::class);
        $codeService->shouldReceive('verifyEmailCode')
            ->once()
            ->with(101, 'passkey-stepup@example.test', '654321', 'passkey_step_up')
            ->andReturn(true);
        $codeService->shouldReceive('verifyEmailCode')
            ->once()
            ->with(101, 'passkey-stepup@example.test', '999999', 'passkey_step_up')
            ->andReturn(false);
        $codeService->shouldNotReceive('verifyEmailCode')
            ->with(101, 'passkey-stepup@example.test', Mockery::any(), 'verify_bound_email');
        $this->app->instance(VerificationCodeService::class, $codeService);

        $authService->verifyClientPasskeyStepUp(
            $user,
            ['email_code' => '654321'],
            '198.51.100.1',
            'Mozilla/5.0',
            $twoFactor,
            $webAuthn,
        );

        try {
            $authService->verifyClientPasskeyStepUp(
                $user,
                ['email_code' => '999999'],
                '198.51.100.1',
                'Mozilla/5.0',
                $twoFactor,
                $webAuthn,
            );
            $this->fail('非 passkey_step_up 场景验证码必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // 正向 4：已开启 2FA 用户仅凭 TOTP 验证码即可完成 Step-Up（不死锁无密码账号）
        $twoFactorEnabled = Mockery::mock(TwoFactorService::class);
        $twoFactorEnabled->shouldReceive('enabledFor')->with(UserTwoFactor::TYPE_CLIENT, 101)->andReturn(true);
        $twoFactorEnabled->shouldReceive('verifySecondFactorStepUp')
            ->once()
            ->with(UserTwoFactor::TYPE_CLIENT, 101, '123456', null, '198.51.100.1');

        $authService2fa = $this->makeAuthService($twoFactorEnabled);
        $authService2fa->verifyClientPasskeyStepUp(
            $user,
            ['code' => '123456'],
            '198.51.100.1',
            'Mozilla/5.0',
            $twoFactorEnabled,
            $webAuthn,
        );

        $this->assertTrue(true);
    }

    public function test_sec_001_webauthn_register_rejects_challenge_without_step_up_marker_when_required(): void
    {
        config()->set('app.url', 'https://api.example.test');
        $webAuthn = new WebAuthnService;

        $token = implode('-', ['unverified', 'stepup', 'challenge', 'sample', '1234567890']);
        Cache::store('redis_volatile')->put('webauthn:challenge:'.hash('sha256', $token), [
            'challenge' => base64_encode('raw-challenge-bytes'),
            'purpose' => 'register',
            'user_type' => UserTwoFactor::TYPE_CLIENT,
            'user_id' => 202,
            'rp_id' => 'api.example.test',
            'ua_hash' => null,
            'step_up_verified' => false,
        ], 300);

        $this->app->instance('request', Request::create('https://api.example.test/api/v2/client/auth/passkey/register', 'POST'));

        try {
            $webAuthn->register(
                UserTwoFactor::TYPE_CLIENT,
                202,
                [
                    'challenge_token' => $token,
                    'client_data_json' => 'AAAA',
                    'attestation_object' => 'AAAA',
                ],
                null,
                requireStepUp: true,
            );
            $this->fail('未标记 step_up_verified 的注册挑战在 requireStepUp=true 时必须 403 拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
            $this->assertSame(403, $exception->getCode());
        }
    }

    public function test_sec_001_admin_revoke_user_passkeys_route_and_client_controller_contract(): void
    {
        $routes = Route::getRoutes();
        $matched = null;
        foreach ($routes as $route) {
            if ($route->uri() === 'api/v2/admin/users/{user}/passkeys' && in_array('DELETE', $route->methods(), true)) {
                $matched = $route;
                break;
            }
        }

        $this->assertNotNull($matched, '管理端撤销客户 Passkey 路由 DELETE /api/v2/admin/users/{user}/passkeys 必须注册');
        $this->assertSame(UserController::class.'@revokePasskeys', $matched->getActionName());
        $this->assertContains('permission:'.AdminPermissions::USER_MANAGE, $matched->middleware());

        // 校验客户端 PasskeyController::registerOptions 与 destroy 参数均为 ClientPasskeyStepUpRequest
        $registerOptionsParams = (new ReflectionMethod(ClientPasskeyController::class, 'registerOptions'))->getParameters();
        $destroyParams = (new ReflectionMethod(ClientPasskeyController::class, 'destroy'))->getParameters();
        $this->assertStringEndsWith('ClientPasskeyStepUpRequest', (string) $registerOptionsParams[0]->getType());
        $this->assertStringEndsWith('ClientPasskeyStepUpRequest', (string) $destroyParams[0]->getType());
    }

    // ------------------------------------------------------------------ SEC-002 & SEC-003

    public function test_sec_002_setting_service_hard_denies_dedicated_and_unknown_groups_and_checks_domain_permissions(): void
    {
        $service = new SettingService;
        $superAdmin = $this->makeAdminStub([AdminPermissions::ALL]);
        $settingsAdmin = $this->makeAdminStub([
            AdminPermissions::SETTINGS_VIEW,
            AdminPermissions::SETTINGS_MANAGE,
            AdminPermissions::SETTINGS_SECRET_REVEAL,
        ]);
        $productAdmin = $this->makeAdminStub([
            AdminPermissions::SETTINGS_VIEW,
            AdminPermissions::SETTINGS_MANAGE,
            AdminPermissions::PRODUCT_LIST,
            AdminPermissions::PRODUCT_MANAGE,
        ]);

        // 负向 1：专用控制器分组即便是超管也严禁经通用 /settings 访问
        foreach (['ticket_upstream', 'ticket_pre_reply', 'open_api', 'ai'] as $dedicatedGroup) {
            foreach ([SettingService::GENERIC_OPERATION_READ, SettingService::GENERIC_OPERATION_WRITE, SettingService::GENERIC_OPERATION_SECRET] as $op) {
                try {
                    $service->assertGenericGroupAuthorized($dedicatedGroup, $op, $superAdmin);
                    $this->fail("专用分组 {$dedicatedGroup} ({$op}) 必须硬拒绝 403");
                } catch (BusinessException $exception) {
                    $this->assertSame(40300, $exception->getErrorCode());
                    $this->assertSame(403, $exception->getCode());
                }
            }

            try {
                $service->getGroupSettings($dedicatedGroup);
                $this->fail("getGroupSettings({$dedicatedGroup}) 必须硬拒绝 403");
            } catch (BusinessException $exception) {
                $this->assertSame(40300, $exception->getErrorCode());
            }

            try {
                $service->revealSensitiveSetting($dedicatedGroup, 'api_key');
                $this->fail("revealSensitiveSetting({$dedicatedGroup}) 必须硬拒绝 403");
            } catch (BusinessException $exception) {
                $this->assertSame(40300, $exception->getErrorCode());
            }
        }

        // 负向 2：未登记的未知分组必须默认 fail-closed 403
        try {
            $service->assertGenericGroupAuthorized('unknown_secret_group', SettingService::GENERIC_OPERATION_READ, $superAdmin);
            $this->fail('未知分组必须 fail-closed 403');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
        }

        // 负向 3：仅持有 SETTINGS_* 权限的管理员无权修改商品域、财务域、站点与安全域分组
        foreach (['traffic_package_catalog', 'traffic_package', 'product_display', 'finance', 'security', 'home_hero'] as $restrictedGroup) {
            try {
                $service->assertGenericGroupAuthorized($restrictedGroup, SettingService::GENERIC_OPERATION_WRITE, $settingsAdmin);
                $this->fail("仅持 settings.manage 的管理员不应能写 {$restrictedGroup}");
            } catch (BusinessException $exception) {
                $this->assertSame(40300, $exception->getErrorCode());
            }
        }

        // 负向 4：仅持有 settings.view 的只读角色无权读取 finance 与 security 分组
        $visitorAdmin = $this->makeAdminStub([AdminPermissions::SETTINGS_VIEW]);
        foreach (['finance', 'security'] as $sensitiveGroup) {
            try {
                $service->assertGenericGroupAuthorized($sensitiveGroup, SettingService::GENERIC_OPERATION_READ, $visitorAdmin);
                $this->fail("仅持 settings.view 的管理员不应能读 {$sensitiveGroup}");
            } catch (BusinessException $exception) {
                $this->assertSame(40300, $exception->getErrorCode());
            }
        }

        // 正向：合法分组与对应域权限放行（保证前端页面不回归）
        foreach (['basic', 'system', 'notification', 'referral', 'automation', 'account', 'log_archive'] as $allowed) {
            $service->assertGenericGroupAuthorized($allowed, SettingService::GENERIC_OPERATION_READ, $settingsAdmin);
            $service->assertGenericGroupAuthorized($allowed, SettingService::GENERIC_OPERATION_WRITE, $settingsAdmin);
        }

        $siteAdmin = $this->makeAdminStub([AdminPermissions::SITE_VIEW, AdminPermissions::SITE_MANAGE]);
        $financeAdmin = $this->makeAdminStub([AdminPermissions::INVOICE_MANAGE]);

        $service->assertGenericGroupAuthorized('home_hero', SettingService::GENERIC_OPERATION_READ, $siteAdmin);
        $service->assertGenericGroupAuthorized('home_hero', SettingService::GENERIC_OPERATION_WRITE, $siteAdmin);
        $service->assertGenericGroupAuthorized('finance', SettingService::GENERIC_OPERATION_READ, $financeAdmin);
        $service->assertGenericGroupAuthorized('finance', SettingService::GENERIC_OPERATION_WRITE, $financeAdmin);
        $service->assertGenericGroupAuthorized('security', SettingService::GENERIC_OPERATION_READ, $superAdmin);
        $service->assertGenericGroupAuthorized('security', SettingService::GENERIC_OPERATION_WRITE, $superAdmin);

        foreach (['traffic_package_catalog', 'traffic_package', 'product_display'] as $productGroup) {
            $service->assertGenericGroupAuthorized($productGroup, SettingService::GENERIC_OPERATION_READ, $productAdmin);
            $service->assertGenericGroupAuthorized($productGroup, SettingService::GENERIC_OPERATION_WRITE, $productAdmin);
        }
        $service->assertGenericGroupAuthorized('traffic_package_catalog', SettingService::GENERIC_OPERATION_WRITE, $superAdmin);

        $this->assertTrue(true);
    }

    public function test_sec_003_traffic_package_catalog_rejects_enabled_zero_price_items_and_disables_legacy_zero_price(): void
    {
        $service = new SettingService;

        // 负向 1：通过 saveTrafficPackageCatalog 保存启用且 price <= 0 的流量包必须抛 422
        try {
            $service->saveTrafficPackageCatalog([[
                'category_id' => 10,
                'product_type' => 'dcimcloud',
                'target_value' => 1024,
                'price' => 0,
                'enabled' => true,
            ]]);
            $this->fail('已启用且售价为 0 的流量包必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // 负向 2：经通用设置接口（prepareTrafficPackageCatalogSettings）提交启用且负价/零价流量包同样拒绝
        $prepareMethod = new ReflectionMethod(SettingService::class, 'prepareTrafficPackageCatalogSettings');
        try {
            $prepareMethod->invoke($service, 'traffic_package_catalog', [
                'items' => json_encode([[
                    'category_id' => 10,
                    'product_type' => 'dcimcloud',
                    'target_value' => 1024,
                    'price' => '-5.00',
                    'enabled' => 1,
                ]]),
            ]);
            $this->fail('经通用设置保存已启用且售价 <= 0 的流量包必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // 防御兜底：normalizeTrafficPackageCatalogItem 对历史零价记录强制 enabled = 0
        $normalizeMethod = new ReflectionMethod(SettingService::class, 'normalizeTrafficPackageCatalogItem');
        $normalizedZero = $normalizeMethod->invoke($service, [
            'category_id' => 10,
            'product_type' => 'dcimcloud',
            'target_value' => 1024,
            'price' => 0,
            'enabled' => 1,
        ]);
        $this->assertSame(0, $normalizedZero['enabled']);

        // 正向：禁用态的零价草稿项或正价启用项均可通过校验
        $preparedValid = $prepareMethod->invoke($service, 'traffic_package_catalog', [
            'items' => json_encode([
                [
                    'category_id' => 10,
                    'product_type' => 'dcimcloud',
                    'target_value' => 1024,
                    'price' => 0,
                    'enabled' => 0,
                ],
                [
                    'category_id' => 10,
                    'product_type' => 'dcimcloud',
                    'target_value' => 2048,
                    'price' => 29.90,
                    'enabled' => 1,
                ],
            ]),
        ]);
        $decoded = json_decode((string) $preparedValid['items'], true);
        $this->assertCount(2, $decoded);
        $this->assertSame(0, $decoded[0]['enabled']);
        $this->assertSame(1, $decoded[1]['enabled']);
        $this->assertSame('29.90', $decoded[1]['price']);
    }

    // ------------------------------------------------------------------ SEC-006

    public function test_sec_006_register_request_drops_unverified_secondary_contact(): void
    {
        // 邮箱注册携带未核验手机号：phone 必须被清空
        $emailReg = RegisterRequest::create('/api/v2/client/register', 'POST', [
            'account' => 'alice@example.com',
            'email' => 'alice@example.com',
            'phone' => '13800138000',
            'code' => '123456',
            'password' => 'StrongPass@123',
            'password_confirmation' => 'StrongPass@123',
        ]);
        (new ReflectionMethod(RegisterRequest::class, 'prepareForValidation'))->invoke($emailReg);

        $this->assertSame('alice@example.com', $emailReg->input('account'));
        $this->assertSame('alice@example.com', $emailReg->input('email'));
        $this->assertNull($emailReg->input('phone'));

        // 手机注册携带未核验邮箱：email 必须被清空
        $phoneReg = RegisterRequest::create('/api/v2/client/register', 'POST', [
            'account' => '13800138000',
            'phone' => '13800138000',
            'email' => 'victim@example.com',
            'code' => '123456',
            'password' => 'StrongPass@123',
            'password_confirmation' => 'StrongPass@123',
        ]);
        (new ReflectionMethod(RegisterRequest::class, 'prepareForValidation'))->invoke($phoneReg);

        $this->assertSame('13800138000', $phoneReg->input('account'));
        $this->assertSame('13800138000', $phoneReg->input('phone'));
        $this->assertNull($phoneReg->input('email'));
    }

    // ------------------------------------------------------------------ SEC-007

    public function test_sec_007_social_login_state_uses_redis_volatile_and_enforces_browser_nonce_csrf(): void
    {
        $service = new SocialLoginService;
        $nonce = 'browser-nonce-secure-token-abcdef1234567890';
        $state = $service->issueState('rainbow', 'qq', [
            'intent' => 'login',
            'browser_nonce' => $nonce,
        ]);

        // 验证状态落在 redis_volatile 而不是默认缓存桶
        $this->assertNull(Cache::store('array')->get('social_login_state:'.$state));
        $this->assertNotNull(Cache::store('redis_volatile')->get('social_login_state:'.$state));

        // 负向：缺少或伪造 browser_nonce 必须 422 拒绝（注意 state 为一次性消费，测两组）
        try {
            $service->consumeState($state, '');
            $this->fail('缺少 browser_nonce 时必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        $state2 = $service->issueState('rainbow', 'qq', [
            'intent' => 'login',
            'browser_nonce' => $nonce,
        ]);
        try {
            $service->consumeState($state2, 'wrong-browser-nonce');
            $this->fail('错误 browser_nonce 时必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // 正向：正确 browser_nonce 一次消费成功
        $state3 = $service->issueState('rainbow', 'qq', [
            'intent' => 'login',
            'browser_nonce' => $nonce,
        ]);
        $context = $service->consumeState($state3, $nonce);
        $this->assertSame('rainbow', $context['provider']);
        $this->assertSame('qq', $context['channel']);
        $this->assertSame('login', $context['intent']);

        // 控制器 redirect 下发的 Cookie 属性必须符合 HttpOnly + SameSite=Lax + HTTPS 下 Secure
        $provider = Mockery::mock(SocialLoginProvider::class);
        $provider->shouldReceive('isEnabled')->andReturn(true);
        $provider->shouldReceive('key')->andReturn('rainbow');
        $provider->shouldReceive('authorizeUrl')->once()->andReturn('https://rainbow.example.test/connect?state=ok');

        $resolver = Mockery::mock(SocialLoginPluginResolver::class);
        $resolver->shouldReceive('resolve')->andReturn($provider);

        config()->set('app.url', 'https://api.example.test');
        config()->set('app.client_console_url', 'https://console.example.test');

        $controller = new SocialAuthController($service, $resolver, $this->makeAuthService());
        $request = Request::create(
            'https://api.example.test/api/v2/client/auth/social/qq/redirect',
            'POST',
            ['redirect_uri' => 'https://console.example.test/client/login']
        );
        $response = $controller->redirect($request, 'qq');
        $cookies = $response->headers->getCookies();

        $this->assertCount(1, $cookies);
        $this->assertSame('social_state_nonce', $cookies[0]->getName());
        $this->assertTrue($cookies[0]->isHttpOnly());
        $this->assertTrue($cookies[0]->isSecure());
        $this->assertSame('lax', strtolower((string) $cookies[0]->getSameSite()));
        $this->assertSame('/api/v2/client/auth/social', $cookies[0]->getPath());
    }

    // ------------------------------------------------------------------ SEC-021

    public function test_sec_021_geetest_strips_all_underscore_keys_and_turnstile_drops_ip_fallback(): void
    {
        // 1. GeeTestService::verify 必须剥离全部客户端 `_` 前缀键，再注入可信 _client_ip / _scene / _purpose
        $capturedPayload = null;
        $registry = Mockery::mock(PluginRuntimeRegistry::class);
        $registry->shouldReceive('execute')
            ->once()
            ->with('captcha', 'turnstile', 'captcha.config', [])
            ->andReturn([
                'success' => true,
                'data' => [
                    'enabled' => true,
                    'captcha_id' => 'site-key-1',
                    'provider' => 'turnstile',
                ],
            ]);
        $registry->shouldReceive('execute')
            ->once()
            ->withArgs(function (string $domain, string $driver, string $action, array $payload) use (&$capturedPayload): bool {
                $capturedPayload = $payload;

                return $domain === 'captcha' && $driver === 'turnstile' && $action === 'captcha.verify';
            })
            ->andReturn(['success' => true, 'data' => ['verified' => true]]);

        $resolver = Mockery::mock(IntegrationDriverBindingResolver::class);
        $resolver->shouldReceive('captchaDriverKey')->andReturn('turnstile');

        $geeTest = new GeeTestService($registry, $resolver);
        $verifyRes = $geeTest->verify([
            'token' => 'tok-ok',
            '_client_ip' => '1.2.3.4',
            '_scene' => 'forged_scene',
            '_purpose' => 'forged_purpose',
            '_expected_action' => 'forged_action',
            '_internal_flag' => '1',
        ], '198.51.100.77', 'client_register', 'register');

        $this->assertTrue($verifyRes['ok']);
        $this->assertIsArray($capturedPayload);
        $this->assertSame('198.51.100.77', $capturedPayload['_client_ip']);
        $this->assertSame('client_register', $capturedPayload['_scene']);
        $this->assertSame('register', $capturedPayload['_purpose']);
        $this->assertArrayNotHasKey('_expected_action', $capturedPayload);
        $this->assertArrayNotHasKey('_internal_flag', $capturedPayload);

        // 2 & 3. TurnstileCaptchaService：
        // - 当 _client_ip 为空时严禁回退使用客户端伪造的 client_ip / ip
        // - 禁止把 client_console 门禁 token 跨场景重放到 client_login
        require_once base_path('plugins/captcha/turnstile/lib/TurnstileCaptchaService.php');
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => static function (HttpClientRequest $request) {
                $token = (string) ($request['response'] ?? '');
                if ($token === 'turnstile-gate-replay-token') {
                    return Http::response([
                        'success' => true,
                        'action' => 'client_console',
                    ], 200);
                }

                return Http::response(['success' => true], 200);
            },
            'https://corptcha.example.test/v1/verify' => Http::response(['success' => true], 200),
        ]);

        $turnstile = new TurnstileCaptchaService;
        $turnstileRes = $turnstile->execute([
            'action' => 'captcha.verify',
            'config' => [
                'site_key' => '0x4AAAAAAATestSiteKey',
                'secret_key' => implode('', ['0x4AAAAAAA', 'Example', 'Key']),
            ],
            'payload' => [
                'token' => 'turnstile-token-no-ip-fallback',
                'client_ip' => '8.8.8.8',
                'ip' => '9.9.9.9',
            ],
        ]);
        $this->assertTrue($turnstileRes['success']);

        Http::assertSent(static function (HttpClientRequest $request): bool {
            return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && ($request['response'] ?? '') === 'turnstile-token-no-ip-fallback'
                && ! array_key_exists('remoteip', $request->data());
        });

        $replayedGate = $turnstile->execute([
            'action' => 'captcha.verify',
            'config' => [
                'site_key' => '0x4AAAAAAATestSiteKey',
                'secret_key' => implode('', ['0x4AAAAAAA', 'Example', 'Key']),
            ],
            'payload' => [
                'token' => 'turnstile-gate-replay-token',
                '_scene' => 'client_login',
                '_client_ip' => '198.51.100.77',
            ],
        ]);
        $this->assertFalse($replayedGate['success']);

        // 4. CorptchaCaptchaService：未显式配置 purpose 时绑定服务端 _scene，忽略客户端伪造 purpose
        require_once base_path('plugins/captcha/corptcha/lib/CorptchaCaptchaService.php');
        $corptcha = new CorptchaCaptchaService;
        $corptchaRes = $corptcha->execute([
            'action' => 'captcha.verify',
            'config' => [
                'site_key' => 'corp-site',
                'secret' => 'corp-secret',
                'api_base_url' => 'https://corptcha.example.test',
            ],
            'payload' => [
                'token' => 'corp-tok-1',
                'purpose' => 'attacker_purpose',
                '_scene' => 'client_register',
            ],
        ]);
        $this->assertTrue($corptchaRes['success']);

        Http::assertSent(static function (HttpClientRequest $request): bool {
            return $request->url() === 'https://corptcha.example.test/v1/verify'
                && ($request['purpose'] ?? '') === 'client_register';
        });
    }

    // ------------------------------------------------------------------ SEC-022

    public function test_sec_022_admin_login_single_ip_failure_does_not_globally_dos_other_ips(): void
    {
        $geeTest = Mockery::mock(GeeTestService::class);
        $geeTest->shouldReceive('isEnabled')->andReturn(false);
        $riskControl = new LoginRiskControlService($geeTest);
        $authService = $this->makeAuthService(loginRiskControlService: $riskControl);

        $ensureNotLocked = new ReflectionMethod(AuthService::class, 'ensureAdminLoginNotLocked');
        $recordFailure = new ReflectionMethod(AuthService::class, 'recordAdminLoginFailure');
        $clearFailures = new ReflectionMethod(AuthService::class, 'clearAdminLoginFailures');

        $username = 'rootadmin';
        $attackerIp = '203.0.113.50';
        $legitIp = '198.51.100.10';

        // 清理可能残留的 RateLimiter 计数
        RateLimiter::clear('login-risk:account-ip:'.sha1(LoginRiskControlService::SCOPE_ADMIN.'|'.$username.'|'.$attackerIp));
        RateLimiter::clear('login-risk:account:'.sha1(LoginRiskControlService::SCOPE_ADMIN.'|'.$username));
        RateLimiter::clear('login-risk:ip:'.sha1(LoginRiskControlService::SCOPE_ADMIN.'|'.$attackerIp));

        // 单攻击 IP 连续失败 5 次 -> 攻击 IP 被锁定（429），但合法 IP 绝不被连坐锁死
        for ($i = 0; $i < 5; $i++) {
            $recordFailure->invoke($authService, $username, $attackerIp);
        }

        try {
            $ensureNotLocked->invoke($authService, $username, $attackerIp);
            $this->fail('攻击者单 IP 连续 5 次失败后该 IP 必须被锁定');
        } catch (BusinessException $exception) {
            $this->assertSame(42900, $exception->getErrorCode());
            $this->assertSame(429, $exception->getCode());
        }

        // 合法管理员 IP 仍可正常登录（无单 IP 全局 DoS）
        $ensureNotLocked->invoke($authService, $username, $legitIp);

        // 模拟多 IP 分布式爆破（>=3 个不同 IP，累计 >=10 次）-> 触发账号级全局锁定
        foreach (['203.0.113.51', '203.0.113.52'] as $extraIp) {
            for ($i = 0; $i < 3; $i++) {
                $recordFailure->invoke($authService, $username, $extraIp);
            }
        }

        try {
            $ensureNotLocked->invoke($authService, $username, $legitIp);
            $this->fail('多 IP 分布式爆破达到阈值后应触发账号级全局锁定');
        } catch (BusinessException $exception) {
            $this->assertSame(42900, $exception->getErrorCode());
            $this->assertSame(429, $exception->getCode());
        }

        // 清理后恢复正常
        $clearFailures->invoke($authService, $username, $legitIp);
        $ensureNotLocked->invoke($authService, $username, $legitIp);
        $this->assertTrue(true);
    }

    // ------------------------------------------------------------------ Helpers

    private function makeAuthService(
        ?TwoFactorService $twoFactor = null,
        ?LoginRiskControlService $loginRiskControlService = null,
    ): AuthService {
        return new AuthService(
            Mockery::mock(NotificationService::class),
            Mockery::mock(ReferralService::class),
            Mockery::mock(OperationLogService::class),
            Mockery::mock(AdminRoleBridgeService::class),
            $loginRiskControlService ?? Mockery::mock(LoginRiskControlService::class),
            new LegacyPasswordVerifier([]),
            $twoFactor ?? Mockery::mock(TwoFactorService::class),
            Mockery::mock(LoginChallengeService::class),
        );
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeAdminStub(array $permissions): AdminUser
    {
        return new class($permissions) extends AdminUser
        {
            /** @param list<string> $stubPermissions */
            public function __construct(private readonly array $stubPermissions)
            {
                parent::__construct();
            }

            public function resolvedPermissions(): array
            {
                return $this->stubPermissions;
            }

            public function hasPermission(string $permission): bool
            {
                return in_array(AdminPermissions::ALL, $this->stubPermissions, true)
                    || in_array($permission, $this->stubPermissions, true);
            }
        };
    }
}
