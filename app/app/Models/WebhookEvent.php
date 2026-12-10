<?php

namespace App\Models;

use App\Enums\WebhookEventStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One inbound ERP webhook, stored once per (integration, event_id). */
#[Fillable([
    'integration_config_id', 'event_id', 'type', 'sku', 'occurred_at', 'payload',
    'status', 'attempts', 'last_error', 'sync_run_id', 'processed_at',
])]
class WebhookEvent extends Model
{
    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'processed_at' => 'datetime',
            'payload' => 'array',
            'status' => WebhookEventStatus::class,
            'attempts' => 'integer',
        ];
    }

    /** @return BelongsTo<IntegrationConfig, $this> */
    public function integrationConfig(): BelongsTo
    {
        return $this->belongsTo(IntegrationConfig::class);
    }

    /** @return BelongsTo<SyncRun, $this> */
    public function syncRun(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class);
    }
}
