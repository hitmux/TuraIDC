<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $match_type
 * @property string $target
 * @property string $target_hash
 * @property string $source
 * @property string|null $reason
 * @property int $status
 * @property Carbon|null $expires_at
 * @property int $hit_count
 * @property Carbon|null $last_hit_at
 * @property string|null $edge_sync_generation
 * @property array<string, array<string, mixed>>|null $edge_sync_status
 * @property Carbon|null $edge_synced_at
 * @property int|null $created_by
 */
class SecurityIpBlock extends Model
{
    public const TYPE_IP = 'ip';

    public const TYPE_CIDR = 'cidr';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_WAF = 'waf';

    public const SOURCE_LOGIN_RISK = 'login_risk';

    public const SOURCE_EMAIL_BAN = 'email_ban';

    public const SOURCE_FEED = 'feed';

    protected $table = 'security_ip_blocks';

    protected $fillable = [
        'match_type',
        'target',
        'target_hash',
        'source',
        'reason',
        'status',
        'expires_at',
        'hit_count',
        'last_hit_at',
        'edge_synced_at',
        'edge_sync_generation',
        'edge_sync_status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => 'integer',
            'hit_count' => 'integer',
            'created_by' => 'integer',
            'expires_at' => 'datetime',
            'last_hit_at' => 'datetime',
            'edge_synced_at' => 'datetime',
            'edge_sync_status' => 'array',
        ];
    }

    public static function buildHash(string $matchType, string $target): string
    {
        return hash('sha256', strtolower(trim($matchType)).'|'.strtolower(trim($target)));
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->where('status', 1)
            ->where(function (Builder $builder): void {
                $builder->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }
}
