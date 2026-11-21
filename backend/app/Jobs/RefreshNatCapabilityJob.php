<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\ClientServiceConsole\ServiceConsoleAreaService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RefreshNatCapabilityJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // 任务内部已按预算尝试多次，后续恢复随能力缓存到期重新触发。
    public int $tries = 1;

    public int $timeout = 20;

    public int $uniqueFor = 90;

    public function __construct(
        public int $serviceId,
        public int $supplierId,
        public int $hostId,
    ) {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return "{$this->supplierId}:{$this->hostId}";
    }

    public function handle(ServiceConsoleAreaService $areas): void
    {
        $areas->refreshNatCapability($this->serviceId, $this->supplierId, $this->hostId);
    }
}
