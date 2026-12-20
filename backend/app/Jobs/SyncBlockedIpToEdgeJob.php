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
use Illuminate\Support\Facades\DB;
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

        $exists = SecurityIpBlock::query()->active()->whereKey($this->blockId)
            ->where('target', $this->target)->where('edge_sync_generation', $this->generation)
            ->exists();
        if (! $exists) {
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

        // 行锁内按目标更新同步状态；仅当全部启用目标均同步成功时才置位 edge_synced_at。
        DB::transaction(function () use ($result): void {
            $locked = SecurityIpBlock::query()
                ->active()
                ->whereKey($this->blockId)
                ->where('target', $this->target)
                ->where('edge_sync_generation', $this->generation)
                ->lockForUpdate()
                ->first();
            if (! $locked instanceof SecurityIpBlock) {
                return;
            }

            $now = now();
            $states = is_array($locked->edge_sync_status) ? $locked->edge_sync_status : [];
            if ($states === []) {
                foreach (['safeline', 'cloudflare'] as $candidateDestination) {
                    if ((bool) config('security_access.edge_sync.'.$candidateDestination.'.enabled', false)) {
                        $states[$candidateDestination] = [
                            'status' => 'pending',
                            'synced_at' => null,
                            'message' => null,
                            'updated_at' => $now->toDateTimeString(),
                        ];
                    }
                }
            }

            $states[$this->destination] = [
                'status' => $result['ok'] ? 'synced' : ($result['attempted'] ? 'failed' : 'skipped'),
                'synced_at' => $result['ok'] ? $now->toDateTimeString() : null,
                'message' => $result['ok'] ? null : mb_substr($result['message'], 0, 255),
                'updated_at' => $now->toDateTimeString(),
            ];

            $allSynced = collect($states)->every(
                static fn (array $entry): bool => ($entry['status'] ?? null) === 'synced'
            );

            $locked->forceFill([
                'edge_sync_status' => $states,
                'edge_synced_at' => $allSynced ? $now : null,
            ])->save();
        });

        if (! $result['ok'] && $result['attempted']) {
            throw new RuntimeException($result['message']);
        }
    }
}
