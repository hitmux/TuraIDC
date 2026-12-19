<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Jobs\SendServiceDeliveryEmailJob;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\User;
use App\Services\Mail\MailDeliveryClassifier;
use App\Services\Mail\MailRecipient;
use App\Services\System\NotificationService;
use App\Services\System\NotificationTemplateService;
use App\Support\SecretLogData;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ServiceDeliveryNotification
{
    public const SNAPSHOT_KEY = 'service_delivery_email';

    public function __construct(private readonly NotificationService $notificationService) {}

    /**
     * 随已验证的业务终态写入同一账单。历史已完成记录不会补发通知。
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function stage(Invoice $invoice, Service $service, string $event, array $snapshot): array
    {
        if (array_key_exists(self::SNAPSHOT_KEY, $snapshot)
            || $invoice->requiresPaymentReconciliation()
            || (int) $invoice->status !== InvoiceStatus::PAID
            || (int) $invoice->user_id !== (int) $service->user_id) {
            return $snapshot;
        }

        $invoiceId = (int) $invoice->id;
        DB::afterCommit(fn () => $this->dispatch($invoiceId));
        $expiresAtRaw = trim((string) ($service->expires_at ?? ''));
        $expiresAt = $expiresAtRaw !== '' ? Carbon::parse($expiresAtRaw)->format('Y-m-d H:i:s') : null;
        $snapshot[self::SNAPSHOT_KEY] = [
            'event' => $event,
            'service_id' => (int) $service->id,
            'expires_at' => $expiresAt,
            'status' => 'pending',
        ];

        return $snapshot;
    }

    public function recoverPending(): int
    {
        $this->reconcileAttempts();

        $invoiceIds = Invoice::query()
            ->where('status', InvoiceStatus::PAID)
            ->where('config_snapshot->'.self::SNAPSHOT_KEY.'->status', 'pending')
            ->orderBy('id')->limit(100)->pluck('id');

        foreach ($invoiceIds as $invoiceId) {
            $this->dispatch((int) $invoiceId);
        }

        return $invoiceIds->count();
    }

    private function reconcileAttempts(): void
    {
        $key = 'config_snapshot->'.self::SNAPSHOT_KEY;
        $threshold = now()->subMinutes(5)->toDateTimeString();
        Invoice::query()->where($key.'->status', 'attempting')
            ->where($key.'->updated_at', '<=', $threshold)
            ->orderBy('id')->limit(100)->pluck('id')
            ->each(function ($id) use ($threshold): void {
                DB::transaction(function () use ($id, $threshold): void {
                    $invoice = Invoice::query()->lockForUpdate()->find($id);
                    $event = data_get($invoice?->config_snapshot, self::SNAPSHOT_KEY);
                    if (! is_array($event) || ($event['status'] ?? '') !== 'attempting'
                        || ($event['updated_at'] ?? '') > $threshold) {
                        return;
                    }

                    $template = $this->templateForEvent((string) ($event['event'] ?? ''));
                    $sent = $template !== null && $this->notificationService->hasAcknowledgedEmailDelivery("service-delivery:{$id}", $template);
                    $this->updateState($invoice, $event, $sent ? 'sent' : 'uncertain', $sent ? null : 'worker_interrupted');
                });
            });
    }

    private function dispatch(int $invoiceId): void
    {
        try {
            SendServiceDeliveryEmailJob::dispatch($invoiceId);
        } catch (Throwable $exception) {
            // 队列不可用时保留 pending，账务和交付均不受影响。
            Log::warning('服务交付邮件入队失败', [
                'invoice_id' => $invoiceId,
                'message' => SecretLogData::text($exception->getMessage()),
            ]);
        }
    }

    public function send(int $invoiceId): void
    {
        $invoice = Invoice::query()->find($invoiceId);
        $event = data_get($invoice?->config_snapshot, self::SNAPSHOT_KEY);
        if (! is_array($event) || ($event['status'] ?? '') !== 'pending') {
            return;
        }
        if ((int) $invoice->status !== InvoiceStatus::PAID || $invoice->requiresPaymentReconciliation()) {
            $this->transition($invoiceId, 'pending', 'suppressed', 'invoice_not_eligible');

            return;
        }

        $invoice->load('user');
        $service = Service::query()->where('user_id', $invoice->user_id)->find($event['service_id']);
        $user = $invoice->user instanceof User ? $invoice->user : null;
        $to = MailRecipient::normalize($user !== null ? (string) $user->email : '');
        if ($to === null || ! $user instanceof User || ! $service instanceof Service || ! $this->notificationService->isEmailEnabled()) {
            $this->transition($invoiceId, 'pending', 'suppressed', 'recipient_service_or_channel_unavailable');

            return;
        }

        $template = $this->templateForEvent((string) $event['event']);
        if ($template === null) {
            $this->transition($invoiceId, 'pending', 'suppressed', 'unknown_service_delivery_event');

            return;
        }
        if (! app(NotificationTemplateService::class)->isEnabled('email', $template)) {
            $this->transition($invoiceId, 'pending', 'suppressed', 'template_disabled');

            return;
        }

        $paidAtRaw = trim((string) ($invoice->paid_at ?? ''));
        $paidAt = $paidAtRaw !== '' ? Carbon::parse($paidAtRaw)->format('Y-m-d H:i:s') : null;
        if (! $this->transition($invoiceId, 'pending', 'attempting')) {
            return;
        }

        try {
            $this->notificationService->sendTemplateEmail($to, $template, [
                'display_name' => $user->display_name,
                'invoice_no' => $invoice->invoice_no,
                'service_name' => $event['event'] === 'activation' ? $service->name : '',
                'product_name' => $event['event'] === 'renewal' ? $service->name : '',
                'hostname' => $service->domain,
                'activated_at' => $service->created_at?->format('Y-m-d H:i:s'),
                'expires_at' => $event['expires_at'],
                'billing_cycle_label' => BillingCycle::label($invoice->billing_cycle ?: $service->billing_cycle),
                'paid_amount' => $invoice->paid_amount,
                'paid_at' => $paidAt,
                'notice_message' => $event['event'] === 'renewal' ? '服务续费已完成，到期时间：'.$event['expires_at'] : '',
            ], "service-delivery:{$invoiceId}");
        } catch (Throwable $exception) {
            $reason = MailDeliveryClassifier::reason($exception);
            $retryableBeforeSend = $reason === MailDeliveryClassifier::REASON_CHANNEL_UNCONFIGURED;
            // SMTP 可能已收件但响应丢失，传输失败与进程中断均保留结果供核实。
            $status = $retryableBeforeSend ? 'pending'
                : (MailDeliveryClassifier::isRetryable($exception) ? 'uncertain' : 'failed');
            $this->transition($invoiceId, 'attempting', $status, $reason);
            if ($status === 'uncertain') {
                Log::warning('服务交付邮件结果待核实', [
                    'invoice_id' => $invoiceId,
                    'service_id' => $service->id,
                    'reason' => $reason,
                ]);
            }

            throw $exception;
        }

        $this->transition($invoiceId, 'attempting', 'sent');
    }

    /**
     * 检查账单的服务交付邮件是否已落在终结失败/待核实态（不能也不应重发，但队列不能当成成功消费）。
     *
     * @return array{status: string, reason: string}|null
     */
    public function unresolvedFailureForInvoice(int $invoiceId): ?array
    {
        $invoice = Invoice::query()->select(['id', 'config_snapshot'])->find($invoiceId);
        if (! $invoice instanceof Invoice) {
            return null;
        }

        $event = data_get($invoice->config_snapshot, self::SNAPSHOT_KEY);
        if (! is_array($event)) {
            return null;
        }

        $status = (string) ($event['status'] ?? '');
        if (! in_array($status, ['failed', 'uncertain'], true)) {
            return null;
        }

        return [
            'status' => $status,
            'reason' => (string) ($event['reason'] ?? 'unknown'),
        ];
    }

    private function transition(int $invoiceId, string $from, string $status, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($invoiceId, $from, $status, $reason): bool {
            $invoice = Invoice::query()->lockForUpdate()->find($invoiceId);
            $event = data_get($invoice?->config_snapshot, self::SNAPSHOT_KEY);
            if (! is_array($event) || ($event['status'] ?? '') !== $from) {
                return false;
            }
            if ($status === 'attempting' && ((int) $invoice->status !== InvoiceStatus::PAID || $invoice->requiresPaymentReconciliation())) {
                $this->updateState($invoice, $event, 'suppressed', 'invoice_not_eligible');

                return false;
            }
            $this->updateState($invoice, $event, $status, $reason);

            return true;
        });
    }

    private function templateForEvent(string $event): ?string
    {
        return match ($event) {
            'activation' => NotificationService::TEMPLATE_SERVICE_ACTIVATED,
            'renewal' => NotificationService::TEMPLATE_PAYMENT_SUCCESS,
            default => null,
        };
    }

    /** @param array<string, mixed> $event */
    private function updateState(Invoice $invoice, array $event, string $status, ?string $reason = null): void
    {
        $snapshot = (array) $invoice->config_snapshot;
        $snapshot[self::SNAPSHOT_KEY] = array_merge($event, [
            'status' => $status,
            'reason' => $reason,
            'updated_at' => now()->toDateTimeString(),
        ]);
        $invoice->forceFill(['config_snapshot' => $snapshot])->saveQuietly();
    }
}
