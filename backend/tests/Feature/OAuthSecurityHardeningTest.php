<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\OAuthProvider;
use App\Models\Role;
use App\Models\SecurityEmailBlock;
use App\Models\User;
use App\Models\UserSocialBinding;
use App\Models\UserTwoFactor;
use App\Services\Auth\BrowserSessionService;
use App\Services\Auth\OAuth\GenericOAuth2Driver;
use App\Services\Auth\OAuth\GithubDriver;
use App\Services\Auth\OAuth\OAuthLoginService;
use App\Services\Auth\OAuth\OidcDriver;
use App\Services\Auth\TwoFactor\TotpService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\Security\EmailPolicyService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * OAuth / OIDC 安全收敛回归测试（全离线，使用 Http::fake 与 .test 域名，不访问外网）。
 *
 * 覆盖：
 *  1. 管理端保存与运行时出站请求全量受 OutboundEndpointPolicy 约束（阻断 HTTP、私网、回环、云元数据与 3xx 重定向）；
 *  2. OIDC 发现文档若返回非法/私网/元数据端点，必须在请求该端点前阻断；
 *  3. OAuthProvider::client_secret_cipher 加密落库且不在接口/序列化中泄露明文；
 *  4. 禁用账号、永久封禁邮箱拦截、bind 鉴权、防开放重定向，以及浏览器模式 exchange 下发 HttpOnly Cookie。
 */
class OAuthSecurityHardeningTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('oauth_providers')) {
            $this->markTestSkipped('oauth_providers 表不存在，请先在测试库执行 migrate');
        }

        Cache::flush();
        Cache::store('redis_volatile')->flush();
        config([
            'app.url' => 'https://api.example.test',
            'app.client_console_url' => 'https://console.example.test',
            'sanctum.expiration' => 1440,
        ]);
    }

    public function test_admin_cannot_save_insecure_or_internal_oauth_endpoints(): void
    {
        $admin = $this->createAdmin([AdminPermissions::INTEGRATION_PLUGIN_MANAGE]);
        Sanctum::actingAs($admin);

        $badEndpoints = [
            'http://idp.example.test/oauth/token',
            'https://127.0.0.1/oauth/token',
            'https://10.0.0.8/oauth/token',
            'https://169.254.169.254/latest/meta-data/',
        ];

        foreach ($badEndpoints as $index => $badUrl) {
            $this->postJson('/api/v2/admin/oauth-providers', [
                'code' => 'bad-ssrf-'.$index.'-'.bin2hex(random_bytes(3)),
                'name' => 'Bad SSRF Provider',
                'driver' => OAuthProvider::DRIVER_OAUTH2,
                'enabled' => true,
                'client_id' => 'cid',
                'client_secret' => 'csecret',
                'auth_url' => 'https://idp.example.test/authorize',
                'token_url' => $badUrl,
                'userinfo_url' => 'https://idp.example.test/userinfo',
            ])->assertStatus(422);
        }
    }

    public function test_client_secret_is_encrypted_at_rest_and_never_exposed_in_admin_api(): void
    {
        $admin = $this->createAdmin([
            AdminPermissions::INTEGRATION_PLUGIN_VIEW,
            AdminPermissions::INTEGRATION_PLUGIN_MANAGE,
        ]);
        Sanctum::actingAs($admin);

        $plainSecret = 'oauth-super-secret-'.bin2hex(random_bytes(8));
        $code = 'oidc-secret-'.bin2hex(random_bytes(4));

        $createResp = $this->postJson('/api/v2/admin/oauth-providers', [
            'code' => $code,
            'name' => 'OIDC Secret Check',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'client-id-1',
            'client_secret' => $plainSecret,
            'issuer' => 'https://idp.example.test',
        ])->assertOk();

        $providerId = (int) $createResp->json('data.id');
        $rawCipher = (string) DB::table('oauth_providers')->where('id', $providerId)->value('client_secret_cipher');
        $this->assertNotSame('', $rawCipher);
        $this->assertNotSame($plainSecret, $rawCipher, 'client_secret 必须加密落库，不得明文存储');

        $model = OAuthProvider::query()->findOrFail($providerId);
        $this->assertArrayNotHasKey('client_secret_cipher', $model->toArray());

        $listResp = $this->getJson('/api/v2/admin/oauth-providers')->assertOk();
        $this->assertStringNotContainsString($plainSecret, (string) $listResp->getContent());
        $this->assertStringNotContainsString($rawCipher, (string) $listResp->getContent());

        $row = collect((array) $listResp->json('data.list'))->firstWhere('code', $code);
        $this->assertIsArray($row);
        $this->assertTrue((bool) ($row['has_client_secret'] ?? false));
    }

    public function test_drivers_block_ssrf_and_redirects_at_runtime(): void
    {
        Http::fake([
            'https://redirect.example.test/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            'https://evil-discovery.example.test/.well-known/openid-configuration' => Http::response([
                'issuer' => 'https://evil-discovery.example.test',
                'authorization_endpoint' => 'https://evil-discovery.example.test/authorize',
                'token_endpoint' => 'http://169.254.169.254/latest/meta-data/iam/security-credentials/',
                'userinfo_endpoint' => 'https://evil-discovery.example.test/userinfo',
            ], 200),
            'https://mismatched-issuer.example.test/.well-known/openid-configuration' => Http::response([
                'issuer' => 'https://other-idp.example.test',
                'authorization_endpoint' => 'https://mismatched-issuer.example.test/authorize',
                'token_endpoint' => 'https://mismatched-issuer.example.test/token',
                'userinfo_endpoint' => 'https://mismatched-issuer.example.test/userinfo',
            ], 200),
        ]);

        // 1. OAuth2 驱动拦截 HTTP / 回环 / 私网 / 元数据端点
        $genericDriver = new GenericOAuth2Driver;
        foreach ([
            'http://idp.example.test/token',
            'https://127.0.0.1/token',
            'https://10.1.2.3/token',
            'https://169.254.169.254/token',
        ] as $blockedUrl) {
            $provider = new OAuthProvider([
                'code' => 'ssrf-test',
                'driver' => OAuthProvider::DRIVER_OAUTH2,
                'client_id' => 'cid',
                'client_secret_cipher' => 'secret',
                'auth_url' => 'https://idp.example.test/auth',
                'token_url' => $blockedUrl,
                'userinfo_url' => 'https://idp.example.test/userinfo',
            ]);

            try {
                $genericDriver->exchangeCode($provider, 'code-1', 'https://api.example.test/callback');
                $this->fail("应拦截非法 token_url：{$blockedUrl}");
            } catch (BusinessException $exception) {
                $this->assertSame(42200, $exception->getErrorCode());
            }
        }

        // 2. OAuth2 驱动拒绝 302 重定向（不跟随到私网/元数据）
        $redirectProvider = new OAuthProvider([
            'code' => 'redirect-test',
            'driver' => OAuthProvider::DRIVER_OAUTH2,
            'client_id' => 'cid',
            'client_secret_cipher' => 'secret',
            'auth_url' => 'https://redirect.example.test/auth',
            'token_url' => 'https://redirect.example.test/token',
            'userinfo_url' => 'https://redirect.example.test/userinfo',
        ]);
        try {
            $genericDriver->exchangeCode($redirectProvider, 'code-1', 'https://api.example.test/callback');
            $this->fail('应拦截 token_url 返回的 302 重定向');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('重定向', $exception->getMessage());
        }

        // 3. OIDC 发现文档返回元数据/私网端点时必须在校验阶段阻断
        $oidcDriver = new OidcDriver;
        $evilDiscoveryProvider = new OAuthProvider([
            'code' => 'evil-oidc',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'client_id' => 'cid',
            'client_secret_cipher' => 'secret',
            'issuer' => 'https://evil-discovery.example.test',
        ]);
        try {
            $oidcDriver->authorizationUrl($evilDiscoveryProvider, 'https://api.example.test/callback', 'state-1');
            $this->fail('应阻断 OIDC 发现文档中的元数据端点');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // 3b. OIDC 发现文档 issuer 与配置不匹配时必须阻断
        $mismatchedIssuerProvider = new OAuthProvider([
            'code' => 'mismatched-oidc',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'client_id' => 'cid',
            'client_secret_cipher' => 'secret',
            'issuer' => 'https://mismatched-issuer.example.test',
        ]);
        try {
            $oidcDriver->authorizationUrl($mismatchedIssuerProvider, 'https://api.example.test/callback', 'state-1b');
            $this->fail('应阻断 OIDC 发现文档 issuer 不匹配');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
            $this->assertStringContainsString('issuer', $exception->getMessage());
        }

        // 4. GitHub 驱动覆盖为回环/元数据地址同样被拦截
        $githubDriver = new GithubDriver;
        $evilGithub = new OAuthProvider([
            'code' => 'evil-github',
            'driver' => OAuthProvider::DRIVER_GITHUB,
            'client_id' => 'cid',
            'client_secret_cipher' => 'secret',
            'userinfo_url' => 'https://169.254.169.254',
        ]);
        try {
            $githubDriver->fetchProfile($evilGithub, ['access_token' => 'tok', 'raw' => []]);
            $this->fail('应阻断 GitHub 驱动的元数据 userinfo_url');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }
    }

    public function test_oauth_exchange_issues_browser_session_cookie_and_blocks_disabled_or_banned_users(): void
    {
        $provider = OAuthProvider::query()->create([
            'code' => 'oidc-ok-'.bin2hex(random_bytes(3)),
            'name' => 'OIDC OK',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-ok',
            'client_secret_cipher' => 'csecret-ok',
            'auth_url' => 'https://idp.example.test/authorize',
            'token_url' => 'https://idp.example.test/token',
            'userinfo_url' => 'https://idp.example.test/userinfo',
            'auto_register' => true,
            'email_claim_enabled' => true,
        ]);

        // 未登录调用 bind 意图必须返回 401
        $this->postJson('/api/v2/client/auth/social/oauth/'.$provider->code.'/start', [
            'intent' => 'bind',
        ])->assertStatus(401);

        $activeUser = $this->createClientUser('oauth-active-'.bin2hex(random_bytes(3)).'@example.test');
        $disabledUser = $this->createClientUser('oauth-disabled-'.bin2hex(random_bytes(3)).'@example.test', 0);
        $bannedEmail = 'oauth-banned-'.bin2hex(random_bytes(3)).'@example.test';
        app(EmailPolicyService::class)->ban($bannedEmail, SecurityEmailBlock::TYPE_EXACT, 'manual', 'oauth ban test', enforceExistingUsers: false);

        $lateDisableUser = $this->createClientUser('oauth-late-disable-'.bin2hex(random_bytes(3)).'@example.test');

        Http::fake([
            'https://idp.example.test/token' => Http::response(['access_token' => 'fake-access-token'], 200),
            'https://idp.example.test/userinfo' => Http::sequence()
                ->push(['sub' => 'sub-active-1', 'name' => 'Active OAuth', 'email' => $activeUser->email, 'email_verified' => true], 200)
                ->push(['sub' => 'sub-disabled-1', 'name' => 'Disabled OAuth', 'email' => $disabledUser->email, 'email_verified' => true], 200)
                ->push(['sub' => 'sub-banned-1', 'name' => 'Banned OAuth', 'email' => $bannedEmail, 'email_verified' => true], 200)
                ->push(['sub' => 'sub-late-disable-1', 'name' => 'Late Disable', 'email' => $lateDisableUser->email, 'email_verified' => true], 200),
        ]);

        $oauthService = app(OAuthLoginService::class);

        // 1. 正常账号完整走 start -> callback -> 浏览器 exchange（下发 HttpOnly Cookie 且剥离明文 token）
        $started = $this->postJson('/api/v2/client/auth/social/oauth/'.$provider->code.'/start', [
            'intent' => 'login',
            'redirect_to' => '//evil.example.test/steal',
        ])->assertOk();

        $state1 = (string) $started->json('data.state');
        $nonceCookie = collect($started->headers->getCookies())
            ->first(static fn ($cookie): bool => $cookie->getName() === 'oauth_state_nonce');
        $this->assertNotNull($nonceCookie, 'OAuth start 必须下发防 Login CSRF 的 oauth_state_nonce Cookie');
        $this->assertTrue($nonceCookie->isHttpOnly());

        $cb1 = $this->withUnencryptedCookie('oauth_state_nonce', (string) $nonceCookie->getValue())
            ->get('/api/v2/client/auth/social/oauth/callback?code=c1&state='.urlencode($state1));
        $cb1->assertRedirect();
        $location = (string) $cb1->headers->get('Location');
        // 开放重定向载荷被忽略，固定落回受信任控制台 /client/login
        $this->assertStringStartsWith('https://console.example.test/client/login?social_exchange=', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query1);
        $exchangeCode1 = (string) ($query1['social_exchange'] ?? '');
        $this->assertNotSame('', $exchangeCode1);

        $exchangeResp = $this->withHeaders([
            'X-Browser-Session' => 'v1',
            'Origin' => 'https://console.example.test',
        ])->postJson('/api/v2/client/auth/social/oauth/exchange', [
            'code' => $exchangeCode1,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonMissingPath('data.token')
            ->assertJsonPath('data.browser_session.authenticated', true)
            ->assertJsonPath('data.user.id', (int) $activeUser->id);

        $cookieName = app(BrowserSessionService::class)->cookieName('client');
        $sessionCookie = collect($exchangeResp->headers->getCookies())
            ->first(static fn ($cookie): bool => $cookie->getName() === $cookieName);
        $this->assertNotNull($sessionCookie, 'OAuth exchange 浏览器模式必须下发 HttpOnly Cookie');
        $this->assertTrue($sessionCookie->isHttpOnly());

        // 同一 exchange code 不能重放
        $this->postJson('/api/v2/client/auth/social/oauth/exchange', [
            'code' => $exchangeCode1,
        ])->assertStatus(422);

        $this->assertDatabaseHas('operation_logs', [
            'action' => 'client.oauth.login',
            'user_id' => (int) $activeUser->id,
        ]);

        // 2. 禁用账号在回调阶段即被拒绝
        $state2 = (string) $oauthService->start($provider->code, ['intent' => 'login'], $oauthService->callbackUrl())['state'];
        try {
            $oauthService->handleCallback('c2', $state2, '127.0.0.1', 'TestUA');
            $this->fail('禁用账号不得通过 OAuth 登录');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
        }

        // 3. 永久封禁邮箱在回调阶段即被拒绝，且不会自动注册落库
        $state3 = (string) $oauthService->start($provider->code, ['intent' => 'login'], $oauthService->callbackUrl())['state'];
        try {
            $oauthService->handleCallback('c3', $state3, '127.0.0.1', 'TestUA');
            $this->fail('永久封禁邮箱不得通过 OAuth 自动注册或登录');
        } catch (BusinessException $exception) {
            $this->assertSame(EmailPolicyService::BANNED_ERROR_CODE, $exception->getErrorCode());
        }
        $this->assertFalse(User::query()->where('email', $bannedEmail)->exists());

        // 4. callback 阶段不签发 PAT 也不在缓存落明文 token；窗口期账号被禁用时 exchange 必须 403 拒绝且保持 0 PAT
        $state4 = (string) $oauthService->start($provider->code, ['intent' => 'login'], $oauthService->callbackUrl())['state'];
        $cb4 = $oauthService->handleCallback('c4', $state4, '127.0.0.1', 'TestUA');
        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', (int) $lateDisableUser->id)->count());
        $cachedExchange4 = Cache::store('redis_volatile')->get('oauth:exchange:'.sha1((string) $cb4['code']));
        $this->assertIsArray($cachedExchange4);
        $this->assertArrayNotHasKey('token', $cachedExchange4, '易失缓存中绝不得落明文 PAT');

        $lateDisableUser->update(['status' => 0]);

        $this->postJson('/api/v2/client/auth/social/oauth/exchange', [
            'code' => (string) $cb4['code'],
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', (int) $lateDisableUser->id)->count());
    }

    public function test_oauth_blocks_unverified_email_auto_binding_login_csrf_and_impersonation_bind(): void
    {
        $provider = OAuthProvider::query()->create([
            'code' => 'oidc-verif-'.bin2hex(random_bytes(3)),
            'name' => 'OIDC Verif',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-verif',
            'client_secret_cipher' => 'csecret-verif',
            'auth_url' => 'https://idp.example.test/authorize',
            'token_url' => 'https://idp.example.test/token',
            'userinfo_url' => 'https://idp.example.test/userinfo',
            'auto_register' => false,
            'email_claim_enabled' => true,
        ]);

        $victim = $this->createClientUser('victim-'.bin2hex(random_bytes(3)).'@example.test');
        $newEmail = 'new-register-'.bin2hex(random_bytes(3)).'@example.test';

        Http::fake([
            'https://idp.example.test/token' => Http::response(['access_token' => 'fake-access-token'], 200),
            'https://idp.example.test/userinfo' => Http::sequence()
                // 1. 缺失 email_verified
                ->push(['sub' => 'sub-unverified-1', 'name' => 'Attacker', 'email' => $victim->email], 200)
                // 2. email_verified === false
                ->push(['sub' => 'sub-unverified-2', 'name' => 'Attacker', 'email' => $victim->email, 'email_verified' => false], 200)
                // 3. auto_register === false 时走 register_intent
                ->push(['sub' => 'sub-register-1', 'name' => 'New User', 'email' => $newEmail, 'email_verified' => true], 200),
        ]);

        $oauthService = app(OAuthLoginService::class);

        // 1 & 2. 缺失或 false 的 email_verified 均拒绝自动绑定既有本地账号（阻断 Pre-Account Takeover）
        foreach (['c-unv-1', 'c-unv-2'] as $code) {
            $state = (string) $oauthService->start($provider->code, ['intent' => 'login'], $oauthService->callbackUrl())['state'];
            try {
                $oauthService->handleCallback($code, $state, '127.0.0.1', 'TestUA');
                $this->fail('未验证邮箱不得自动关联已有本地账号');
            } catch (BusinessException $exception) {
                $this->assertSame(42200, $exception->getErrorCode());
                $this->assertStringContainsString('尚未验证', $exception->getMessage());
            }
        }

        $this->assertFalse(
            UserSocialBinding::query()->where('user_id', (int) $victim->id)->where('provider', $provider->code)->exists(),
            '未验证邮箱失败后不得写入任何绑定关系'
        );

        // 3. auto_register === false 时返回一次性 register_intent，不含裸 PII
        $stateReg = (string) $oauthService->start($provider->code, ['intent' => 'login'], $oauthService->callbackUrl())['state'];
        $regResult = $oauthService->handleCallback('c-reg-1', $stateReg, '127.0.0.1', 'TestUA');
        $this->assertSame('register', $regResult['action']);
        $exchangeReg = $oauthService->exchange((string) $regResult['code'], '127.0.0.1');
        $this->assertSame('register', $exchangeReg['action'] ?? null);
        $this->assertSame($provider->code, $exchangeReg['provider'] ?? null);
        $this->assertIsString($exchangeReg['register_intent'] ?? null);
        $this->assertSame(48, strlen((string) $exchangeReg['register_intent']));

        // 4. 缺少 oauth_state_nonce Cookie 时回调被拦截（阻断 OAuth Login CSRF）
        $started = $this->postJson('/api/v2/client/auth/social/oauth/'.$provider->code.'/start', [
            'intent' => 'login',
        ])->assertOk();
        $csrfState = (string) $started->json('data.state');
        $csrfCb = $this->get('/api/v2/client/auth/social/oauth/callback?code=c-csrf&state='.urlencode($csrfState));
        $csrfCb->assertRedirect();
        $this->assertStringStartsWith(
            'https://console.example.test/client/login?social_error=exchange_failed',
            (string) $csrfCb->headers->get('Location')
        );

        // 5. 管理员代登录会话禁止发起 OAuth 绑定与 2FA 变更
        $impersonatedToken = $victim->createToken('admin-login-as:1', ['client:impersonated'])->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$impersonatedToken)
            ->postJson('/api/v2/client/auth/social/oauth/'.$provider->code.'/start', ['intent' => 'bind'])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        $this->withHeader('Authorization', 'Bearer '.$impersonatedToken)
            ->postJson('/api/v2/client/auth/2fa/setup', ['password' => 'Temp@123456'])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);
    }

    public function test_oauth_provider_update_preserves_icon_when_omitted(): void
    {
        $admin = $this->createAdmin([
            AdminPermissions::INTEGRATION_PLUGIN_VIEW,
            AdminPermissions::INTEGRATION_PLUGIN_MANAGE,
        ]);
        Sanctum::actingAs($admin);

        $code = 'oidc-icon-'.bin2hex(random_bytes(4));
        $created = $this->postJson('/api/v2/admin/oauth-providers', [
            'code' => $code,
            'name' => 'OIDC Icon Test',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-icon',
            'client_secret' => 'csecret-icon',
            'issuer' => 'https://idp.example.test',
            'icon' => 'github',
        ])->assertOk();

        $providerId = (int) $created->json('data.id');
        $this->assertSame('github', (string) OAuthProvider::query()->findOrFail($providerId)->icon);

        // 更新时省略 icon 字段：必须保留原值而不是清空
        $this->putJson('/api/v2/admin/oauth-providers/'.$providerId, [
            'code' => $code,
            'name' => 'OIDC Icon Updated',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-icon',
            'issuer' => 'https://idp.example.test',
        ])->assertOk();

        $this->assertSame('github', (string) OAuthProvider::query()->findOrFail($providerId)->icon);
    }

    public function test_oauth_pkce_missing_fails_closed_and_same_email_defers_binding_until_2fa_passes(): void
    {
        $provider = OAuthProvider::query()->create([
            'code' => 'oidc-2fa-'.bin2hex(random_bytes(3)),
            'name' => 'OIDC 2FA',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-2fa',
            'client_secret_cipher' => 'csecret-2fa',
            'auth_url' => 'https://idp.example.test/authorize',
            'token_url' => 'https://idp.example.test/token',
            'userinfo_url' => 'https://idp.example.test/userinfo',
            'auto_register' => true,
            'email_claim_enabled' => true,
        ]);

        $user = $this->createClientUser('oauth-2fa-'.bin2hex(random_bytes(3)).'@example.test');
        $oauthService = app(OAuthLoginService::class);

        // 1. PKCE 上下文缺失（例如 redis_volatile 驱逐）必须 fail-closed 拒绝，绝不跳过 nonce/PKCE
        $startedFailClosed = $oauthService->start($provider->code, [
            'intent' => 'login',
            'browser_nonce' => 'nonce-123',
        ], $oauthService->callbackUrl());
        Cache::store('redis_volatile')->forget('oauth:pkce:'.sha1((string) $startedFailClosed['state']));

        try {
            $oauthService->handleCallback('code-x', (string) $startedFailClosed['state'], '127.0.0.1', 'TestUA', 'nonce-123');
            $this->fail('缺失 PKCE 缓存时必须 fail-closed 拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // 2. 开启 2FA 的用户走同邮箱 OAuth 登录：2FA 通过前不得提前落库绑定，且返回 can_self_recover=false
        if (Schema::hasTable('user_two_factors') && Schema::hasTable('user_two_factor_recovery_codes')) {
            $twoFactor = app(TwoFactorService::class);
            $totp = app(TotpService::class);
            $setup = $twoFactor->setup(UserTwoFactor::TYPE_CLIENT, (int) $user->id, (string) $user->email, 'TuraIDC', 'Temp@123456', '127.0.0.1');
            $twoFactor->enable(
                UserTwoFactor::TYPE_CLIENT,
                (int) $user->id,
                $setup['setup_token'],
                // 使用前一个有效时间步（window=1）完成绑定，避免防重放拦截紧随其后的登录校验
                $totp->codeForTimestamp($setup['secret'], time() - 30),
                '127.0.0.1',
            );

            Http::fake([
                'https://idp.example.test/token' => Http::response(['access_token' => 'fake-access-token'], 200),
                'https://idp.example.test/userinfo' => Http::response([
                    'sub' => 'sub-2fa-defer-1',
                    'name' => 'Deferred Bind',
                    'email' => $user->email,
                    'email_verified' => true,
                ], 200),
            ]);

            $started = $oauthService->start($provider->code, ['intent' => 'login'], $oauthService->callbackUrl());
            $cb = $oauthService->handleCallback('code-2fa', (string) $started['state'], '127.0.0.1', 'TestUA');
            $this->assertSame('login', $cb['action'] ?? null);
            $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', (int) $user->id)->count());

            // 2FA 尚未完成，绑定表不得提前写入
            $this->assertFalse(
                UserSocialBinding::query()->where('user_id', (int) $user->id)->where('provider', $provider->code)->exists()
            );

            $exchanged = $this->withHeaders(['User-Agent' => 'TestUA'])
                ->postJson('/api/v2/client/auth/social/oauth/exchange', [
                    'code' => (string) $cb['code'],
                ])
                ->assertOk()
                ->assertJsonPath('data.action', 'requires_2fa')
                ->assertJsonPath('data.requires_2fa', true)
                ->assertJsonPath('data.login_method', 'social')
                ->assertJsonPath('data.can_self_recover', false)
                ->json('data');

            // 通过 2FA 后，自动绑定才原子落库
            $this->withHeaders(['User-Agent' => 'TestUA'])
                ->postJson('/api/v2/client/login/2fa', [
                    'challenge_token' => (string) $exchanged['challenge_token'],
                    'code' => $totp->codeForTimestamp($setup['secret'], time()),
                ])
                ->assertOk()
                ->assertJsonPath('data.user.id', (int) $user->id);

            $this->assertTrue(
                UserSocialBinding::query()->where('user_id', (int) $user->id)->where('provider', $provider->code)->exists()
            );

            // 3. 验证 SocialAuthController::unbind 可解绑配置驱动的 oauth_providers 绑定
            Sanctum::actingAs($user);
            $this->deleteJson('/api/v2/client/auth/social/'.$provider->code.'/binding')
                ->assertOk()
                ->assertJsonPath('code', 0);

            $this->assertFalse(
                UserSocialBinding::query()->where('user_id', (int) $user->id)->where('provider', $provider->code)->exists()
            );
        }
    }

    public function test_oauth_auto_register_unusable_password_sanitized_nickname_alerts_and_referral(): void
    {
        $provider = OAuthProvider::query()->create([
            'code' => 'oidc-autoreg-'.bin2hex(random_bytes(3)),
            'name' => 'OIDC AutoReg',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-reg',
            'client_secret_cipher' => 'csecret-reg',
            'auth_url' => 'https://idp.example.test/authorize',
            'token_url' => 'https://idp.example.test/token',
            'userinfo_url' => 'https://idp.example.test/userinfo',
            'auto_register' => true,
            'email_claim_enabled' => true,
        ]);

        $newVerifiedEmail = 'autoreg-verified-'.bin2hex(random_bytes(3)).'@example.test';
        $newUnverifiedEmail = 'autoreg-unverified-'.bin2hex(random_bytes(3)).'@example.test';
        $dirtyNickname = '<b>'.str_repeat('A', 65).'</b><script>alert(1)</script>';

        Http::fake([
            'https://idp.example.test/token' => Http::response(['access_token' => 'fake-access-token'], 200),
            'https://idp.example.test/userinfo' => Http::sequence()
                ->push(['sub' => 'sub-unv-new-1', 'name' => 'Unverified New', 'email' => $newUnverifiedEmail, 'email_verified' => false], 200)
                ->push(['sub' => 'sub-ver-new-1', 'name' => $dirtyNickname, 'email' => $newVerifiedEmail, 'email_verified' => true], 200),
        ]);

        $oauthService = app(OAuthLoginService::class);

        // 1. auto_register=true 但无本地匹配账号且邮箱未验证：统一走 register_intent，不自动建号
        $stateUnv = (string) $oauthService->start($provider->code, ['intent' => 'login'], $oauthService->callbackUrl())['state'];
        $resUnv = $oauthService->handleCallback('c-unv-new', $stateUnv, '127.0.0.1', 'TestUA');
        $this->assertSame('register', $resUnv['action']);
        $this->assertSame(48, strlen((string) ($resUnv['register_intent'] ?? '')));
        $this->assertFalse(User::query()->where('email', $newUnverifiedEmail)->exists());

        // 2. auto_register=true 且邮箱已验证：不可用非 bcrypt 密码、昵称清洗截断、开启登录告警、生成推介码
        $stateVer = (string) $oauthService->start($provider->code, ['intent' => 'login'], $oauthService->callbackUrl())['state'];
        $resVer = $oauthService->handleCallback('c-ver-new', $stateVer, '127.0.0.1', 'TestUA');
        $this->assertSame('login', $resVer['action']);

        $createdUser = User::query()->where('email', $newVerifiedEmail)->firstOrFail();
        $rawPassword = (string) DB::table('users')->where('id', (int) $createdUser->id)->value('password');
        $this->assertStringStartsWith('!oauth_unusable:', $rawPassword);
        $this->assertTrue((bool) $createdUser->login_email_alert);
        $this->assertStringNotContainsString('<script>', (string) $createdUser->nickname);
        $this->assertStringNotContainsString('<b>', (string) $createdUser->nickname);
        $this->assertLessThanOrEqual(50, mb_strlen((string) $createdUser->nickname));
        $this->assertNotSame('', trim((string) ($createdUser->referral_code ?? '')));

        // 不可用标记密码应阻止解绑唯一第三方账号
        Sanctum::actingAs($createdUser);
        $this->deleteJson('/api/v2/client/auth/social/'.$provider->code.'/binding')
            ->assertStatus(422)
            ->assertJsonPath('message', '请先设置登录密码，否则解绑后将无法登录');
    }

    public function test_oauth_provider_update_delete_guards_and_oidc_is_configured(): void
    {
        // 1. OIDC isConfigured(): 只有 issuer 或同时配置三端点才算完整
        $onlyAuthUrl = new OAuthProvider([
            'driver' => OAuthProvider::DRIVER_OIDC,
            'client_id' => 'cid',
            'client_secret_cipher' => 'secret',
            'issuer' => '',
            'auth_url' => 'https://idp.example.test/authorize',
        ]);
        $this->assertFalse($onlyAuthUrl->isConfigured());

        $onlyIssuer = new OAuthProvider([
            'driver' => OAuthProvider::DRIVER_OIDC,
            'client_id' => 'cid',
            'client_secret_cipher' => 'secret',
            'issuer' => 'https://idp.example.test',
        ]);
        $this->assertTrue($onlyIssuer->isConfigured());

        $allThreeUrls = new OAuthProvider([
            'driver' => OAuthProvider::DRIVER_OIDC,
            'client_id' => 'cid',
            'client_secret_cipher' => 'secret',
            'issuer' => '',
            'auth_url' => 'https://idp.example.test/authorize',
            'token_url' => 'https://idp.example.test/token',
            'userinfo_url' => 'https://idp.example.test/userinfo',
        ]);
        $this->assertTrue($allThreeUrls->isConfigured());

        // 2. 管理端更新/删除防跨 IdP 碰撞保护
        $admin = $this->createAdmin([AdminPermissions::INTEGRATION_PLUGIN_MANAGE]);
        Sanctum::actingAs($admin);

        $code = 'oidc-guard-'.bin2hex(random_bytes(3));
        $provider = OAuthProvider::query()->create([
            'code' => $code,
            'name' => 'OIDC Guard',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-guard',
            'client_secret_cipher' => 'secret-guard',
            'issuer' => 'https://idp-a.example.test',
            'userinfo_url' => 'https://idp-a.example.test/userinfo',
        ]);

        // 禁止修改 code（即便暂无绑定）
        $this->putJson('/api/v2/admin/oauth-providers/'.$provider->id, [
            'code' => $code.'-renamed',
            'name' => 'OIDC Guard',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-guard',
            'issuer' => 'https://idp-a.example.test',
            'userinfo_url' => 'https://idp-a.example.test/userinfo',
        ])->assertStatus(422);

        // 写入一条历史绑定后，禁止变更 driver / issuer / userinfo_url host / 删除提供商
        $user = $this->createClientUser('oauth-guard-'.bin2hex(random_bytes(3)).'@example.test');
        UserSocialBinding::query()->create([
            'user_id' => (int) $user->id,
            'provider' => $code,
            'channel' => $code,
            'social_uid' => 'bound-uid-1',
            'nickname' => 'Bound',
        ]);

        $this->putJson('/api/v2/admin/oauth-providers/'.$provider->id, [
            'code' => $code,
            'name' => 'OIDC Guard',
            'driver' => OAuthProvider::DRIVER_OAUTH2,
            'enabled' => true,
            'client_id' => 'cid-guard',
            'issuer' => 'https://idp-a.example.test',
            'userinfo_url' => 'https://idp-a.example.test/userinfo',
        ])->assertStatus(422);

        $this->putJson('/api/v2/admin/oauth-providers/'.$provider->id, [
            'code' => $code,
            'name' => 'OIDC Guard',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-guard',
            'issuer' => 'https://idp-b.example.test',
            'userinfo_url' => 'https://idp-a.example.test/userinfo',
        ])->assertStatus(422);

        $this->putJson('/api/v2/admin/oauth-providers/'.$provider->id, [
            'code' => $code,
            'name' => 'OIDC Guard',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-guard',
            'issuer' => 'https://idp-a.example.test',
            'userinfo_url' => 'https://idp-b.example.test/userinfo',
        ])->assertStatus(422);

        $this->deleteJson('/api/v2/admin/oauth-providers/'.$provider->id)
            ->assertStatus(422);
        $this->assertTrue(OAuthProvider::query()->whereKey($provider->id)->exists());

        // 清理绑定后允许删除
        UserSocialBinding::query()->where('provider', $code)->delete();
        $this->deleteJson('/api/v2/admin/oauth-providers/'.$provider->id)
            ->assertOk();
        $this->assertFalse(OAuthProvider::query()->whereKey($provider->id)->exists());
    }

    public function test_oauth_provider_blocks_endpoint_mutation_and_reused_code_with_bindings(): void
    {
        $admin = $this->createAdmin([AdminPermissions::INTEGRATION_PLUGIN_MANAGE]);
        Sanctum::actingAs($admin);

        $code = 'oidc-ep-'.bin2hex(random_bytes(3));
        $provider = OAuthProvider::query()->create([
            'code' => $code,
            'name' => 'OIDC Endpoint Guard',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-ep',
            'client_secret_cipher' => 'secret-ep',
            'issuer' => 'https://idp-ep.example.test/tenant-a',
            'auth_url' => 'https://idp-ep.example.test/tenant-a/authorize',
            'token_url' => 'https://idp-ep.example.test/tenant-a/token',
            'userinfo_url' => 'https://idp-ep.example.test/tenant-a/userinfo',
        ]);

        $user = $this->createClientUser('oauth-ep-'.bin2hex(random_bytes(3)).'@example.test');
        UserSocialBinding::query()->create([
            'user_id' => (int) $user->id,
            'provider' => $code,
            'channel' => $code,
            'social_uid' => 'bound-ep-uid-1',
            'nickname' => 'Bound EP',
        ]);

        $basePayload = [
            'code' => $code,
            'name' => 'OIDC Endpoint Guard',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-ep',
            'issuer' => 'https://idp-ep.example.test/tenant-a',
            'auth_url' => 'https://idp-ep.example.test/tenant-a/authorize',
            'token_url' => 'https://idp-ep.example.test/tenant-a/token',
            'userinfo_url' => 'https://idp-ep.example.test/tenant-a/userinfo',
        ];

        // 仅变更 auth_url / token_url / 同域不同 path 均须返回 422
        $this->putJson('/api/v2/admin/oauth-providers/'.$provider->id, [
            ...$basePayload,
            'auth_url' => 'https://idp-ep.example.test/tenant-b/authorize',
        ])->assertStatus(422);

        $this->putJson('/api/v2/admin/oauth-providers/'.$provider->id, [
            ...$basePayload,
            'token_url' => 'https://idp-ep.example.test/tenant-b/token',
        ])->assertStatus(422);

        $this->putJson('/api/v2/admin/oauth-providers/'.$provider->id, [
            ...$basePayload,
            'userinfo_url' => 'https://idp-ep.example.test/tenant-b/userinfo',
        ])->assertStatus(422);

        $this->putJson('/api/v2/admin/oauth-providers/'.$provider->id, [
            ...$basePayload,
            'issuer' => 'https://idp-ep.example.test/tenant-b',
        ])->assertStatus(422);

        // 仅变更端点 query 参数（如切换租户/应用参数）同样触发历史绑定 422 阻断
        $this->putJson('/api/v2/admin/oauth-providers/'.$provider->id, [
            ...$basePayload,
            'auth_url' => 'https://idp-ep.example.test/tenant-a/authorize?tenant=other',
        ])->assertStatus(422);

        // 带 query 参数的既有配置：参数值变化返回 422，参数仅顺序不同应放行
        $queryCode = 'oidc-query-'.bin2hex(random_bytes(3));
        $queryProvider = OAuthProvider::query()->create([
            'code' => $queryCode,
            'name' => 'OIDC Query Guard',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-q',
            'client_secret_cipher' => 'secret-q',
            'issuer' => 'https://idp-q.example.test',
            'auth_url' => 'https://idp-q.example.test/authorize?a=1&b=2',
            'token_url' => 'https://idp-q.example.test/token?x=10',
            'userinfo_url' => 'https://idp-q.example.test/userinfo',
        ]);
        UserSocialBinding::query()->create([
            'user_id' => (int) $user->id,
            'provider' => $queryCode,
            'channel' => $queryCode,
            'social_uid' => 'bound-q-uid-1',
            'nickname' => 'Bound Query',
        ]);

        $this->putJson('/api/v2/admin/oauth-providers/'.$queryProvider->id, [
            'code' => $queryCode,
            'name' => 'OIDC Query Guard',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-q',
            'issuer' => 'https://idp-q.example.test',
            'auth_url' => 'https://idp-q.example.test/authorize?a=1&b=999',
            'token_url' => 'https://idp-q.example.test/token?x=10',
            'userinfo_url' => 'https://idp-q.example.test/userinfo',
        ])->assertStatus(422);

        $this->putJson('/api/v2/admin/oauth-providers/'.$queryProvider->id, [
            'code' => $queryCode,
            'name' => 'OIDC Query Guard',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-q',
            'issuer' => 'https://idp-q.example.test',
            'auth_url' => 'https://idp-q.example.test/authorize?b=2&a=1',
            'token_url' => 'https://idp-q.example.test/token?x=10',
            'userinfo_url' => 'https://idp-q.example.test/userinfo',
        ])->assertOk();

        // 规范化等价写法（大写 scheme/host、默认 443 端口、末尾斜杠）应放行
        $this->putJson('/api/v2/admin/oauth-providers/'.$provider->id, [
            ...$basePayload,
            'issuer' => 'HTTPS://IDP-EP.EXAMPLE.TEST:443/tenant-a/',
            'auth_url' => 'HTTPS://IDP-EP.EXAMPLE.TEST:443/tenant-a/authorize/',
            'token_url' => 'HTTPS://IDP-EP.EXAMPLE.TEST:443/tenant-a/token/',
            'userinfo_url' => 'HTTPS://IDP-EP.EXAMPLE.TEST:443/tenant-a/userinfo/',
        ])->assertOk();

        // 新建时复用存在历史绑定的 code 必须被 422 拦截
        $orphanCode = 'oidc-orphan-'.bin2hex(random_bytes(3));
        UserSocialBinding::query()->create([
            'user_id' => (int) $user->id,
            'provider' => $orphanCode,
            'channel' => $orphanCode,
            'social_uid' => 'bound-orphan-uid-1',
            'nickname' => 'Bound Orphan',
        ]);

        $this->postJson('/api/v2/admin/oauth-providers', [
            'code' => $orphanCode,
            'name' => 'Reused Orphan Code',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-orphan',
            'client_secret' => 'secret-orphan',
            'issuer' => 'https://idp-orphan.example.test',
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', '该提供商编码存在历史绑定记录，请更换编码或先清理绑定后再创建');
    }

    public function test_oauth_exchange_rejects_when_password_changes_during_window(): void
    {
        $provider = OAuthProvider::query()->create([
            'code' => 'oidc-pwd-'.bin2hex(random_bytes(3)),
            'name' => 'OIDC Password Window',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'cid-pwd',
            'client_secret_cipher' => 'csecret-pwd',
            'auth_url' => 'https://idp.example.test/authorize',
            'token_url' => 'https://idp.example.test/token',
            'userinfo_url' => 'https://idp.example.test/userinfo',
            'auto_register' => false,
            'email_claim_enabled' => true,
        ]);

        $user = $this->createClientUser('oauth-pwd-win-'.bin2hex(random_bytes(3)).'@example.test');
        Http::fake([
            'https://idp.example.test/token' => Http::response(['access_token' => 'fake-access-token'], 200),
            'https://idp.example.test/userinfo' => Http::response([
                'sub' => 'sub-pwd-win-1',
                'name' => 'Pwd Window',
                'email' => $user->email,
                'email_verified' => true,
            ], 200),
        ]);

        $oauthService = app(OAuthLoginService::class);
        $started = $oauthService->start($provider->code, ['intent' => 'login'], $oauthService->callbackUrl());
        $cb = $oauthService->handleCallback('code-pwd', (string) $started['state'], '127.0.0.1', 'TestUA');

        // callback 后尚未签发任何 PAT
        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', (int) $user->id)->count());

        // 30 秒 exchange 窗口内发生改密：exchange 必须拒绝且不得签发 PAT
        $user->update(['password' => 'RotatedPass@123456']);

        $this->postJson('/api/v2/client/auth/social/oauth/exchange', [
            'code' => (string) $cb['code'],
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', (int) $user->id)->count());
    }

    public function test_oauth_provider_code_max_32_and_corrupted_secret_isolation(): void
    {
        $admin = $this->createAdmin([
            AdminPermissions::INTEGRATION_PLUGIN_VIEW,
            AdminPermissions::INTEGRATION_PLUGIN_MANAGE,
        ]);
        Sanctum::actingAs($admin);

        // 33 字符 code 超过 user_social_bindings.provider(32) 列宽，必须 422 拒绝
        $this->postJson('/api/v2/admin/oauth-providers', [
            'code' => str_repeat('a', 33),
            'name' => 'Too Long Code',
            'driver' => OAuthProvider::DRIVER_GITHUB,
            'enabled' => false,
            'client_id' => 'cid-33',
            'client_secret' => 'sec-33',
        ])->assertStatus(422);

        // 32 字符 code 允许创建
        $exact32Code = 'p'.bin2hex(random_bytes(15)).'z';
        $this->assertSame(32, strlen($exact32Code));
        $this->postJson('/api/v2/admin/oauth-providers', [
            'code' => $exact32Code,
            'name' => 'Exact 32 Code',
            'driver' => OAuthProvider::DRIVER_GITHUB,
            'enabled' => true,
            'client_id' => 'cid-32',
            'client_secret' => 'sec-32',
        ])->assertOk();

        // 单条密文损坏时：公开列表隐藏损坏条但不影响其他正常提供商；管理端列表标记 secret_unreadable=true 并支持重新覆盖恢复
        $healthyCode = 'healthy-'.bin2hex(random_bytes(3));
        $brokenCode = 'broken-'.bin2hex(random_bytes(3));

        OAuthProvider::query()->create([
            'code' => $healthyCode,
            'name' => 'Healthy Provider',
            'driver' => OAuthProvider::DRIVER_GITHUB,
            'enabled' => true,
            'client_id' => 'cid-h',
            'client_secret_cipher' => 'sec-h',
        ]);
        $broken = OAuthProvider::query()->create([
            'code' => $brokenCode,
            'name' => 'Broken Provider',
            'driver' => OAuthProvider::DRIVER_GITHUB,
            'enabled' => true,
            'client_id' => 'cid-b',
            'client_secret_cipher' => 'sec-b',
        ]);

        DB::table('oauth_providers')
            ->where('id', (int) $broken->id)
            ->update(['client_secret_cipher' => 'corrupted-not-valid-cipher']);

        $publicCodes = collect((array) $this->getJson('/api/v2/client/auth/social/oauth/providers')->assertOk()->json('data.list'))
            ->pluck('code')
            ->all();
        $this->assertContains($healthyCode, $publicCodes);
        $this->assertNotContains($brokenCode, $publicCodes);

        $adminList = collect((array) $this->getJson('/api/v2/admin/oauth-providers')->assertOk()->json('data.list'));
        $brokenRow = $adminList->firstWhere('code', $brokenCode);
        $this->assertIsArray($brokenRow);
        $this->assertFalse((bool) ($brokenRow['has_client_secret'] ?? true));
        $this->assertTrue((bool) ($brokenRow['secret_unreadable'] ?? false));

        // 管理员重填密钥可恢复该提供商
        $this->putJson('/api/v2/admin/oauth-providers/'.$broken->id, [
            'code' => $brokenCode,
            'name' => 'Broken Provider Recovered',
            'driver' => OAuthProvider::DRIVER_GITHUB,
            'enabled' => true,
            'client_id' => 'cid-b',
            'client_secret' => 'new-valid-secret',
        ])->assertOk();

        $recoveredRow = collect((array) $this->getJson('/api/v2/admin/oauth-providers')->assertOk()->json('data.list'))
            ->firstWhere('code', $brokenCode);
        $this->assertTrue((bool) ($recoveredRow['has_client_secret'] ?? false));
        $this->assertFalse((bool) ($recoveredRow['secret_unreadable'] ?? true));
    }

    private function createClientUser(string $email, int $status = 1): User
    {
        return User::query()->create([
            'email' => $email,
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => $status,
            'nickname' => 'OAuth Test',
            'login_email_alert' => 0,
            'login_notify' => 0,
            'login_location_alert' => 0,
        ]);
    }

    /**
     * @param  string[]  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'oauth-sec-role-'.$suffix,
            'label' => 'OAuth Sec Role',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'oauth-sec-admin-'.$suffix,
            'password' => 'Temp@123456',
            'nickname' => 'OAuth Sec Admin',
            'email' => 'oauth-sec-'.$suffix.'@example.test',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
    }
}
