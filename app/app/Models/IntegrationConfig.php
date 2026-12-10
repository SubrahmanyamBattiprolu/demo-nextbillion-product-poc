<?php

namespace App\Models;

use App\Sync\Exceptions\InvalidSyncConfiguration;
use App\Sync\Filtering\FilterConfig;
use App\Sync\Hashing\HashConfig;
use Database\Factories\IntegrationConfigFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'name', 'slug', 'erp_base_url', 'ecommerce_base_url',
    'filters', 'settings', 'is_active', 'last_successful_sync_at',
    'webhook_secret', 'sync_cursor_updated_at', 'sync_cursor_id',
])]
#[Hidden(['webhook_secret'])]
class IntegrationConfig extends Model
{
    /** @use HasFactory<IntegrationConfigFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'settings' => 'array',
            'is_active' => 'boolean',
            'last_successful_sync_at' => 'datetime',
            'webhook_secret' => 'encrypted',
            'sync_cursor_updated_at' => 'datetime',
            'sync_cursor_id' => 'integer',
        ];
    }

    /** @return HasMany<SyncRun, $this> */
    public function syncRuns(): HasMany
    {
        return $this->hasMany(SyncRun::class);
    }

    /** @return HasOne<SyncRun, $this> */
    public function latestSyncRun(): HasOne
    {
        return $this->hasOne(SyncRun::class)->latestOfMany();
    }

    /** @return HasMany<WebhookEvent, $this> */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(WebhookEvent::class);
    }

    /** @return HasMany<ProductSyncState, $this> */
    public function syncStates(): HasMany
    {
        return $this->hasMany(ProductSyncState::class);
    }

    /**
     * Validated hash configuration from settings.hash.
     *
     * @throws InvalidSyncConfiguration
     */
    public function hashConfig(): HashConfig
    {
        return HashConfig::fromArray($this->settings['hash'] ?? null);
    }

    /**
     * Validated create_policy / update_filter / bypass_filter from the filters column.
     *
     * @throws InvalidSyncConfiguration
     */
    public function filterConfig(): FilterConfig
    {
        return FilterConfig::fromArray($this->filters);
    }
}
