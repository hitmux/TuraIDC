<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Security\IpBlockService;
use App\Support\ApiResponseBuilder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 高性能危险 IP 前置拦截中间件。
 *
 * 挂载于 api 组 WebApplicationFirewall 之前：
 * - 热路径仅查询 OPcache 静态威胁库 + redis_volatile，零 SQL；
 * - 命中危险 IP 时在触及 WAF 正则扫描、会话与业务逻辑之前直接拒绝（业务码 40309）；
 * - 支持 observe_only 灰度观察模式与管理员防自锁白名单。
 */
class BlockDangerousIps
{
    public function __construct(
        private readonly IpBlockService $ipBlocks,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('security_access.ip_block.enabled', true)) {
            return $next($request);
        }

        if ($this->isExcepted($request)) {
            return $next($request);
        }

        $ip = (string) $request->ip();
        $hit = $this->ipBlocks->inspect($ip);

        if ($hit === null) {
            return $next($request);
        }

        if ((bool) config('security_access.ip_block.log_hits', true)) {
            Log::warning('危险 IP 拦截命中', [
                'ip' => $ip,
                'source' => $hit['source'],
                'target' => $hit['target'],
                'reason' => $hit['reason'],
                'method' => $request->method(),
                'path' => $request->getPathInfo(),
                'observe_only' => (bool) config('security_access.ip_block.observe_only', false),
            ]);
        }

        if ((bool) config('security_access.ip_block.observe_only', false)) {
            return $next($request);
        }

        return ApiResponseBuilder::error(
            IpBlockService::BLOCKED_ERROR_CODE,
            '当前 IP 已被安全策略限制访问，如有疑问请联系管理员',
            null,
            403
        );
    }

    private function isExcepted(Request $request): bool
    {
        $patterns = (array) config('security_access.ip_block.except', []);

        return $patterns !== [] && $request->is(...$patterns);
    }
}
