<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\AdminUser;
use App\Services\Auth\AuthPageTurnstileGateService;
use App\Support\ApiResponseBuilder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        // 插件路由通过 ensure.admin 挂载时可能不经过 v2-admin.php 组中间件，在此兜底同一白名单。
        $denied = EnforceAdminIpAllowlist::denyIfDisallowed($request);
        if ($denied !== null) {
            return $denied;
        }

        $user = $request->user();

        if (! $user) {
            return ApiResponseBuilder::error(40100, '未认证');
        }

        if (! $user instanceof AdminUser) {
            return ApiResponseBuilder::error(40300, '仅允许管理员访问');
        }

        if ((int) $user->status !== 1) {
            return ApiResponseBuilder::error(40300, '管理员账号已被禁用');
        }

        $disallowedAdmin = EnforceAdminIpAllowlist::denyIfDisallowedAdminUser($user, $request);
        if ($disallowedAdmin !== null) {
            return $disallowedAdmin;
        }

        $turnstileDenied = app(AuthPageTurnstileGateService::class)
            ->denyIfRequired($request, AuthPageTurnstileGateService::SCOPE_ADMIN);
        if ($turnstileDenied !== null) {
            return $turnstileDenied;
        }

        return $next($request);
    }
}
