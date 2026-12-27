<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $recalled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class TicketMessage extends Model
{
    protected $fillable = [
        'legacy_reply_id',
        'ticket_id',
        'sender_type',
        'sender_id',
        'content',
        'quote_message_id',
        'recalled_at',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'legacy_reply_id' => 'integer',
            'ticket_id' => 'integer',
            'sender_id' => 'integer',
            'quote_message_id' => 'integer',
            'recalled_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
