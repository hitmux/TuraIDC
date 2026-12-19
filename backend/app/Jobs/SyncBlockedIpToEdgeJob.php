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
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SyncBlockedIpToEdgeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 60;

    public int $backoff = 30;

    // 兼容已经入队、尚未指定边缘目标的旧任务。
    public ?string $destination = null;

    public ?string $generation = null;

    public function __construct(
        public string $target,
        public string $reason = '',
        public ?int $blockId = null,
        ?string $destination = null,
        ?string $generation = null,
    ) {
        $this->destination = $destination;
        $this->generation = $generation;
    }

    public function handle(EdgeWafSyncService $edgeSync): void
    {
        if ($this->blockId === null || $this->destination === null || $this->generation === null) {
            return;
        }

        $block = SecurityIpBlock::query()->active()->whereKey($this->blockId)
            ->where('target', $this->target)->where('edge_sync_generation', $this->generation);
        if (! $block->exists()) {
            return;
        }

        $result = match ($this->destination) {
            'safeline' => $edgeSync->pushToSafeLine($this->target),
            'cloudflare' => $edgeSync->pushToCloudflare($this->target, $this->reason),
            default => throw new RuntimeException('未知边缘同步目标'),
        };

        Log::log($result['attempted'] && ! $result['ok'] ? 'warning' : 'info', '[security:edge-sync] 边缘目标同步结果', [
            'block_id' => $this->blockId,
            'destination' => $this->destination,
            ...$result,
        ]);

        if ($result['ok']) {
            $block->update(['edge_synced_at' => now()]);
        } elseif ($result['attempted']) {
            throw new RuntimeException($result['message']);
        }
    }
}
