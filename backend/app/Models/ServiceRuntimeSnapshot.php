<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $synced_at
 */
class ServiceRuntimeSnapshot extends Model
{
    protected $fillable = [
        'service_id',
        'service_upstream_binding_id',
        'plugin_id',
        'provider_key',
        'status_key',
        'status_text',
        'resource_json',
        'metrics_json',
        'snapshot_json',
        'synced_at',
        'backfill_batch_id',
    ];

    protected function casts(): array
    {
        return [
            'resource_json' => 'array',
            'metrics_json' => 'array',
            'snapshot_json' => 'array',
            'synced_at' => 'datetime',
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
