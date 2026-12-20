<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin\V2;

use App\Models\ApiKeyUsageLog;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ApiKeyUsageLog */
final class AdminOpenApiUsageLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $createdAt = $this->resource->getAttribute('created_at');

        return [
            'id' => (int) $this->id,
            'user_id' => (int) $this->user_id,
            'method' => (string) $this->method,
            'path' => (string) $this->path,
            'status_code' => (int) $this->status_code,
            'ip' => (string) $this->ip,
            'duration_ms' => (int) $this->duration_ms,
            'created_at' => $createdAt instanceof CarbonInterface ? $createdAt->format('Y-m-d H:i:s') : null,
        ];
    }
}
