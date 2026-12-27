<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $user_id
 * @property string|null $referral_code
 * @property int|null $referrer_user_id
 * @property Carbon|null $referred_at
 * @property int|null $member_level_id
 * @property string|null $total_sales_amount
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class UserReferral extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'user_id',
        'referral_code',
        'referrer_user_id',
        'referred_at',
        'member_level_id',
        'total_sales_amount',
    ];

    protected function casts(): array
    {
        return [
            'referrer_user_id' => 'integer',
            'member_level_id' => 'integer',
            'referred_at' => 'datetime',
            'total_sales_amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_user_id');
    }

    /**
     * @return BelongsTo<MemberLevel, $this>
     */
    public function memberLevel(): BelongsTo
    {
        return $this->belongsTo(MemberLevel::class);
    }
}
