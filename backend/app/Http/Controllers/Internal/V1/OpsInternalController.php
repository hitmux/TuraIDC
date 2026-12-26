<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal\V1;

use App\Http\Controllers\Controller;
use App\Services\Security\IpBlockService;
use App\Support\ApiResponseBuilder;
use Illuminate\Http\JsonResponse;

/**
 * 供同仓 Go `turaidc-edge ops-agent` 调用的内部运维控制面端点（薄控制器）。
 *
 * 将原先每 5 分钟 cron 派生 PHP CLI 执行的 `security:ip-ban flush-hits`
 * 收敛为常驻 Go 守护进程经本地环回 HMAC 签名触发，消除频繁 CLI 冷启动开销。
 */
final class OpsInternalController extends Controller
{
    public function __construct(
        private readonly IpBlockService $ipBlocks,
    ) {}

    public function flushIpBanHits(): JsonResponse
    {
        $updated = $this->ipBlocks->flushHitCounts();

        return ApiResponseBuilder::success([
            'updated' => $updated,
        ], '已刷回 IP 拦截命中记录');
    }
}
