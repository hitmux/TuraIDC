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
use App\Services\Auth\BrowserSessionService;
use App\Services\Auth\OAuth\GenericOAuth2Driver;
use App\Services\Auth\OAuth\GithubDriver;
use App\Services\Auth\OAuth\OAuthLoginService;
use App\Services\Auth\OAuth\OidcDriver;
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

        // 4. callback 后但在 exchange 前账号被禁用：exchange 必须 403 拒绝并吊销新签 PAT
        $state4 = (string) $oauthService->start($provider->code, ['intent' => 'login'], $oauthService->callbackUrl())['state'];
        $cb4 = $oauthService->handleCallback('c4', $state4, '127.0.0.1', 'TestUA');
        $beforeCount = PersonalAccessToken::query()->where('tokenable_id', (int) $lateDisableUser->id)->count();
        $lateDisableUser->update(['status' => 0]);

        $this->postJson('/api/v2/client/auth/social/oauth/exchange', [
            'code' => (string) $cb4['code'],
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        $afterCount = PersonalAccessToken::query()->where('tokenable_id', (int) $lateDisableUser->id)->count();
        $this->assertLessThan($beforeCount, $afterCount, 'exchange 拦截禁用账号时必须吊销窗口期签发的 PAT');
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
            ->postJson('/api/v2/client/auth/2fa/setup')
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);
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
