<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\ServiceStatus;
use App\Http\Resources\Finance\FinanceLedgerResource;
use App\Models\Service;
use App\Models\User;
use App\Services\Provisioning\ServiceRenewService;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;

class ClientFinanceQueryService
{
    private const SUMMARY_CACHE_TTL_SECONDS = 120; // 2分钟：余额统计需要一定实时性

    private const RECHARGE_SUMMARY_CACHE_TTL_SECONDS = 60;

    private const RECHARGE_RENEW_WINDOW_DAYS = 7;

    public function __construct(
        private readonly FinanceLedgerQueryService $financeLedgerQueryService,
        private readonly ?ServiceRenewService $serviceRenewService = null,
    ) {}

    public function paginateBalanceLogs(User $user, array $filters, int $perPage): array
    {
        $ledgerPaginator = $this->financeLedgerQueryService->paginatorForUser($user, $this->normalizeLedgerFilters($filters), $perPage);
        $items = $ledgerPaginator->items();
        $resolved = FinanceLedgerResource::collection($items)->resolve();

        // 余额变动列表保留账户流水原始 event_type，仅标签做归一化展示。
        foreach ($resolved as $index => &$row) {
            $rawEventType = trim((string) ($items[$index]->event_type ?? ''));
            if ($rawEventType !== '') {
                $row['event_type'] = $rawEventType;
            }
        }
        unset($row);

        return [
            'list' => $resolved,
            'total' => $ledgerPaginator->total(),
            'page' => $ledgerPaginator->currentPage(),
            'page_size' => $ledgerPaginator->perPage(),
        ];
    }

    public function balanceLogSummary(User $user, array $filters): array
    {
        $cacheKey = 'client_finance:balance_summary:'.$user->id.':'.$this->cacheFingerprint($filters);

        return Cache::remember($cacheKey, now()->addSeconds(self::SUMMARY_CACHE_TTL_SECONDS), function () use ($user, $filters) {
            return $this->financeLedgerQueryService->summaryForClient($user, $this->normalizeLedgerFilters($filters));
        });
    }

    /**
     * 聚合返回客户端充值页所需的 7 天内待续费服务数量与预估续费总额，
     * 替代前端分页拉取全部服务再逐个调用 renewals 试算造成的 N+1 请求风暴。
     *
     * @return array{
     *     cash_balance: string,
     *     renew_needed_7_days: string,
     *     renew_needed_count: int,
     *     window_days: int,
     *     currency: string
     * }
     */
    public function rechargeSummary(User $user): array
    {
        $cacheKey = 'client_finance:recharge_summary:'.(int) $user->id;
        $cached = Cache::remember(
            $cacheKey,
            now()->addSeconds(self::RECHARGE_SUMMARY_CACHE_TTL_SECONDS),
            function () use ($user): array {
                $now = now();
                $deadline = $now->copy()->addDays(self::RECHARGE_RENEW_WINDOW_DAYS);

                $services = Service::query()
                    ->with([
                        'product',
                        'product.supplier',
                        'order',
                        'invoice',
                    ])
                    ->where('user_id', (int) $user->id)
                    ->where('status', ServiceStatus::ACTIVE)
                    ->whereNotNull('expires_at')
                    ->whereBetween('expires_at', [$now, $deadline])
                    ->orderBy('expires_at')
                    ->get();

                $renewService = $this->serviceRenewService ?? app(ServiceRenewService::class);
                $totalAmount = 0.0;

                foreach ($services as $service) {
                    try {
                        $price = $renewService->estimateCurrentCycleRenewPrice($user, $service);
                        if (is_finite($price) && $price > 0) {
                            $totalAmount = Money::add($totalAmount, $price);
                        }
                    } catch (\Throwable) {
                        // 单个异常服务不影响整体汇总，口径与前端 resolvePreviewRenewAmount 降级为 0 一致
                    }
                }

                return [
                    'renew_needed_7_days' => number_format($totalAmount, 2, '.', ''),
                    'renew_needed_count' => $services->count(),
                ];
            }
        );

        return [
            'cash_balance' => number_format((float) ($user->balance ?? 0), 2, '.', ''),
            'renew_needed_7_days' => (string) ($cached['renew_needed_7_days']),
            'renew_needed_count' => (int) ($cached['renew_needed_count']),
            'window_days' => self::RECHARGE_RENEW_WINDOW_DAYS,
            'currency' => 'CNY',
        ];
    }

    private function cacheFingerprint(array $filters): string
    {
        return md5((string) json_encode($filters, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function normalizeLedgerFilters(array $filters): array
    {
        $eventType = trim((string) ($filters['event_type'] ?? ''));
        $tab = trim((string) ($filters['tab'] ?? ''));
        $normalizedTab = match ($tab) {
            'all' => null,
            'invoices', 'balance', 'recharge', 'adjustment' => $tab,
            default => null,
        };

        return array_filter([
            'tab' => $normalizedTab ?? match ($eventType) {
                'recharge' => 'recharge',
                'consume', 'refund' => 'invoices',
                'adjust', 'admin_deduct' => 'adjustment',
                default => null,
            },
            'event_type' => match ($eventType) {
                'consume' => 'invoice_payment',
                'refund' => 'invoice_refund',
                'adjust' => 'system_adjustment',
                'admin_deduct' => 'manual_deduction',
                default => $eventType !== '' ? $eventType : null,
            },
            'start_date' => $filters['start_date'] ?? null,
            'end_date' => $filters['end_date'] ?? null,
        ], static fn ($value) => $value !== null && $value !== '');
    }
}
