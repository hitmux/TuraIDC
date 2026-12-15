<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\ZjmfFinance\Lib;

use App\Services\Automation\Heartbeat\Contracts\UpstreamInventoryAndServiceSyncTask;
use App\Services\Automation\Heartbeat\Data\TaskContext;
use App\Services\Automation\Heartbeat\ScheduleRule;
use App\Services\Automation\Heartbeat\ScheduleTaskRunRepository;
use App\Services\Automation\Heartbeat\UpstreamSyncResult;
use App\Services\Automation\ScheduleHookService;
use App\Services\Upstream\ProviderKey;
use App\Support\SensitiveDataSanitizer;

final class ZjmfInventoryAndServiceSyncTask implements UpstreamInventoryAndServiceSyncTask
{
    public const string SYNC_PROVIDER_KEY = ProviderKey::ZJMF_FINANCE_API;

    public const KEY = 'sync-zjmf-finance-inventory-and-services';

    public const HOOK = 'plugins.zjmf_finance.inventory_service_sync';

    public function __construct(
        private readonly ScheduleHookService $hookService,
        private readonly ScheduleTaskRunRepository $taskRuns,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return '智简魔方财务库存与服务同步';
    }

    public function description(): string
    {
        return '由智简魔方财务插件每 15 分钟刷新并发布商品库存；手动触发时同时复核已购买服务。';
    }

    public function category(): string
    {
        return '供应商接口';
    }

    public function triggers(): array
    {
        return [ScheduleRule::everyTicks(1)];
    }

    public function handle(TaskContext $context): array
    {
        $results = $this->hookService->run(self::HOOK, array_replace($context->toLogContext(), [
            'hook' => self::HOOK,
            'provider_key' => self::SYNC_PROVIDER_KEY,
            'retry_summary' => $this->taskRuns->retrySummary($context->taskRunId),
        ]));

        $summary = array_replace($this->summarizeResults($results), [
            'hook' => self::HOOK,
        ]);
        if ($results === []) {
            $summary['failed_listeners'] = 1;
            $summary['listener_errors'] = ['库存同步 Hook 未注册'];
        }

        return UpstreamSyncResult::complete(
            $summary,
            (int) ($summary['products']['synced_products'] ?? 0) + (int) ($summary['services']['synced'] ?? 0),
            $summary['failed_listeners'] + (int) ($summary['products']['failed_products'] ?? 0) + (int) ($summary['services']['failed'] ?? 0),
        );
    }

    public function queue(): string
    {
        return (string) config('queue.turaidc_schedule_fast_queue', 'automation-fast');
    }

    public function timeout(): int
    {
        return 1200;
    }

    public function lockTtlSeconds(): int
    {
        return 1800;
    }

    public function manualTriggerable(): bool
    {
        return true;
    }

    private function summarizeResults(array $results): array
    {
        $summary = [
            'listeners' => count($results),
            'failed_listeners' => 0,
            'listener_errors' => [],
            'products' => [],
            'services' => [],
        ];

        foreach ($results as $result) {
            if (($result['status'] ?? null) === 'failed') {
                $summary['failed_listeners']++;
                $summary['listener_errors'][] = mb_substr(SensitiveDataSanitizer::sanitizeText((string) ($result['message'] ?? '')), 0, 500);

                continue;
            }

            $payload = is_array($result['result'] ?? null) ? $result['result'] : [];
            if (is_array($payload['products'] ?? null)) {
                $summary['products'] = $this->mergeNumericSummary($summary['products'], $payload['products']);
            }
            if (is_array($payload['services'] ?? null)) {
                $summary['services'] = $this->mergeNumericSummary($summary['services'], $payload['services']);
            }
        }

        return $summary;
    }

    private function mergeNumericSummary(array $left, array $right): array
    {
        foreach ($right as $key => $value) {
            if ($key === 'failures' && is_array($value)) {
                $left[$key] = array_replace($left[$key] ?? [], $value);

                continue;
            }

            if (is_numeric($value)) {
                $left[$key] = (int) ($left[$key] ?? 0) + (int) $value;

                continue;
            }

            if (! array_key_exists($key, $left)) {
                $left[$key] = $value;
            }
        }

        return $left;
    }
}
