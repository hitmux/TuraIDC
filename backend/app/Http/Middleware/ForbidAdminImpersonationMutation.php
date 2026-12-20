<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ApiResponseBuilder;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class ForbidAdminImpersonationMutation
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return $next($request);
        }

        if (self::isImpersonation($token)) {
            return ApiResponseBuilder::error(40300, '代登录会话禁止执行敏感账户变更', null, 403);
        }

        if ($token->exists && ! $token->can('account:security')) {
            return ApiResponseBuilder::error(40300, '当前凭据无权修改安全设置', null, 403);
        }

        return $next($request);
    }

    public static function isImpersonation(mixed $token): bool
    {
        if (! $token instanceof PersonalAccessToken) {
            return false;
        }

        $name = (string) $token->name;

        return $name === 'admin-login-as'
            || str_starts_with($name, 'admin-login-as:')
            || ($token->can('client:impersonated') && ! $token->can('*'));
    }
}
