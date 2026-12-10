<?php

namespace App\Models;

use App\Enums\DeletionStatus;
use App\Enums\SyncLogStatus;
use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use Database\Factories\SyncRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'integration_config_id', 'type', 'status', 'filters', 'started_at', 'finished_at',
    'heartbeat_at', 'pages_fetched', 'total_pages', 'expected_total', 'total_fetched', 'queued_count', 'created_count', 'updated_count', 'deleted_count',
    'skipped_count', 'failed_count', 'error_message',
    'deletion_status', 'deletion_candidates', 'deletion_report', 'cursor',
])]
class SyncRun extends Model
{
    /** @use HasFactory<SyncRunFactory> */
    use HasFactory, HasUuids;

    /** The numeric id stays the primary key; only "uuid" is generated. */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected function casts(): array
    {
        return [
            'type' => SyncRunType::class,
            'status' => SyncRunStatus::class,
            'filters' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'deletion_status' => DeletionStatus::class,
            'deletion_report' => 'array',
            'cursor' => 'array',
        ];
    }

    /** @return BelongsTo<IntegrationConfig, $this> */
    public function integrationConfig(): BelongsTo
    {
        return $this->belongsTo(IntegrationConfig::class);
    }

    /** @return HasMany<ProductSyncLog, $this> */
    public function logs(): HasMany
    {
        return $this->hasMany(ProductSyncLog::class);
    }

    /** @return HasMany<ProductSyncLog, $this> */
    public function failedLogs(): HasMany
    {
        return $this->logs()->where('status', SyncLogStatus::Failed);
    }
}
