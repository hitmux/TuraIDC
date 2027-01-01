<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\AdminUser;
use App\Support\ApiResponseBuilder;
use App\Support\IpAllowlistMatcher;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 管理端入口 IP 白名单守卫（应用层双保险）。
 *
 * 默认留空不限制，避免影响通用部署；在 .env 配置 SECURITY_ADMIN_ALLOWED_IPS 后，
 * 整个 api/v2/admin 路由组（含登录、会话探测与所有后台接口）仅放行命中白名单的
 * 来源 IP/CIDR，防止边缘/Nginx 规则漏配或路径绕过。
 */
final class EnforceAdminIpAllowlist
{
    public function handle(Request $request, Closure $next): Response
    {
        $denied = self::denyIfDisallowed($request);
        if ($denied !== null) {
            return $denied;
        }

        return $next($request);
    }

    public static function denyIfDisallowed(Request $request): ?Response
    {
        if (self::isAllowed($request)) {
            return null;
        }

        Log::warning('[admin-access] 管理端请求来源 IP 不在白名单内，已拦截', [
            'ip' => trim((string) $request->ip()),
            'method' => $request->method(),
            'path' => $request->path(),
        ]);

        return ApiResponseBuilder::error(40300, '当前来源 IP 无权访问管理后台', null, 403);
    }

    public static function isAllowed(Request $request): bool
    {
        $allowed = self::allowedIps();
        $enforce = (bool) config('security_access.admin_access.enforce_ip_allowlist', false);
        if ($allowed === []) {
            if ($enforce) {
                Log::error('[admin-access] SECURITY_ADMIN_IP_ALLOWLIST_ENFORCE 已开启但白名单为空，按 fail-closed 拒绝管理端访问');

                return false;
            }

            return true;
        }

        $ip = trim((string) $request->ip());

        return $ip !== '' && IpAllowlistMatcher::matchesAny($ip, $allowed);
    }

    public static function isAllowedAdminUsername(string $username): bool
    {
        $allowed = self::allowedUsernames();
        if ($allowed === []) {
            return true;
        }

        $normalized = mb_strtolower(trim($username));

        return $normalized !== '' && in_array($normalized, $allowed, true);
    }

    public static function denyIfDisallowedAdminUser(AdminUser $admin, Request $request): ?Response
    {
        if (self::isAllowedAdminUsername((string) $admin->username)) {
            return null;
        }

        Log::warning('[admin-access] 管理员账号不在允许白名单内，已拦截', [
            'admin_id' => (int) $admin->id,
            'username' => (string) $admin->username,
            'ip' => trim((string) $request->ip()),
            'method' => $request->method(),
            'path' => $request->path(),
        ]);

        return ApiResponseBuilder::error(40300, '当前管理员账号无权访问管理后台', null, 403);
    }

    /**
     * @return list<string>
     */
    private static function allowedUsernames(): array
    {
        $configured = config('security_access.admin_access.allowed_usernames', []);

        if (is_string($configured)) {
            $configured = preg_split('/[\s,]+/', $configured) ?: [];
        }

        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $item): string => mb_strtolower(trim((string) $item)),
            $configured
        ), static fn (string $item): bool => $item !== ''));
    }

    /**
     * @return list<string>
     */
    private static function allowedIps(): array
    {
        $configured = config('security_access.admin_access.allowed_ips', []);

        if (is_string($configured)) {
            $configured = preg_split('/[\s,]+/', $configured) ?: [];
        }

        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $item): string => trim((string) $item),
            $configured
        ), static fn (string $item): bool => $item !== ''));
    }
}
