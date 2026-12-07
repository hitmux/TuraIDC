<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\ZjmfFinance\Lib;

use App\Services\Automation\Contracts\ScheduleHook;
use App\Services\Automation\Heartbeat\UpstreamSyncResult;
use App\Services\Automation\ServiceStatusSyncService;
use App\Services\ProductCatalog\ProductCatalogService;
use App\Services\Upstream\ProviderKey;
use Illuminate\Support\Facades\Log;

final class ZjmfInventoryAndServiceSyncHook implements ScheduleHook
{
    public function __construct(
        private readonly ProductCatalogService $productCatalogService,
        private readonly ServiceStatusSyncService $serviceStatusSyncService,
    ) {}

    public function handle(string $hook, array $context = []): array
    {
        $previous = $context['retry_summary'] ?? null;
        $productIds = UpstreamSyncResult::retryIds($previous === null || ($previous['failed_listeners'] ?? 0) > 0
            ? null : ($previous['products'] ?? []));
        $products = $productIds === [] ? [] : $this->productCatalogService->syncUpstreamProductStocks(
            ProviderKey::ZJMF_FINANCE_API,
            onlyProductIds: $productIds,
            requireKnownStocks: true,
        );

        // 保留管理员一键复核能力，心跳库存和实例状态由各自的频率驱动。
        $services = [];
        if (in_array($context['source'] ?? null, ['manual_trigger', 'manual_retry', 'manual_retry_redispatch'], true)) {
            $serviceIds = UpstreamSyncResult::retryIds($previous === null || ($previous['failed_listeners'] ?? 0) > 0
                ? null : ($previous['services'] ?? []));
            if ($serviceIds !== []) {
                $services = $this->serviceStatusSyncService->handleProvider(ProviderKey::ZJMF_FINANCE_API, onlyServiceIds: $serviceIds);
            }
        }

        $summary = [
            'products' => $products,
            'services' => $services,
        ];

        Log::info('[定时任务] ZJMF 财务库存与服务同步执行完成', array_merge($summary, [
            'hook' => $hook,
            'source' => $context['source'] ?? null,
        ]));

        return $summary;
    }
}
