<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $attempted_at
 */
class ServiceProvisionAttempt extends Model
{
    protected $fillable = [
        'service_id',
        'service_upstream_binding_id',
        'plugin_id',
        'provider_key',
        'action',
        'attempt_status',
        'trace_id',
        'request_meta_json',
        'response_meta_json',
        'error_code',
        'error_message',
        'attempted_at',
        'backfill_batch_id',
    ];

    protected function casts(): array
    {
        return [
            'request_meta_json' => 'array',
            'response_meta_json' => 'array',
            'attempted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /**
     * @return BelongsTo<ServiceUpstreamBinding, $this>
     */
    public function upstreamBinding(): BelongsTo
    {
        return $this->belongsTo(ServiceUpstreamBinding::class, 'service_upstream_binding_id');
    }

    /**
     * @return BelongsTo<IntegrationPlugin, $this>
     */
    public function plugin(): BelongsTo
    {
        return $this->belongsTo(IntegrationPlugin::class, 'plugin_id');
    }
}
