<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin\V2;

use App\Models\SecurityEmailBlock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SecurityEmailBlock */
final class SecurityEmailBlockResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'match_type' => (string) $this->match_type,
            'pattern' => (string) $this->pattern,
            'source' => (string) $this->source,
            'reason' => $this->reason !== null ? (string) $this->reason : null,
            'status' => (int) $this->status,
            'expires_at' => $this->expires_at?->format('Y-m-d H:i:s'),
            'hit_count' => (int) $this->hit_count,
            'last_hit_at' => $this->last_hit_at?->format('Y-m-d H:i:s'),
            'created_by' => $this->created_by !== null ? (int) $this->created_by : null,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
