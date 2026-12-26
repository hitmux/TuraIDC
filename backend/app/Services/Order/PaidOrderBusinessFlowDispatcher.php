<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Jobs\ProcessPaidOrderFulfillmentJob;
use App\Jobs\ProcessPaidOrderReferralRewardJob;
use App\Models\Invoice;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Predis\Client;

class PaidOrderBusinessFlowDispatcher
{
    private ?bool $databaseQueueReady = null;

    public function dispatchPaidInvoice(Invoice $invoice, ?string $traceId = null): void
    {
        $orderId = (int) ($invoice->order?->id ?? 0);

        if ($orderId <= 0) {
            return;
        }

        $shouldDispatchReferralReward = $this->shouldDispatchReferralReward($invoice);

        // 支付后履约（含 new / renew）统一异步入队到 provision 队列，避免上游开通/续费耗时阻塞支付回调与 HTTP 响应；
        // afterCommit() 保证仅在当前数据库事务提交后才对外可见，防止 worker 抢跑读到未提交订单状态。
        if ($this->shouldUseQueue()) {
            if ($shouldDispatchReferralReward) {
                ProcessPaidOrderReferralRewardJob::dispatch($orderId, $traceId)->afterCommit();
            }

            ProcessPaidOrderFulfillmentJob::dispatch($orderId)
                ->onQueue($this->provisionQueue())
                ->afterCommit();

            return;
        }

        $this->logFallbackDispatch($orderId);

        if (app()->runningInConsole()) {
            if ($shouldDispatchReferralReward) {
                ProcessPaidOrderReferralRewardJob::dispatchSync($orderId, $traceId);
            }

            ProcessPaidOrderFulfillmentJob::dispatchSync($orderId);

            return;
        }

        if ($shouldDispatchReferralReward) {
            ProcessPaidOrderReferralRewardJob::dispatchAfterResponse($orderId, $traceId);
        }

        ProcessPaidOrderFulfillmentJob::dispatchAfterResponse($orderId);
    }

    private function provisionQueue(): string
    {
        $configured = (string) config('queue.turaidc_provision_queues', 'provision');
        $queues = array_values(array_filter(array_map('trim', explode(',', $configured)), static fn (string $queue): bool => $queue !== ''));

        return $queues[0] ?? 'provision';
    }

    private function shouldDispatchReferralReward(Invoice $invoice): bool
    {
        return (string) ($invoice->order?->type ?? $invoice->type ?? '') === 'new';
    }

    private function shouldUseQueue(): bool
    {
        $driver = (string) config('queue.default', 'sync');

        if ($driver === '' || $driver === 'sync') {
            return false;
        }

        if ($driver === 'database') {
            return $this->databaseQueueIsReady();
        }

        if ($driver === 'redis') {
            return extension_loaded('redis') || class_exists(Client::class);
        }

        return true;
    }

    private function databaseQueueIsReady(): bool
    {
        if ($this->databaseQueueReady !== null) {
            return $this->databaseQueueReady;
        }

        $table = (string) config('queue.connections.database.table', 'jobs');

        try {
            $this->databaseQueueReady = $table !== '' && Schema::hasTable($table);
        } catch (\Throwable $exception) {
            Log::warning('[支付后业务流] 检查队列表失败，回退为 afterResponse', [
                'table' => $table,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            $this->databaseQueueReady = false;
        }

        return $this->databaseQueueReady;
    }

    private function logFallbackDispatch(int $orderId): void
    {
        Log::info('[支付后业务流] 队列未就绪，回退为 afterResponse/同步执行', [
            'order_id' => $orderId,
            'queue_driver' => (string) config('queue.default', 'sync'),
            'running_in_console' => app()->runningInConsole(),
        ]);
    }
}
