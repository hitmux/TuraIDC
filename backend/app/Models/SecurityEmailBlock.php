<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $match_type
 * @property string $pattern
 * @property string $pattern_hash
 * @property string $source
 * @property string|null $reason
 * @property int $status
 * @property Carbon|null $expires_at
 * @property int $hit_count
 * @property Carbon|null $last_hit_at
 * @property int|null $created_by
 */
class SecurityEmailBlock extends Model
{
    public const TYPE_EXACT = 'exact';

    public const TYPE_CANONICAL = 'canonical';

    public const TYPE_DOMAIN = 'domain';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_FEED = 'feed';

    public const SOURCE_AUTO = 'auto';

    protected $table = 'security_email_blocks';

    protected $fillable = [
        'match_type',
        'pattern',
        'pattern_hash',
        'source',
        'reason',
        'status',
        'expires_at',
        'hit_count',
        'last_hit_at',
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
        ];
    }

    public static function buildHash(string $matchType, string $pattern): string
    {
        return hash('sha256', strtolower(trim($matchType)).'|'.strtolower(trim($pattern)));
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
