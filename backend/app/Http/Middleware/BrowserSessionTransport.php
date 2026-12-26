<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Auth\BrowserSessionService;
use App\Support\ApiResponseBuilder;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BrowserSessionTransport
{
    public function __construct(private readonly BrowserSessionService $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $role = $this->sessions->role($request);
        if (! $this->sessions->isBrowser($request) || $role === null) {
            return $next($request);
        }
        if (! $this->sessions->trustedOrigin($request)) {
            return ApiResponseBuilder::error(40300, '浏览器会话来源不受信任', null, 403);
        }

        $explicitAuthorization = $request->headers->has('Authorization');
        $request->attributes->set('browser_session_explicit_authorization', $explicitAuthorization);

        $requestPath = $request->path();
        // 匿名凭据入口不得因为浏览器残留过期 Cookie 而被 419 拦截，也不注入 Cookie 身份。
        $anonymousEntryPaths = $role === 'admin'
            ? [
                'api/v2/admin/login',
                'api/v2/admin/login/2fa',
                'api/v2/admin/auth/passkey/login/options',
                'api/v2/admin/auth/passkey/login',
            ]
            : [
                'api/v2/client/login',
                'api/v2/client/login/2fa',
                'api/v2/client/register',
                'api/v2/client/auth/login-by-code',
                'api/v2/client/auth/reset-password',
                'api/v2/client/auth/login-as/exchange',
                'api/v2/client/auth/2fa/recover/email',
                'api/v2/client/auth/2fa/recover/email/verify',
                'api/v2/client/auth/2fa/recover/phone',
                'api/v2/client/auth/2fa/recover/phone/verify',
                'api/v2/client/auth/social/oauth/exchange',
            ];
        // 发码与 OAuth start 入口同时服务匿名场景与登录态场景（绑定社交账号/验证已绑定手机或邮箱）：
        // 仅当 CSRF 令牌有效时才注入 Cookie 身份；残留坏 Cookie 且无合法 CSRF 时降级为匿名请求而非 419。
        $optionalAuthPaths = $role === 'client'
            ? ['api/v2/client/auth/phone-code', 'api/v2/client/auth/email-code']
            : [];
        $isSocialAnonymousEntry = $role === 'client'
            && preg_match('#^api/v2/client/auth/social/[^/]+/(?:redirect|callback)$#', $requestPath) === 1;
        $isOAuthStartOptionalAuth = $role === 'client'
            && preg_match('#^api/v2/client/auth/social/oauth/[^/]+/start$#', $requestPath) === 1;
        $isAnonymousEntry = in_array($requestPath, $anonymousEntryPaths, true) || $isSocialAnonymousEntry;
        $isOptionalAuth = in_array($requestPath, $optionalAuthPaths, true) || $isOAuthStartOptionalAuth;

        if (! $explicitAuthorization && ! $isAnonymousEntry) {
            $token = $this->sessions->token($request, $role);
            if ($token !== null) {
                $csrfValid = $request->isMethodSafe()
                    || hash_equals($this->sessions->csrfToken($role, $token), (string) $request->header('X-CSRF-TOKEN', ''));

                if ($isOptionalAuth) {
                    if ($csrfValid) {
                        $request->headers->set('Authorization', 'Bearer '.$token);
                    }
                } else {
                    if (! $csrfValid) {
                        return ApiResponseBuilder::error(41900, '会话校验失败，请刷新页面后重试', null, 419);
                    }
                    // 后续仍由 auth:sanctum 校验有效期、撤销、idle 与主体；不能自设 user。
                    $request->headers->set('Authorization', 'Bearer '.$token);
                }
            }
        }

        $response = $next($request);
        $loginPaths = $role === 'admin' ? ['api/v2/admin/login'] : [
            'api/v2/client/login', 'api/v2/client/register', 'api/v2/client/auth/login-by-code',
            'api/v2/client/auth/login-as/exchange',
        ];
        $isSocialCallbackLogin = $role === 'client'
            && preg_match('#^api/v2/client/auth/social/[^/]+/callback$#', $requestPath) === 1;
        if ($response instanceof JsonResponse && (in_array($requestPath, $loginPaths, true) || $isSocialCallbackLogin)) {
            $payload = $response->getData(true);
            $tokenField = $isSocialCallbackLogin ? 'login_token' : 'token';
            $token = $payload['data'][$tokenField] ?? null;
            if (($payload['code'] ?? null) === 0 && is_string($token) && $token !== '') {
                if ($isSocialCallbackLogin) {
                    $payload['data']['login_token'] = null;
                } else {
                    unset($payload['data']['token']);
                }
                $payload['data']['browser_session'] = ['authenticated' => true, 'csrf_token' => $this->sessions->csrfToken($role, $token)];
                $response->setData($payload);
                $response->headers->setCookie($this->sessions->cookie($request, $role, $token));
                $response->headers->set('Cache-Control', 'no-store, private');
            }
        }
        if ($request->is('api/v2/'.$role.'/auth/logout') && $response instanceof JsonResponse
            && ($response->getData(true)['code'] ?? null) === 0) {
            $response->headers->setCookie($this->sessions->cookie($request, $role, null));
        }
        // 非显式 Authorization 且走 Cookie 会话返回 401 时，清除失效的 HttpOnly Cookie。
        if (! $explicitAuthorization
            && ! $isAnonymousEntry
            && $response->getStatusCode() === 401
            && $request->cookies->has($this->sessions->cookieName($role))) {
            $response->headers->setCookie($this->sessions->cookie($request, $role, null));
        }

        return $response;
    }
}
