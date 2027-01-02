<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\Integrations\Social\SocialLoginProvider;
use App\Exceptions\BusinessException;
use App\Http\Controllers\BrowserSessionController;
use App\Models\AdminUser;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\BrowserSessionService;
use App\Services\Auth\GeeTestService;
use App\Services\Auth\SocialLoginPluginResolver;
use App\Services\Auth\SocialLoginService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class BrowserSessionTransportTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://api.example.test', 'app.frontend_url' => 'https://www.example.test',
            'app.client_console_url' => 'https://console.example.test', 'app.admin_url' => 'https://admin.example.test',
            'cors.allowed_origins' => ['https://www.example.test', 'https://console.example.test', 'https://admin.example.test', 'https://extra.example.test'],
            'sanctum.expiration' => 1440,
        ]);
        foreach (['client', 'admin'] as $role) {
            Route::middleware(['api', 'auth:sanctum', 'ensure.'.$role])
                ->post('/api/v2/'.$role.'/session-test', static fn (Request $request) => response()->json(['id' => $request->user()->id]));
        }
    }

    public function test_migration_rotates_only_selected_pat_and_keeps_name_abilities_and_remaining_lifetime(): void
    {
        foreach (['client', 'admin'] as $role) {
            $user = $this->user($role);
            $expiry = now()->addMinutes(20)->startOfSecond();
            $old = $user->createToken($role === 'client' ? 'admin-login-as:fixture' : 'admin-token', ['read'], $expiry);
            $other = $user->createToken('ordinary-api', ['*']);
            $response = $this->send('POST', $role, '/auth/browser-session', [], ['HTTP_AUTHORIZATION' => 'Bearer '.$old->plainTextToken])
                ->assertOk()->assertJsonPath('data.authenticated', true)->assertJsonMissingPath('data.token');
            $cookie = $this->sessionCookie($response, $role);
            $this->assertTrue($cookie->isHttpOnly());
            $this->assertTrue($cookie->isSecure());
            $this->assertNull($cookie->getDomain());
            $this->assertSame('/', $cookie->getPath());
            $this->assertStringStartsWith('__Host-', $cookie->getName());
            $this->assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
            $this->assertNull(PersonalAccessToken::findToken($old->plainTextToken));
            $this->assertNotNull(PersonalAccessToken::findToken($other->plainTextToken));
            $new = $user->tokens()->where('id', '!=', $other->accessToken->id)->sole();
            $this->assertSame($old->accessToken->name, $new->name);
            $this->assertSame(['read'], $new->abilities);
            $this->assertTrue($expiry->equalTo($new->expires_at));
            $cookies = [$cookie->getName() => $cookie->getValue()];
            $this->send('GET', $role, '/auth/browser-session', $cookies)->assertJsonPath('data.csrf_token', $response->json('data.csrf_token'));
            $this->send('POST', $role, '/session-test', $cookies)->assertStatus(419);
            $this->send('POST', $role, '/session-test', $cookies, ['HTTP_X_CSRF_TOKEN' => 'wrong'])->assertStatus(419);
            $write = $this->send('POST', $role, '/session-test', $cookies, ['HTTP_X_CSRF_TOKEN' => $response->json('data.csrf_token')]);
            if ($role === 'client') {
                $write->assertForbidden();
            } else {
                $write->assertOk()->assertJsonPath('id', $user->id);
            }
            // 同一个旧凭据再次迁移不得再签发第二份 PAT。
            $this->send('POST', $role, '/auth/browser-session', [], ['HTTP_AUTHORIZATION' => 'Bearer '.$old->plainTextToken])->assertStatus(401);
            $this->assertSame(2, $user->tokens()->count());
        }
    }

    public function test_untrusted_origin_or_missing_browser_header_cannot_consume_old_pat(): void
    {
        $token = $this->user()->createToken('client-token')->plainTextToken;
        foreach (['https://attacker.example.test', 'null', ''] as $origin) {
            $this->send('POST', 'client', '/auth/browser-session', [], ['HTTP_ORIGIN' => $origin, 'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'HTTP_REFERER' => 'https://console.example.test/'])->assertStatus(403);
            $this->assertNotNull(PersonalAccessToken::findToken($token));
        }
        $this->send('POST', 'client', '/auth/browser-session', [], ['HTTP_X_BROWSER_SESSION' => '', 'HTTP_AUTHORIZATION' => 'Bearer '.$token])
            ->assertJsonPath('code', 40300);
        $this->assertNotNull(PersonalAccessToken::findToken($token));
    }

    public function test_unauthenticated_bootstrap_never_deletes_a_cookie_created_by_another_tab(): void
    {
        foreach (['client', 'admin'] as $role) {
            foreach ([[], ['HTTP_AUTHORIZATION' => 'Bearer invalid']] as $headers) {
                $response = $this->send('GET', $role, '/auth/browser-session', [], $headers)
                    ->assertOk()->assertJsonPath('data.authenticated', false);
                $this->assertSame([], $response->headers->getCookies());
            }
        }
    }

    public function test_sibling_frontends_cannot_read_or_use_another_roles_browser_session(): void
    {
        foreach (['client', 'admin'] as $role) {
            $token = $this->user($role)->createToken($role.'-token')->plainTextToken;
            $sessions = app(BrowserSessionService::class);
            $cookie = $sessions->cookie(Request::create('https://api.example.test'), $role, $token);
            $origins = $role === 'admin' ? ['https://www.example.test', 'https://console.example.test', 'https://extra.example.test'] : ['https://admin.example.test', 'https://extra.example.test'];
            foreach ($origins as $origin) {
                $headers = ['HTTP_ORIGIN' => $origin, 'HTTP_X_CSRF_TOKEN' => $sessions->csrfToken($role, $token)];
                $cookies = [$cookie->getName() => $cookie->getValue()];
                $this->send('GET', $role, '/auth/browser-session', $cookies, $headers)->assertStatus(403);
                $this->send('POST', $role, '/session-test', $cookies, $headers)->assertStatus(403);
                $this->assertNotNull(PersonalAccessToken::findToken($token));
            }
        }
    }

    public function test_explicit_invalid_bearer_never_falls_back_to_valid_cookie_or_web_user(): void
    {
        $user = $this->user();
        $token = $user->createToken('client-token')->plainTextToken;
        $cookie = app(BrowserSessionService::class)->cookie(Request::create('https://api.example.test'), 'client', $token);
        $this->app['auth']->guard('web')->setUser($user);
        $this->call('POST', '/api/v2/client/session-test', [], [$cookie->getName() => $cookie->getValue()], [], [
            'HTTP_ACCEPT' => 'application/json', 'HTTP_X_BROWSER_SESSION' => 'v1',
            'HTTP_ORIGIN' => 'https://console.example.test', 'HTTP_AUTHORIZATION' => 'Bearer invalid',
        ])
            ->assertStatus(401);
    }

    public function test_explicit_api_bearer_remains_usable_without_csrf_and_cookie_is_ignored_without_browser_header(): void
    {
        $user = $this->user();
        $token = $user->createToken('ordinary-api')->plainTextToken;
        $this->send('POST', 'client', '/session-test', [], ['HTTP_X_BROWSER_SESSION' => '', 'HTTP_AUTHORIZATION' => 'Bearer '.$token])
            ->assertOk()->assertJsonPath('id', $user->id);
        $cookie = app(BrowserSessionService::class)->cookie(Request::create('https://api.example.test'), 'client', $token);
        $this->send('POST', 'client', '/session-test', [$cookie->getName() => $cookie->getValue()], ['HTTP_X_BROWSER_SESSION' => ''])
            ->assertStatus(401);
    }

    public function test_role_transplant_revocation_idle_and_expiry_are_rejected(): void
    {
        $user = $this->user();
        $token = $user->createToken('client-token');
        $sessions = app(BrowserSessionService::class);
        $cookie = $sessions->cookie(Request::create('https://api.example.test'), 'client', $token->plainTextToken);
        $this->send('GET', 'admin', '/auth/browser-session', [$sessions->cookieName('admin') => $cookie->getValue()])
            ->assertJsonPath('data.authenticated', false);
        $wrongRoleCookie = $sessions->cookie(Request::create('https://api.example.test'), 'admin', $token->plainTextToken);
        $this->send('GET', 'admin', '/auth/browser-session', [$wrongRoleCookie->getName() => $wrongRoleCookie->getValue()])
            ->assertJsonPath('data.authenticated', false);
        $cookies = [$cookie->getName() => $cookie->getValue()];
        $token->accessToken->forceFill(['last_used_at' => now()->subSeconds((int) config('sanctum.idle_timeout') + 1)])->save();
        $this->send('GET', 'client', '/auth/browser-session', $cookies)->assertJsonPath('data.authenticated', false);
        $this->assertNull(PersonalAccessToken::findToken($token->plainTextToken));
        $expired = $user->createToken('expired', ['*'], now()->subMinute());
        $expiredCookie = $sessions->cookie(Request::create('https://api.example.test'), 'client', $expired->plainTextToken);
        $this->send('GET', 'client', '/auth/browser-session', [$expiredCookie->getName() => $expiredCookie->getValue()])
            ->assertJsonPath('data.authenticated', false);
    }

    public function test_password_reset_cannot_be_undone_by_a_previously_authenticated_migration_request(): void
    {
        $user = $this->user();
        $old = $user->createToken('client-token');
        $user->withAccessToken($old->accessToken);
        app(AuthService::class)->resetClientPassword($user, 'New@12345678');
        $request = Request::create('/api/v2/client/auth/browser-session', 'POST');
        $request->headers->set('X-Browser-Session', 'v1');
        $request->attributes->set('browser_session_explicit_authorization', true);
        $request->setUserResolver(static fn () => $user);
        try {
            app(BrowserSessionController::class)->migrate($request);
            $this->fail('Revoked PAT must not be restored');
        } catch (BusinessException $exception) {
            $this->assertSame(40100, $exception->getErrorCode());
        }
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_cookie_logout_revokes_current_pat_and_clears_cookie(): void
    {
        foreach (['client', 'admin'] as $role) {
            $user = $this->user($role);
            $token = $user->createToken($role.'-token')->plainTextToken;
            $sessions = app(BrowserSessionService::class);
            $cookie = $sessions->cookie(Request::create('https://api.example.test'), $role, $token);
            $response = $this->send('POST', $role, '/auth/logout', [$cookie->getName() => $cookie->getValue()], ['HTTP_X_CSRF_TOKEN' => $sessions->csrfToken($role, $token)])
                ->assertOk()->assertJsonPath('code', 0);
            $this->assertLessThan(time(), $this->sessionCookie($response, $role)->getExpiresTime());
            $this->assertNull(PersonalAccessToken::findToken($token));
        }
    }

    public function test_browser_login_hides_pat_but_api_login_still_returns_bearer(): void
    {
        $this->mock(GeeTestService::class)->shouldReceive('isEnabled')->andReturnFalse();
        foreach (['client', 'admin'] as $role) {
            $user = $this->user($role);
            $data = ['password' => 'Test@123456'];
            $data[$role === 'client' ? 'account' : 'username'] = $role === 'client' ? $user->email : $user->username;
            $response = $this->send('POST', $role, '/login', [], [], $data)
                ->assertOk()->assertJsonPath('code', 0)->assertJsonMissingPath('data.token')
                ->assertJsonPath('data.browser_session.authenticated', true);
            $cookie = $this->sessionCookie($response, $role);
            $this->send('GET', $role, '/auth/browser-session', [$cookie->getName() => $cookie->getValue()])
                ->assertJsonPath('data.csrf_token', $response->json('data.browser_session.csrf_token'));
            $this->send('POST', $role, '/login', [], ['HTTP_X_BROWSER_SESSION' => ''], $data)
                ->assertOk()->assertJsonPath('code', 0)->assertJsonStructure(['data' => ['token']]);
        }
    }

    public function test_social_callback_issues_browser_session_and_strips_login_token_while_stale_cookie_is_allowed(): void
    {
        $user = $this->user('client');
        $provider = new class implements SocialLoginProvider
        {
            public function key(): string
            {
                return 'rainbow';
            }

            public function label(): string
            {
                return '彩虹聚合登录';
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function enabledChannels(): array
            {
                return ['qq'];
            }

            public function channelLabels(): array
            {
                return ['qq' => 'QQ'];
            }

            public function autoRegisterEnabled(): bool
            {
                return false;
            }

            public function authorizeUrl(string $channel, string $redirectUri, string $state): string
            {
                return 'https://social.example.test/authorize?state='.$state;
            }

            public function fetchUser(string $channel, string $code): array
            {
                return [
                    'social_uid' => 'social-uid-browser-1',
                    'nickname' => 'SocialUser',
                    'avatar' => '',
                    'gender' => '',
                    'location' => '',
                    'ip' => '127.0.0.1',
                    'raw' => [],
                ];
            }
        };

        $resolver = $this->mock(SocialLoginPluginResolver::class);
        $resolver->shouldReceive('resolve')->andReturn($provider);

        $socialService = app(SocialLoginService::class);
        $socialService->bind($user, 'rainbow', 'qq', [
            'social_uid' => 'social-uid-browser-1',
            'nickname' => 'SocialUser',
            'avatar' => '',
        ]);

        // 残留坏 Cookie 访问 social redirect / callback 不得触发 419
        $staleCookies = [app(BrowserSessionService::class)->cookieName('client') => 'stale-corrupted-cookie'];
        $redirectResp = $this->send('POST', 'client', '/auth/social/qq/redirect', $staleCookies, [], [
            'redirect_uri' => 'https://console.example.test/client/login',
        ])->assertOk()->assertJsonPath('code', 0);

        $state = (string) $redirectResp->json('data.state');
        $callbackCookies = $staleCookies;
        foreach ($redirectResp->headers->getCookies() as $respCookie) {
            if ($respCookie->getName() === 'social_state_nonce') {
                $callbackCookies['social_state_nonce'] = (string) $respCookie->getValue();
            }
        }
        $callbackResp = $this->send('POST', 'client', '/auth/social/qq/callback', $callbackCookies, [], [
            'code' => 'auth-code-1',
            'state' => $state,
        ])->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.bound', true)
            ->assertJsonPath('data.login_token', null)
            ->assertJsonPath('data.browser_session.authenticated', true);

        $cookie = $this->sessionCookie($callbackResp, 'client');
        $this->send('GET', 'client', '/auth/browser-session', [$cookie->getName() => $cookie->getValue()])
            ->assertOk()
            ->assertJsonPath('data.authenticated', true)
            ->assertJsonPath('data.csrf_token', $callbackResp->json('data.browser_session.csrf_token'));

        // 非浏览器 API 客户端仍正常收到明文 login_token
        $apiState = $socialService->issueState('rainbow', 'qq', ['intent' => 'login']);
        $apiResp = $this->send('POST', 'client', '/auth/social/qq/callback', [], ['HTTP_X_BROWSER_SESSION' => ''], [
            'code' => 'auth-code-2',
            'state' => $apiState,
        ])->assertOk()->assertJsonPath('code', 0);
        $this->assertNotEmpty($apiResp->json('data.login_token'));
    }

    public function test_empty_key_cannot_issue_csrf_tokens(): void
    {
        config(['app.key' => '']);
        $this->expectException(\LogicException::class);
        app(BrowserSessionService::class)->csrfToken('client', 'fixture-token');
    }

    public function test_standard_stateful_api_requests_have_csrf_protection(): void
    {
        config(['sanctum.stateful' => ['console.example.test']]);
        $this->app->bind(PreventRequestForgery::class, static function ($app) {
            return new class($app, $app['encrypter']) extends PreventRequestForgery
            {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            };
        });
        $this->send('POST', 'client', '/session-test', [], ['HTTP_X_BROWSER_SESSION' => ''])->assertStatus(419);
        $token = $this->user()->createToken('ordinary-api')->plainTextToken;
        $this->send('POST', 'client', '/session-test', [], ['HTTP_X_BROWSER_SESSION' => '', 'HTTP_AUTHORIZATION' => 'Bearer '.$token])
            ->assertOk();
    }

    private function user(string $role = 'client'): User|AdminUser
    {
        $suffix = bin2hex(random_bytes(6));
        if ($role === 'admin') {
            $adminRole = Role::query()->create(['name' => 'session-'.$suffix, 'label' => 'Session', 'permissions' => []]);

            return AdminUser::query()->create(['username' => 'session-'.$suffix, 'role_id' => $adminRole->id, 'nickname' => 'Session', 'password' => 'Test@123456', 'email' => 'admin-'.$suffix.'@example.test', 'status' => 1]);
        }

        return User::query()->create(['email' => 'session-'.$suffix.'@example.test', 'password' => 'Test@123456', 'phone' => '13'.random_int(100000000, 999999999), 'nickname' => 'Session', 'status' => 1, 'login_notify' => 0]);
    }

    private function send(string $method, string $role, string $path, array $cookies = [], array $headers = [], array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->call($method, '/api/v2/'.$role.$path, [], $cookies, [], array_merge([
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BROWSER_SESSION' => 'v1', 'HTTP_ORIGIN' => $role === 'admin' ? 'https://admin.example.test' : 'https://console.example.test',
        ], $headers), json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function sessionCookie(TestResponse $response, string $role): Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === app(BrowserSessionService::class)->cookieName($role)) {
                return $cookie;
            }
        }
        $this->fail('Missing browser session cookie');
    }
}
