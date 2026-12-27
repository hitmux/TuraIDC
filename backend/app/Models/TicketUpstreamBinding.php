<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $last_attempt_at
 * @property Carbon|null $delivered_at
 */
class TicketUpstreamBinding extends Model
{
    protected $fillable = [
        'ticket_id', 'provider_key', 'supplier_id', 'upstream_department_id',
        'upstream_service_id', 'upstream_ticket_id', 'status', 'attempts',
        'last_error', 'last_attempt_at', 'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'last_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Ticket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /**
     * @return HasMany<TicketUpstreamDeliveryLog, $this>
     */
    public function deliveryLogs(): HasMany
    {
        return $this->hasMany(TicketUpstreamDeliveryLog::class, 'binding_id');
    }
}
