<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin\V2;

use App\Models\SecurityIpBlock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SecurityIpBlock */
final class SecurityIpBlockResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'match_type' => (string) $this->match_type,
            'target' => (string) $this->target,
            'source' => (string) $this->source,
            'reason' => $this->reason !== null ? (string) $this->reason : null,
            'status' => (int) $this->status,
            'expires_at' => $this->expires_at?->format('Y-m-d H:i:s'),
            'hit_count' => (int) $this->hit_count,
            'last_hit_at' => $this->last_hit_at?->format('Y-m-d H:i:s'),
            'edge_synced_at' => $this->edge_synced_at?->format('Y-m-d H:i:s'),
            'edge_sync_status' => is_array($this->edge_sync_status) ? $this->edge_sync_status : null,
            'created_by' => $this->created_by !== null ? (int) $this->created_by : null,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
