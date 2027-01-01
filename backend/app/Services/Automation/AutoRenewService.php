<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Constants\ServiceStatus;
use App\Exceptions\InsufficientBalanceException;
use App\Models\AutomationLog;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Services\Finance\PaymentService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\System\SettingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class AutoRenewService
{
    public function __construct(
        private ServiceRenewService $serviceRenewService,
        private PaymentService $paymentService,
    ) {}

    public static function graceWindowStart(?array $automationConfig = null): Carbon
    {
        $config = $automationConfig ?? app(SettingService::class)->getAutomationConfig();
        $graceDays = max(1, (int) ($config['expire_terminate_after_days'] ?? 1))
            + max(0, (int) ($config['expire_suspend_after_days'] ?? 0));

        return now()->subDays($graceDays)->startOfDay();
    }

    public function handle(): array
    {
        $aheadDays = (int) config('idc.auto_renew_days_before', 3);
        $automationConfig = app(SettingService::class)->getAutomationConfig();
        // 滚动窗口覆盖：
        // 1) [今天, aheadDays 天后] 内待续费的 ACTIVE / EXPIRED 服务；
        // 2) 刚因过期被自动暂停（SUSPENDED + expired）且仍在宽限终止窗口内的服务，
        //    避免生命周期维护任务先一步暂停导致自动续费直接错过窗口。
        $windowStart = now()->startOfDay()->toDateTimeString();
        $graceWindowStart = self::graceWindowStart($automationConfig)->toDateTimeString();
        $windowEnd = now()->addDays($aheadDays)->endOfDay()->toDateTimeString();

        $summary = [
            'matched' => 0,
            'paid' => 0,
            'pending' => 0,
            'failed' => 0,
            'skipped' => 0,
            'recovered' => 0,
            'blocked' => 0,
        ];

        Service::query()
            ->withoutPendingLifecycleReview()
            ->with(['user', 'product.supplier', 'order'])
            ->where('auto_renew', 1)
            ->whereNotNull('expires_at')
            ->where(function ($query) use ($windowStart, $graceWindowStart, $windowEnd): void {
                $query->where(function ($activeQuery) use ($windowStart, $windowEnd): void {
                    $activeQuery->whereIn('status', [ServiceStatus::ACTIVE, ServiceStatus::EXPIRED])
                        ->whereBetween('expires_at', [$windowStart, $windowEnd]);
                })->orWhere(function ($graceQuery) use ($graceWindowStart, $windowEnd): void {
                    $graceQuery->where('status', ServiceStatus::SUSPENDED)
                        ->where('suspended_reason', Service::SUSPENDED_REASON_EXPIRED)
                        ->whereBetween('expires_at', [$graceWindowStart, $windowEnd]);
                });
            })
            ->orderBy('id')
            ->chunkById(100, function ($services) use (&$summary, $aheadDays) {
                foreach ($services as $service) {
                    $summary['matched']++;

                    $expiresAt = $service->expires_at instanceof Carbon
                        ? $service->expires_at
                        : Carbon::parse($service->expires_at);

                    $ruleKey = 'expiry:'.$expiresAt->format('Y-m-d').':auto_renew:'.$aheadDays;
                    $lock = Cache::lock("lock:auto-renew:service:{$service->id}", 300);

                    $processed = $lock->get(function () use ($service, &$summary, $ruleKey, $expiresAt) {
                        // Re-read the account while holding the per-service lock. Disabled or
                        // deleted users must never reach preview/order/payment, and must not
                        // consume the idempotency slot so re-enabling can retry this window.
                        $freshUser = User::query()->find((int) $service->user_id);
                        if (! $freshUser || (int) $freshUser->status !== 1) {
                            AutomationLog::forgetUnexecutedRecord('auto_renew', 'charge', 'service', (int) $service->id, $ruleKey);
                            $summary['blocked']++;

                            return true;
                        }
                        $user = $freshUser;
                        $service->setRelation('user', $user);

                        if (! $service->product) {
                            $summary['skipped']++;

                            return true;
                        }

                        // 在锁内且前置守卫通过后再写幂等占位，避免抢锁失败或提前跳过时永久留下未执行的占位记录。
                        if (! AutomationLog::recordOnce(
                            'auto_renew', 'charge', 'service', (int) $service->id, $ruleKey
                        )) {
                            $summary['skipped']++;

                            return true;
                        }

                        try {
                            $traceId = 'auto_renew:service:'.$service->id.':'.now()->format('YmdHi');
                            $autoRenewContext = [
                                'auto_renew' => true,
                                'source' => 'auto_renew',
                                'operator' => 'auto_renew',
                                'actor_type' => 'system',
                                'actor_name' => '自动续费',
                                'trace_id' => $traceId,
                            ];
                            $preview = $this->serviceRenewService->previewForUser(
                                $user,
                                (int) $service->id,
                                (string) $service->billing_cycle,
                                0
                            );
                            $resolvedCycle = (string) ($preview['default_cycle'] ?? $service->billing_cycle);
                            $selectedCycle = collect($preview['cycles'] ?? [])->firstWhere('billing_cycle', $resolvedCycle);
                            $payableAmount = max((float) ($selectedCycle['amount'] ?? $preview['renew_price'] ?? 0), 0);
                            $user->refresh();

                            // 已有用户支付过且未履约完成的续费账单：等待既有账单履约，跳过本次扣款避免重复建单
                            $reusedPaidOrder = $this->serviceRenewService->findPaidUnfulfilledRenewOrder(
                                $user,
                                $service,
                                $resolvedCycle
                            );
                            if ($reusedPaidOrder instanceof Order) {
                                AutomationLog::markExecuted(
                                    'auto_renew',
                                    'charge',
                                    'service',
                                    (int) $service->id,
                                    $ruleKey,
                                    [
                                        'amount' => (float) ($reusedPaidOrder->invoice->amount ?? $payableAmount),
                                        'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                                        'reused_order_id' => (int) $reusedPaidOrder->id,
                                    ]
                                );
                                $summary['paid']++;

                                return true;
                            }

                            if ($payableAmount <= 0) {
                                $summary['pending']++;
                                AutomationLog::forgetRecord('auto_renew', 'charge', 'service', (int) $service->id, $ruleKey);

                                return true;
                            }

                            $order = $this->serviceRenewService->createRenewOrderForUser(
                                $user,
                                (int) $service->id,
                                $resolvedCycle,
                                0,
                                $autoRenewContext,
                                requireBalanceForNewOrder: true,
                            );

                            $freshOrder = $order->fresh(['invoice.product.supplier', 'invoice.service', 'invoice.order']) ?? $order;
                            $invoice = $freshOrder->invoice instanceof Invoice
                                ? $freshOrder->invoice
                                : $order->invoice;
                            $paidInvoice = $invoice instanceof Invoice
                                ? $this->paymentService->payAutoRenewByBalance(
                                    $invoice,
                                    $user,
                                    (int) $service->id,
                                    $expiresAt,
                                    $autoRenewContext,
                                )
                                : null;
                            if ($paidInvoice === null) {
                                $summary['skipped']++;
                                // 未真正生成可支付账单或扣款未获授权时释放占位，允许后续调度重试
                                AutomationLog::forgetRecord('auto_renew', 'charge', 'service', (int) $service->id, $ruleKey);

                                return true;
                            }
                            AutomationLog::markExecuted(
                                'auto_renew',
                                'charge',
                                'service',
                                (int) $service->id,
                                $ruleKey,
                                [
                                    'amount' => (float) $paidInvoice->amount,
                                    'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                                ]
                            );
                            $summary['paid']++;

                            return true;
                        } catch (InsufficientBalanceException) {
                            $summary['pending']++;
                            AutomationLog::forgetRecord('auto_renew', 'charge', 'service', (int) $service->id, $ruleKey);

                            return true;
                        } catch (\Throwable $exception) {
                            $summary['failed']++;
                            AutomationLog::forgetRecord('auto_renew', 'charge', 'service', (int) $service->id, $ruleKey);

                            Log::error('[自动续费] 执行失败', [
                                'service_id' => $service->id,
                                'user_id' => $service->user_id,
                                'message' => $exception->getMessage(),
                                'exception' => $exception::class,
                            ]);

                            return true;
                        }
                    });

                    if (! $processed) {
                        $summary['skipped']++;
                    }
                }
            });

        return $summary;
    }
}
