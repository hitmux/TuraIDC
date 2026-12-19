<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\ClassifiesDeliveryRetries;
use App\Services\Mail\MailDeliveryClassifier;
use App\Services\Mail\MailDeliveryException;
use App\Services\Provisioning\ServiceDeliveryNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SendServiceDeliveryEmailJob implements ShouldBeUnique, ShouldQueue
{
    use ClassifiesDeliveryRetries;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 300;

    public int $tries = 3;

    public int $timeout = 60;

    public array $backoff = [30, 120, 300];

    public function __construct(public int $invoiceId)
    {
        $this->onQueue('notification');
    }

    public function uniqueId(): string
    {
        return (string) $this->invoiceId;
    }

    public function handle(ServiceDeliveryNotification $notification): void
    {
        $this->guardDelivery(fn () => $notification->send($this->invoiceId));

        // 防止「failed / uncertain 状态的邮件在二次重试命中幂等跳过后把任务洗白成成功」：
        // 一旦已确认停留在 failed 或 uncertain，就必须通过 fail() 进入 failed_jobs 留痕。
        $unresolved = $notification->unresolvedFailureForInvoice($this->invoiceId);
        if ($unresolved !== null) {
            $exception = MailDeliveryException::permanent(
                sprintf('服务交付邮件未完成（状态：%s，原因：%s）', $unresolved['status'], $unresolved['reason']),
                $unresolved['reason'] !== '' ? $unresolved['reason'] : MailDeliveryClassifier::REASON_TRANSPORT_ERROR,
            );
            $this->fail($exception);

            if ($this->job === null) {
                throw $exception;
            }
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::warning('异步发送服务交付邮件失败', array_merge($this->deliveryFailureContext($exception), [
            'invoice_id' => $this->invoiceId,
            'message' => $exception->getMessage(),
        ]));
    }
}
