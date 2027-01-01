<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\EnsureAdminAuthenticated;
use App\Http\Middleware\EnsureClientAuthenticated;
use App\Http\Middleware\EnsureZjmfUpstreamAuthenticated;
use App\Http\Middleware\VerifyAlipayCallbackSignature;
use App\Http\Middleware\VerifyCallbackSignature;
use App\Http\Middleware\VerifyInternalSubsystemSignature;
use App\Http\Middleware\VerifyPaymentCallbackSignature;
use App\Http\Middleware\VerifyTicketUpstreamCallbackSignature;
use App\Models\AdminUser;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 全路由认证与角色授权矩阵自动化安全测试。
 *
 * 相比 `audit:admin-routes`（仅查 admin 权限码）和 `ClientTenantIdorMatrixTest`（仅查带参数 client 路由），
 * 本测试面向全仓所有受保护 API 域建立双层门禁：
 * 1. 静态中间件矩阵：逐条核对 api/v2/admin、api/v2/client（含无路径参数端点）、api/v2/open、
 *    api/v2/zjmf、api/internal/v1 的认证/验签中间件绑定，杜绝新接口漏鉴权；
 * 2. 动态运行时矩阵：实际经由 HTTP Kernel 发起请求，验证未登录访客、普通用户越权访问管理端、
 *    零权限管理员访问受控管理端点时一律在鉴权层被拦截（401/403 或 ZJMF status=405）。
 */
class RouteAuthorizationMatrixTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 经审计允许免 auth:sanctum 的管理端入口（method + uri 精确匹配）。
     *
     * @var list<string>
     */
    private const array AUDITED_PUBLIC_ADMIN_ROUTES = [
        'GET api/v2/admin/auth/browser-session',
        'POST api/v2/admin/auth/passkey/login',
        'POST api/v2/admin/auth/passkey/login/options',
        'POST api/v2/admin/login',
        'POST api/v2/admin/login/2fa',
    ];

    /**
     * 经审计允许免 auth:sanctum 的客户端入口（登录/注册/找回/2FA/Passkey/OAuth/回调/短票据）。
     *
     * @var list<string>
     */
    private const array AUDITED_PUBLIC_CLIENT_ROUTES = [
        'POST api/v2/client/auth/2fa/recover/email',
        'POST api/v2/client/auth/2fa/recover/email/verify',
        'POST api/v2/client/auth/2fa/recover/phone',
        'POST api/v2/client/auth/2fa/recover/phone/verify',
        'GET api/v2/client/auth/browser-session',
        'GET api/v2/client/auth/captcha-config',
        'GET api/v2/client/auth/captcha-script',
        'POST api/v2/client/auth/email-code',
        'POST api/v2/client/auth/login-as/exchange',
        'POST api/v2/client/auth/login-by-code',
        'POST api/v2/client/auth/passkey/login',
        'POST api/v2/client/auth/passkey/login/options',
        'POST api/v2/client/auth/phone-code',
        'POST api/v2/client/auth/reset-password',
        'GET api/v2/client/auth/social/oauth/callback',
        'POST api/v2/client/auth/social/oauth/exchange',
        'GET api/v2/client/auth/social/oauth/providers',
        'POST api/v2/client/auth/social/oauth/{provider}/start',
        'GET api/v2/client/auth/social/providers',
        'POST api/v2/client/auth/social/{channel}/callback',
        'POST api/v2/client/auth/social/{channel}/redirect',
        'POST api/v2/client/login',
        'POST api/v2/client/login/2fa',
        'POST api/v2/client/payment/alipay/notify',
        'GET api/v2/client/payment/notify/{gateway}',
        'POST api/v2/client/payment/notify/{gateway}',
        'POST api/v2/client/register',
        'POST api/v2/client/services/{service}/console-area/actions',
        'GET api/v2/client/services/{service}/console-area/asset',
        'GET api/v2/client/services/{service}/console-area/content',
        'POST api/v2/client/tickets/upstream/replies',
        'GET api/v2/client/verification/callback',
        'POST api/v2/client/verification/callback',
        'GET api/v2/client/verification/scan',
        'GET api/v2/client/vnc-tokens/{token}',
    ];

    /**
     * 经审计允许免 zjmf.upstream 的登录签发入口。
     *
     * @var list<string>
     */
    private const array AUDITED_PUBLIC_ZJMF_LOGIN_ROUTES = [
        'POST api/v2/zjmf/zjmf_api_login',
        'POST api/v2/zjmf/local/zjmf_api_login',
        'POST api/v2/zjmf/v10/api/v1/auth',
    ];

    /**
     * 经审计绑定 zjmf.upstream:v10,catalog 且允许匿名只读访问的公开商品目录入口。
     *
     * @var list<string>
     */
    private const array AUDITED_PUBLIC_ZJMF_CATALOG_ROUTES = [
        'GET api/v2/zjmf/v10/api/v1/product',
        'GET api/v2/zjmf/v10/api/v1/group/product',
        'GET api/v2/zjmf/v10/api/v1/product/{id}',
    ];

    /**
     * 回调类免登录路由必须绑定对应的签名校验中间件。
     *
     * @var array<string, list<string>>
     */
    private const array REQUIRED_CALLBACK_SIGNATURE_MIDDLEWARE = [
        'api/v2/client/payment/alipay/notify' => ['verify.alipay.callback', VerifyAlipayCallbackSignature::class],
        'api/v2/client/payment/notify/{gateway}' => ['verify.payment.callback', VerifyPaymentCallbackSignature::class],
        'api/v2/client/verification/callback' => ['verify.callback', VerifyCallbackSignature::class],
        'api/v2/client/tickets/upstream/replies' => ['verify.ticket.upstream.callback', VerifyTicketUpstreamCallbackSignature::class],
        'api/ticket_reply/sync' => ['verify.ticket.upstream.callback', VerifyTicketUpstreamCallbackSignature::class],
        'api/host/sync' => ['verify.ticket.upstream.callback', VerifyTicketUpstreamCallbackSignature::class],
    ];

    public function test_all_protected_api_domains_bind_required_authentication_middleware(): void
    {
        $violations = [];
        $verifiedCallbacks = [];

        /** @var LaravelRoute $route */
        foreach (Route::getRoutes() as $route) {
            $uri = ltrim($route->uri(), '/');
            $methods = $this->httpMethods($route);
            $middlewares = $route->gatherMiddleware();

            if (isset(self::REQUIRED_CALLBACK_SIGNATURE_MIDDLEWARE[$uri])) {
                $expected = self::REQUIRED_CALLBACK_SIGNATURE_MIDDLEWARE[$uri];
                if (! $this->hasAnyMiddleware($middlewares, $expected)) {
                    $violations[] = sprintf('[callback-signature] %s /%s 缺少验签中间件', implode('|', $methods), $uri);
                } else {
                    $verifiedCallbacks[$uri] = true;
                }
            }

            if (str_starts_with($uri, 'api/v2/admin/')) {
                foreach ($methods as $method) {
                    if (in_array("{$method} {$uri}", self::AUDITED_PUBLIC_ADMIN_ROUTES, true)) {
                        continue;
                    }
                    if (! $this->hasAnyMiddleware($middlewares, ['auth:sanctum', 'Illuminate\Auth\Middleware\Authenticate:sanctum'])
                        || ! $this->hasAnyMiddleware($middlewares, ['ensure.admin', EnsureAdminAuthenticated::class])) {
                        $violations[] = sprintf('[admin-auth] %s /%s 缺少 auth:sanctum 或 ensure.admin', $method, $uri);
                    }
                }

                continue;
            }

            if (str_starts_with($uri, 'api/v2/client/')) {
                foreach ($methods as $method) {
                    if (in_array("{$method} {$uri}", self::AUDITED_PUBLIC_CLIENT_ROUTES, true)) {
                        continue;
                    }
                    if (! $this->hasAnyMiddleware($middlewares, ['auth:sanctum', 'Illuminate\Auth\Middleware\Authenticate:sanctum'])
                        || ! $this->hasAnyMiddleware($middlewares, ['ensure.client', EnsureClientAuthenticated::class])) {
                        $violations[] = sprintf('[client-auth] %s /%s 缺少 auth:sanctum 或 ensure.client', $method, $uri);
                    }
                }

                continue;
            }

            if (str_starts_with($uri, 'api/v2/open/')) {
                if (! $this->hasAnyMiddleware($middlewares, ['api.key', AuthenticateApiKey::class])) {
                    $violations[] = sprintf('[open-api-key] %s /%s 缺少 api.key 中间件', implode('|', $methods), $uri);
                }

                continue;
            }

            if (str_starts_with($uri, 'api/v2/zjmf/')) {
                foreach ($methods as $method) {
                    if (in_array("{$method} {$uri}", self::AUDITED_PUBLIC_ZJMF_LOGIN_ROUTES, true)) {
                        continue;
                    }
                    if (! $this->hasAnyMiddleware($middlewares, ['zjmf.upstream', EnsureZjmfUpstreamAuthenticated::class])) {
                        $violations[] = sprintf('[zjmf-auth] %s /%s 缺少 zjmf.upstream 中间件', $method, $uri);
                    }
                }

                continue;
            }

            if (str_starts_with($uri, 'api/internal/')) {
                if (! $this->hasAnyMiddleware($middlewares, ['internal.subsystem', VerifyInternalSubsystemSignature::class])) {
                    $violations[] = sprintf('[internal-hmac] %s /%s 缺少 internal.subsystem 中间件', implode('|', $methods), $uri);
                }
            }
        }

        foreach (array_keys(self::REQUIRED_CALLBACK_SIGNATURE_MIDDLEWARE) as $callbackUri) {
            $this->assertArrayHasKey($callbackUri, $verifiedCallbacks, "关键回调路由 /{$callbackUri} 未注册或未通过验签校验");
        }

        $this->assertSame([], $violations, "路由认证中间件矩阵存在缺口：\n".implode("\n", $violations));
    }

    public function test_unauthenticated_requests_are_rejected_across_all_protected_routes(): void
    {
        $failures = [];
        $checkedCount = 0;

        /** @var LaravelRoute $route */
        foreach (Route::getRoutes() as $route) {
            $uri = ltrim($route->uri(), '/');
            $methods = $this->httpMethods($route);
            $middlewares = $route->gatherMiddleware();

            foreach ($methods as $method) {
                if (str_starts_with($uri, 'api/v2/admin/')) {
                    if (in_array("{$method} {$uri}", self::AUDITED_PUBLIC_ADMIN_ROUTES, true)) {
                        continue;
                    }
                    $checkedCount++;
                    $status = $this->json($method, $this->materializeUri($uri))->getStatusCode();
                    if (! in_array($status, [401, 403], true)) {
                        $failures[] = "[guest->admin] {$method} /{$uri} 返回 HTTP {$status}";
                    }
                } elseif (str_starts_with($uri, 'api/v2/client/')) {
                    if (in_array("{$method} {$uri}", self::AUDITED_PUBLIC_CLIENT_ROUTES, true)) {
                        continue;
                    }
                    $checkedCount++;
                    $status = $this->json($method, $this->materializeUri($uri))->getStatusCode();
                    if (! in_array($status, [401, 403], true)) {
                        $failures[] = "[guest->client] {$method} /{$uri} 返回 HTTP {$status}";
                    }
                } elseif (str_starts_with($uri, 'api/v2/open/')) {
                    $checkedCount++;
                    // 为每条 Open API 路由分配独立测试源 IP，避免单 IP 连续探测 70+ 路由触发 open-api 限流（429）干扰鉴权断言。
                    $openIp = '198.51.101.'.(($checkedCount % 200) + 1);
                    $status = $this->withServerVariables(['REMOTE_ADDR' => $openIp])
                        ->json($method, $this->materializeUri($uri))
                        ->getStatusCode();
                    if (! in_array($status, [401, 403], true)) {
                        $failures[] = "[guest->open] {$method} /{$uri} 返回 HTTP {$status}";
                    }
                } elseif (str_starts_with($uri, 'api/internal/')) {
                    $checkedCount++;
                    // 未配置 INTERNAL_SUBSYSTEM_SECRET 时必须 fail-closed（503）；
                    // 已配置密钥但缺少合法 HMAC 签名头时必须 401/403 拒绝。
                    config()->set('idc.internal_subsystem.secret', '');
                    $unconfiguredStatus = $this->json($method, $this->materializeUri($uri))->getStatusCode();
                    if (! in_array($unconfiguredStatus, [401, 403, 503], true)) {
                        $failures[] = "[guest->internal:unconfigured] {$method} /{$uri} 返回 HTTP {$unconfiguredStatus}";
                    }
                    config()->set('idc.internal_subsystem.secret', str_repeat('a', 32));
                    $unsignedStatus = $this->json($method, $this->materializeUri($uri))->getStatusCode();
                    if (! in_array($unsignedStatus, [401, 403], true)) {
                        $failures[] = "[guest->internal:unsigned] {$method} /{$uri} 返回 HTTP {$unsignedStatus}";
                    }
                } elseif (str_starts_with($uri, 'api/v2/zjmf/')
                    && ! in_array("{$method} {$uri}", self::AUDITED_PUBLIC_ZJMF_LOGIN_ROUTES, true)
                    && ! in_array("{$method} {$uri}", self::AUDITED_PUBLIC_ZJMF_CATALOG_ROUTES, true)) {
                    $checkedCount++;
                    // 为每条 ZJMF 路由分配独立测试源 IP，避免单 IP 连续探测 50+ 路由时触发限流干扰鉴权断言。
                    $zjmfIp = '198.51.100.'.(($checkedCount % 200) + 1);
                    $resp = $this->withServerVariables(['REMOTE_ADDR' => $zjmfIp])
                        ->json($method, $this->materializeUri($uri));
                    $businessStatus = $resp->json('status');
                    if ($resp->getStatusCode() !== 200 || $businessStatus !== 405) {
                        $failures[] = sprintf(
                            '[guest->zjmf] %s /%s 返回 HTTP %d / status=%s',
                            $method,
                            $uri,
                            $resp->getStatusCode(),
                            var_export($businessStatus, true)
                        );
                    }
                }
            }
        }

        $this->assertGreaterThan(400, $checkedCount, '全路由未认证矩阵至少应覆盖 400 条受保护端点');
        $this->assertSame([], $failures, "未认证请求未被拦截：\n".implode("\n", $failures));
    }

    public function test_client_user_cannot_access_any_protected_admin_route(): void
    {
        $client = $this->createMatrixClientUser();
        Sanctum::actingAs($client);

        $failures = [];
        $checkedCount = 0;

        /** @var LaravelRoute $route */
        foreach (Route::getRoutes() as $route) {
            $uri = ltrim($route->uri(), '/');
            if (! str_starts_with($uri, 'api/v2/admin/')) {
                continue;
            }

            foreach ($this->httpMethods($route) as $method) {
                if (in_array("{$method} {$uri}", self::AUDITED_PUBLIC_ADMIN_ROUTES, true)) {
                    continue;
                }
                $checkedCount++;
                $status = $this->json($method, $this->materializeUri($uri))->getStatusCode();
                if (! in_array($status, [401, 403], true)) {
                    $failures[] = "[client->admin] {$method} /{$uri} 返回 HTTP {$status}";
                }
            }
        }

        $this->assertGreaterThan(300, $checkedCount, '普通用户越权矩阵至少应覆盖 300 条管理端路由');
        $this->assertSame([], $failures, "普通客户端用户越权访问管理端未被拒绝：\n".implode("\n", $failures));
    }

    public function test_zero_permission_admin_cannot_access_permission_protected_admin_routes(): void
    {
        $admin = $this->createZeroPermissionAdmin();
        Sanctum::actingAs($admin);

        $failures = [];
        $checkedCount = 0;

        /** @var LaravelRoute $route */
        foreach (Route::getRoutes() as $route) {
            $uri = ltrim($route->uri(), '/');
            if (! str_starts_with($uri, 'api/v2/admin/')) {
                continue;
            }

            $middlewares = $route->gatherMiddleware();
            if (! $this->hasAnyMiddleware($middlewares, ['permission:', CheckPermission::class.':'])) {
                continue;
            }

            foreach ($this->httpMethods($route) as $method) {
                $checkedCount++;
                $status = $this->json($method, $this->materializeUri($uri))->getStatusCode();
                if ($status !== 403) {
                    $failures[] = "[zero-perm-admin] {$method} /{$uri} 返回 HTTP {$status}（期望 403）";
                }
            }
        }

        $this->assertGreaterThan(300, $checkedCount, '零权限管理员矩阵至少应覆盖 300 条受权限码约束的管理端路由');
        $this->assertSame([], $failures, "零权限管理员未被 CheckPermission 拦截：\n".implode("\n", $failures));
    }

    /**
     * @return list<string>
     */
    private function httpMethods(LaravelRoute $route): array
    {
        return array_values(array_filter(
            $route->methods(),
            static fn (string $method): bool => $method !== 'HEAD' && $method !== 'OPTIONS'
        ));
    }

    /**
     * @param  array<int, string>  $middlewares
     * @param  list<string>  $needles
     */
    private function hasAnyMiddleware(array $middlewares, array $needles): bool
    {
        foreach ($middlewares as $middleware) {
            $normalized = strtolower($middleware);
            foreach ($needles as $needle) {
                $target = strtolower($needle);
                if ($normalized === $target || str_starts_with($normalized, $target.':') || str_starts_with($normalized, $target)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function materializeUri(string $uri): string
    {
        $replaced = preg_replace('/\{[^}]+\}/', '999999', $uri);

        return '/'.ltrim((string) $replaced, '/');
    }

    private function createMatrixClientUser(): User
    {
        $suffix = Str::lower(Str::random(8));

        return User::query()->create([
            'username' => 'matrix_client_'.$suffix,
            'email' => "matrix_client_{$suffix}@example.test",
            'phone' => '139'.random_int(10000000, 99999999),
            'password' => Hash::make(Str::random(24)),
            'status' => 1,
            'balance' => '0.00',
        ]);
    }

    private function createZeroPermissionAdmin(): AdminUser
    {
        $suffix = Str::lower(Str::random(8));
        $role = Role::query()->create([
            'name' => 'matrix_zero_perm_'.$suffix,
            'display_name' => 'Zero Permission Matrix Role',
            'permissions' => [],
            'status' => 1,
        ]);

        return AdminUser::query()->create([
            'username' => 'matrix_admin_'.$suffix,
            'nickname' => 'Matrix Zero Admin',
            'password' => Hash::make(Str::random(24)),
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
    }
}
