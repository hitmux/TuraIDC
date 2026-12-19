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

        $tokenName = (string) ($token->name ?? '');
        $isImpersonationToken = $tokenName === 'admin-login-as'
            || str_starts_with($tokenName, 'admin-login-as:')
            || ($token->can('client:impersonated') && ! $token->can('*'));
        $isPersistedScopedToken = $token->exists && ! $token->can('account:security');

        if ($isImpersonationToken || $isPersistedScopedToken) {
            return ApiResponseBuilder::error(40300, '代登录会话禁止执行敏感账户变更', null, 403);
        }

        return $next($request);
    }
}
