<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ApiResponseBuilder;
use App\Support\InternalHmacSigner;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 校验同仓 Go 子系统（turaidc-edge）发往 Laravel 控制面的内部环回请求。
 *
 * 三重防线：
 * 1. 来源 IP 白名单（默认仅本机回环 127.0.0.1 / ::1）；
 * 2. 空密钥 fail-closed（未配置 INTERNAL_SUBSYSTEM_SECRET 时一律 503 拒服）；
 * 3. HMAC-SHA256 签名 + 时间戳窗口（±60s）+ 短期 Nonce 防重放。
 */
final class VerifyInternalSubsystemSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        // 同时校验传输层 REMOTE_ADDR 与经 TrustProxies 解析后的 $request->ip()，
        // 防止 TRUSTED_PROXIES=* 时外部攻击者伪造 X-Forwarded-For: 127.0.0.1 绕过回环门禁。
        $rawRemoteAddr = $request->server('REMOTE_ADDR');
        $remoteAddr = is_string($rawRemoteAddr) ? trim($rawRemoteAddr) : '';
        $clientIp = trim((string) $request->ip());
        if (! $this->isAllowedIp($remoteAddr) || ! $this->isAllowedIp($clientIp)) {
            Log::warning('[InternalAPI] 拒绝非环回来源访问内部子系统接口', [
                'remote_addr' => $remoteAddr,
                'ip' => $clientIp,
                'path' => $request->path(),
            ]);

            return ApiResponseBuilder::error(40300, '禁止访问内部子系统接口', null, 403);
        }

        $secret = trim((string) config('idc.internal_subsystem.secret', ''));
        if ($secret === '') {
            Log::error('[InternalAPI] INTERNAL_SUBSYSTEM_SECRET 未配置，按 fail-closed 拒绝请求', [
                'path' => $request->path(),
            ]);

            return ApiResponseBuilder::error(50300, '内部子系统通信密钥未配置', null, 503);
        }

        $timestamp = (string) $request->header(InternalHmacSigner::HEADER_TIMESTAMP, '');
        $nonce = (string) $request->header(InternalHmacSigner::HEADER_NONCE, '');
        $signature = (string) $request->header(InternalHmacSigner::HEADER_SIGNATURE, '');
        $maxSkew = max(5, (int) config('idc.internal_subsystem.max_skew_seconds', InternalHmacSigner::DEFAULT_MAX_SKEW_SECONDS));

        $signer = new InternalHmacSigner($secret);
        $canonicalPath = '/'.ltrim($request->path(), '/');
        $rawBody = (string) $request->getContent();

        // 内部 HMAC 契约仅覆盖 Method + Path + Body，禁止附带未签名 query 参数绕过验证。
        if ($request->query->count() > 0) {
            Log::warning('[InternalAPI] 拒绝携带未签名查询参数的内部子系统请求', [
                'ip' => $clientIp,
                'path' => $canonicalPath,
            ]);

            return ApiResponseBuilder::error(40000, '内部子系统接口不接受查询参数', null, 400);
        }

        if (! $signer->verify($request->method(), $canonicalPath, $rawBody, $timestamp, $nonce, $signature, null, $maxSkew)) {
            Log::warning('[InternalAPI] 内部子系统请求签名校验失败', [
                'ip' => $clientIp,
                'path' => $canonicalPath,
            ]);

            return ApiResponseBuilder::error(40100, '内部子系统签名校验失败', null, 401);
        }

        $replayKey = 'internal_api_nonce:'.hash('sha256', trim($nonce));
        // 闭区间时间窗为 2 * maxSkew + 1 秒，额外增加 10 秒余量彻底封闭边界重放缝隙。
        $replayTtl = ($maxSkew * 2) + 10;
        if (! Cache::store('redis_volatile')->add($replayKey, '1', now()->addSeconds($replayTtl))) {
            Log::warning('[InternalAPI] 拦截到重放的内部子系统请求', [
                'ip' => $clientIp,
                'path' => $canonicalPath,
            ]);

            return ApiResponseBuilder::error(40100, '内部子系统请求已失效或重放', null, 401);
        }

        return $next($request);
    }

    private function isAllowedIp(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }

        $configured = config('idc.internal_subsystem.allowed_ips', ['127.0.0.1', '::1']);
        $allowedIps = is_array($configured)
            ? array_values(array_filter(array_map(static fn (mixed $item): string => trim((string) $item), $configured)))
            : ['127.0.0.1', '::1'];

        if ($allowedIps === []) {
            $allowedIps = ['127.0.0.1', '::1'];
        }

        return in_array($ip, $allowedIps, true);
    }
}
