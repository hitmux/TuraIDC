<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $checked_at
 */
class ServiceConnectionSnapshot extends Model
{
    protected $fillable = [
        'service_id',
        'service_upstream_binding_id',
        'plugin_id',
        'provider_key',
        'connection_type',
        'hostname',
        'ip_address',
        'port',
        'connection_json',
        'secret_json',
        'has_secret_json',
        'checked_at',
        'backfill_batch_id',
    ];

    protected function casts(): array
    {
        return [
            'connection_json' => 'array',
            'has_secret_json' => 'array',
            'checked_at' => 'datetime',
            'port' => 'integer',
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
