<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $starts_at
 * @property Carbon|null $expires_at
 */
class Coupon extends Model
{
    protected $fillable = [
        'coupon_campaign_id',
        'name',
        'code',
        'description',
        'distribution_type',
        'discount_scope',
        'discount_type',
        'discount_value',
        'min_amount',
        'max_discount_amount',
        'billing_cycles',
        'product_ids',
        'first_order_only',
        'total_usage_limit',
        'per_user_limit',
        'used_count',
        'status',
        'sort_order',
        'starts_at',
        'expires_at',
        'remark',
        'operator',
        'trace_id',
        'allow_agent',
    ];

    protected function casts(): array
    {
        return [
            'discount_value' => 'decimal:2',
            'min_amount' => 'decimal:2',
            'max_discount_amount' => 'decimal:2',
            'coupon_campaign_id' => 'integer',
            'distribution_type' => 'string',
            'discount_scope' => 'string',
            'billing_cycles' => 'array',
            'product_ids' => 'array',
            'first_order_only' => 'boolean',
            'total_usage_limit' => 'integer',
            'per_user_limit' => 'integer',
            'used_count' => 'integer',
            'status' => 'integer',
            'sort_order' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'allow_agent' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * @return BelongsTo<CouponCampaign, $this>
     */
    public function couponCampaign(): BelongsTo
    {
        return $this->belongsTo(CouponCampaign::class);
    }

    /**
     * @return HasMany<UserCoupon, $this>
     */
    public function userCoupons(): HasMany
    {
        return $this->hasMany(UserCoupon::class);
    }
}
