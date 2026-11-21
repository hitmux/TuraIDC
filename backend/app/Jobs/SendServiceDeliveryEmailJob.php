<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Provisioning\ServiceDeliveryNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class SendServiceDeliveryEmailJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $uniqueFor = 300;

    public int $tries = 3;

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
        $notification->send($this->invoiceId);
    }
}
