<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin\V2;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ApiKey */
final class AdminOpenApiKeyResource extends JsonResource
{
    private const STATUS_ADMIN_DISABLED = 'admin_disabled';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->user;

        return [
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'key_prefix' => (string) $this->key_prefix,
            'secret_last4' => (string) $this->secret_last4,
            'scopes' => is_array($this->scopes) ? $this->scopes : [],
            'expires_at' => $this->expires_at?->format('Y-m-d H:i:s'),
            'ip_allowlist' => is_array($this->ip_allowlist) ? $this->ip_allowlist : [],
            'status' => (string) $this->status === ApiKey::STATUS_ENABLED ? ApiKey::STATUS_ENABLED : ApiKey::STATUS_DISABLED,
            'disabled_by_admin' => (string) $this->status === self::STATUS_ADMIN_DISABLED,
            'last_used_at' => $this->last_used_at?->format('Y-m-d H:i:s'),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'user' => $user instanceof User ? [
                'id' => (int) $user->id,
                'email' => (string) ($user->email ?? ''),
                'phone' => (string) ($user->phone ?? ''),
                'nickname' => (string) ($user->nickname ?? ''),
                'status' => (int) ($user->status ?? 0),
            ] : null,
        ];
    }
}
