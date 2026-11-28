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
        if (! $explicitAuthorization) {
            $token = $this->sessions->token($request, $role);
            if ($token !== null) {
                if (! $request->isMethodSafe()
                    && ! hash_equals($this->sessions->csrfToken($role, $token), (string) $request->header('X-CSRF-TOKEN', ''))) {
                    return ApiResponseBuilder::error(41900, '会话校验失败，请刷新页面后重试', null, 419);
                }
                // 后续仍由 auth:sanctum 校验有效期、撤销、idle 与主体；不能自设 user。
                $request->headers->set('Authorization', 'Bearer '.$token);
            }
        }

        $response = $next($request);
        $loginPaths = $role === 'admin' ? ['api/v2/admin/login'] : [
            'api/v2/client/login', 'api/v2/client/register', 'api/v2/client/auth/login-by-code',
            'api/v2/client/auth/login-as/exchange',
        ];
        if ($response instanceof JsonResponse && in_array($request->path(), $loginPaths, true)) {
            $payload = $response->getData(true);
            $token = $payload['data']['token'] ?? null;
            if (($payload['code'] ?? null) === 0 && is_string($token) && $token !== '') {
                unset($payload['data']['token']);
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

        return $response;
    }
}
