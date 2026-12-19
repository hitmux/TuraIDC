<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\SecurityIpBlock;
use App\Services\Security\EdgeWafSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncBlockedIpToEdgeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 60;

    public function __construct(
        public string $target,
        public string $reason = '',
        public ?int $blockId = null,
    ) {}

    public function handle(EdgeWafSyncService $edgeSync): void
    {
        $result = $edgeSync->pushBlockedTarget($this->target, $this->reason);

        if ($result['synced'] && $this->blockId !== null && $this->blockId > 0) {
            SecurityIpBlock::query()
                ->where('id', $this->blockId)
                ->update(['edge_synced_at' => now()]);
        }
    }
}
