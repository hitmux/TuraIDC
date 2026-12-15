<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\AdminUser;
use App\Support\ApiResponseBuilder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        // 插件路由通过 ensure.admin 挂载时可能不经过 v2-admin.php 组中间件，在此兜底同一白名单。
        if (! EnforceAdminIpAllowlist::isAllowed($request)) {
            Log::warning('[admin-access] 管理端请求来源 IP 不在白名单内，已拦截', [
                'ip' => trim((string) $request->ip()),
                'method' => $request->method(),
                'path' => $request->path(),
            ]);

            return ApiResponseBuilder::error(40300, '当前来源 IP 无权访问管理后台', null, 403);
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

        return $next($request);
    }
}
