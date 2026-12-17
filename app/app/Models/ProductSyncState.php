<?php

namespace App\Models;

use App\Enums\ProductWorkflowStatus;
use App\Sync\Decisions\ProductSyncDecision;
use App\Sync\SyncSettings;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Sync state of one SKU for one integration.
 *
 * source_hash: hash of the source product as last seen.
 * synced_hash: hash of the data last pushed successfully. It is not mass
 *              assignable and changes only through markSynced().
 *
 * The product has pending changes while source_hash !== synced_hash.
 * recordDecision() and markFailed() never touch synced_hash, so a skipped,
 * deferred or failed update is never recorded as synchronized.
 */
#[Fillable(['integration_config_id', 'sku'])]
class ProductSyncState extends Model
{
    public const MAX_ERROR_LENGTH = 2000;

    protected $attributes = [
        'is_pending' => false,
        'failed_attempts' => 0,
        'retry_rounds' => 0,
        'workflow_status' => 'new',
        'desired_version' => 0,
    ];

    protected static function booted(): void
    {
        static::saving(function (self $state) {
            $state->is_pending = $state->hasPendingChanges();
        });
    }

    protected function casts(): array
    {
        return [
            'is_pending' => 'boolean',
            'failed_attempts' => 'integer',
            'retry_rounds' => 'integer',
            'source_hash_changed_at' => 'datetime',
            'synced_at' => 'datetime',
            'last_decided_at' => 'datetime',
            'workflow_status' => ProductWorkflowStatus::class,
            'desired_payload' => 'array',
            'desired_version' => 'integer',
            'synced_version' => 'integer',
            'erp_product_id' => 'integer',
            'ecommerce_product_id' => 'integer',
            'queued_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_failed_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'tombstoned_at' => 'datetime',
            'source_updated_at' => 'datetime',
            'source_deleted_at' => 'datetime',
        ];
    }

    /** @param  Builder<self>  $query */
    #[Scope]
    protected function forProduct(Builder $query, int $integrationConfigId, string $sku): void
    {
        $query->where('integration_config_id', $integrationConfigId)->where('sku', $sku);
    }

    /**
     * Products of an integration that it has pushed to the store and not deleted since.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inStore(Builder $query, int $integrationConfigId): void
    {
        $query->where('integration_config_id', $integrationConfigId)
            ->whereNull('tombstoned_at')
            ->whereNotNull('synced_hash');
    }

    /** @return BelongsTo<IntegrationConfig, $this> */
    public function integrationConfig(): BelongsTo
    {
        return $this->belongsTo(IntegrationConfig::class);
    }

    /** @return BelongsTo<SyncRun, $this> */
    public function lastSyncRun(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class, 'last_sync_run_id');
    }

    /** @return BelongsTo<SyncRun, $this> */
    public function lastSeenRun(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class, 'last_seen_run_id');
    }

    /**
     * Failed, and automatic retries are used up: only an ERP change or a
     * forced retry (product-sync:retry-failed --force) re-queues it.
     */
    public function needsManualRetry(SyncSettings $settings): bool
    {
        return $this->workflow_status === ProductWorkflowStatus::Failed
            && $this->retry_rounds >= $settings->maxRetryRounds;
    }

    /** A job currently holds this product. */
    public function leaseActive(): bool
    {
        return $this->lease_token !== null && $this->lease_expires_at !== null && $this->lease_expires_at->isFuture();
    }

    /** @return BelongsTo<SyncRun, $this> */
    public function deletionRun(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class, 'deletion_run_id');
    }

    /** Source changes not yet in the store. A tombstoned product has none. */
    public function hasPendingChanges(): bool
    {
        return $this->tombstoned_at === null && $this->source_hash !== null && $this->source_hash !== $this->synced_hash;
    }

    /** Store the hash of the source product as just seen. */
    public function recordSourceHash(string $hash): static
    {
        self::assertHash($hash);

        if ($this->source_hash !== $hash) {
            $this->source_hash = $hash;
            $this->source_hash_changed_at = now();
        }
        $this->save();

        return $this;
    }

    /**
     * Store a decision (and the source hash it was made for). Never changes
     * synced_hash: even a Create/Update decision is only a plan to push.
     */
    public function recordDecision(ProductSyncDecision $decision, ?SyncRun $run = null): static
    {
        self::assertHash($decision->sourceHash);

        if ($decision->syncedHash !== $this->synced_hash) {
            throw new InvalidArgumentException(
                "Decision for {$this->sku} was made against a different synced hash; re-evaluate the product."
            );
        }

        if ($this->source_hash !== $decision->sourceHash) {
            $this->source_hash = $decision->sourceHash;
            $this->source_hash_changed_at = now();
        }
        $this->last_decision = $decision->decision->value;
        $this->last_decision_reason = $decision->reason;
        $this->last_decided_at = now();
        $this->last_sync_run_id = $run?->id ?? $this->last_sync_run_id;
        $this->save();

        return $this;
    }

    /**
     * Record a successful push. $pushedHash must be the hash of the data that
     * was actually sent; if the source has moved on since, the product stays pending.
     */
    public function markSynced(string $pushedHash, ?SyncRun $run = null): static
    {
        self::assertHash($pushedHash);

        $this->synced_hash = $pushedHash;
        $this->synced_at = now();
        $this->failed_attempts = 0;
        $this->last_error = null;
        $this->last_sync_run_id = $run?->id ?? $this->last_sync_run_id;
        $this->save();

        return $this;
    }

    /** Record a failed push. synced_hash is left as it was. */
    public function markFailed(string $error, ?SyncRun $run = null): static
    {
        $this->failed_attempts++;
        $this->last_error = mb_substr($error, 0, self::MAX_ERROR_LENGTH);
        $this->last_sync_run_id = $run?->id ?? $this->last_sync_run_id;
        $this->save();

        return $this;
    }

    private static function assertHash(string $hash): void
    {
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            throw new InvalidArgumentException('Hash must be a lowercase hex SHA-256 hash');
        }
    }
}
