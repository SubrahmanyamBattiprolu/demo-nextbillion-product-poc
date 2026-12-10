<?php

namespace App\Sync;

use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Jobs\SyncProductJob;
use App\Models\IntegrationConfig;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\Decisions\SyncDecision;
use App\Sync\Filtering\FilterConfig;
use App\Sync\Filtering\ProductFilterService;
use App\Sync\Hashing\HashConfig;
use App\Sync\Hashing\ProductHashService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The one place where an ERP observation of a product (full scan page,
 * incremental change feed, webhook re-fetch) changes product_sync_states.
 *
 * Ordering guard: every observation carries the ObservationSequence ticket
 * taken just before its ERP read. An observation whose read started before
 * the one the source state already comes from (source_observed_seq) changes
 * nothing. A full scan page read before a webhook but saved after it therefore
 * cannot roll a product back, and no ERP or server clock is trusted (an ERP
 * clock that steps back cannot make real changes look old).
 *
 * Callers must run record()/recordDeletions() inside a DB transaction and
 * dispatch the returned jobs after it commits.
 */
final class ProductObservationRecorder
{
    public function __construct(
        private readonly ProductHashService $hasher,
        private readonly ProductFilterService $filter,
    ) {}

    /**
     * Hash every product. Done before any transaction is opened.
     *
     * @param  list<array<string, mixed>>  $products
     * @return array<string, string> sku => source hash
     *
     * @throws InvalidArgumentException "product {sku}: reason" for an unhashable product
     */
    public function hashAll(array $products, HashConfig $hashConfig): array
    {
        $hashes = [];
        foreach ($products as $product) {
            try {
                $hashes[$product['sku']] = $this->hasher->hash($product, $hashConfig);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("product {$product['sku']}: {$e->getMessage()}", previous: $e);
            }
        }

        return $hashes;
    }

    /**
     * Record products the ERP reports as present.
     *
     * @param  list<array<string, mixed>>  $products
     * @param  array<string, string>  $hashes
     * @param  int  $seq  ObservationSequence ticket taken before the read
     * @param  bool  $markSeen  full scans record last_seen_run_id (presence in the snapshot)
     * @return array{jobs: list<SyncProductJob>, queued: int, skipped: int, stale: int}
     */
    public function record(IntegrationConfig $config, SyncRun $run, array $products, array $hashes, FilterConfig $filterConfig, int $seq, bool $markSeen): array
    {
        $this->assertInTransaction();
        $now = now();
        $states = $this->lockStates($config, array_column($products, 'sku'), $now);
        $settings = SyncSettings::for($config);

        $result = ['jobs' => [], 'queued' => 0, 'skipped' => 0, 'stale' => 0];
        foreach ($products as $product) {
            $outcome = $this->observe($config, $run, $states[$product['sku']], $product, $hashes[$product['sku']], $filterConfig, $settings, $seq, $markSeen, $now);

            if ($outcome instanceof SyncProductJob) {
                $result['jobs'][] = $outcome;
                $result['queued']++;
            } elseif ($outcome === 'stale') {
                $result['stale']++;
            } elseif ($outcome !== 'coalesced') {
                $result['skipped']++;
            }
        }

        return $result;
    }

    /**
     * Record products the ERP reports as deleted (change feed or webhook).
     * Only records the fact; scheduling is ProductDeletionService's job.
     *
     * @param  array<string, array{deleted_at: Carbon, seq: int}>  $deletions  sku => ERP deleted_at and read ticket
     * @return list<string> SKUs whose deletion was recorded (not stale)
     */
    public function recordDeletions(IntegrationConfig $config, SyncRun $run, array $deletions): array
    {
        $this->assertInTransaction();
        $recorded = [];
        $states = ProductSyncState::where('integration_config_id', $config->id)
            ->whereIn('sku', array_keys($deletions))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('sku');

        foreach ($deletions as $sku => ['deleted_at' => $at, 'seq' => $seq]) {
            $state = $states[$sku] ?? null;
            if ($state === null) {
                continue; // never observed: nothing to delete
            }
            if ($state->source_observed_seq !== null && $seq < $state->source_observed_seq) {
                SyncLogger::record($run->id, $sku, SyncAction::Delete, SyncLogStatus::Skipped,
                    'Ignored deletion: a later ERP read is already recorded');

                continue;
            }
            $state->source_observed_seq = $seq;
            $state->source_deleted_at = $at;
            $state->source_updated_at = $at;
            $state->last_sync_run_id = $run->id;
            $state->save();
            $recorded[] = $sku;
        }

        return $recorded;
    }

    /** @return Collection<string, ProductSyncState> */
    private function lockStates(IntegrationConfig $config, array $skus, Carbon $now)
    {
        ProductSyncState::insertOrIgnore(array_map(fn (string $sku) => [
            'integration_config_id' => $config->id,
            'sku' => $sku,
            'created_at' => $now,
            'updated_at' => $now,
        ], $skus));

        return ProductSyncState::where('integration_config_id', $config->id)
            ->whereIn('sku', $skus)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('sku');
    }

    /** @return SyncProductJob|string the job to dispatch, or the outcome name */
    private function observe(IntegrationConfig $config, SyncRun $run, ProductSyncState $state, array $product, string $hash, FilterConfig $filterConfig, SyncSettings $settings, int $seq, bool $markSeen, Carbon $now): SyncProductJob|string
    {
        if ($markSeen) {
            // Present in this snapshot, whatever its age.
            $state->last_seen_run_id = $run->id;
            $state->last_seen_at = $now;
        }

        if ($state->source_observed_seq !== null && $seq < $state->source_observed_seq) {
            $state->save();
            SyncLogger::record($run->id, $state->sku, SyncAction::Skip, SyncLogStatus::Skipped,
                'Stale observation ignored: a later ERP read is already recorded');

            return 'stale';
        }
        $state->source_observed_seq = $seq;

        // The product exists in the ERP again: forget a recorded ERP deletion,
        // cancel a pending store deletion, or lift the tombstone.
        $state->source_deleted_at = null;
        if ($state->deletion_requested_at !== null) {
            $state->deletion_requested_at = null;
            $state->deletion_run_id = null;
            SyncLogger::record($run->id, $state->sku, SyncAction::Delete, SyncLogStatus::Skipped,
                'Deletion cancelled: product is present in the ERP again');
        }
        if ($state->tombstoned_at !== null) {
            $state->tombstoned_at = null;
            SyncLogger::record($run->id, $state->sku, SyncAction::Create, SyncLogStatus::Pending,
                'Product reappeared after deletion; it will be restored in the store');
        }

        $changed = $state->source_hash !== $hash;
        if ($changed) {
            $state->source_hash = $hash;
            $state->source_hash_changed_at = $now;
            $state->desired_version = $state->desired_version + 1;
            // New data gets a fresh retry budget, automatic rounds included.
            $state->failed_attempts = 0;
            $state->retry_rounds = 0;
        }
        // Always keep the newest payload; fields outside the hash may change without a new version.
        $state->desired_payload = $product;
        $state->erp_product_id = $product['id'];
        $state->source_updated_at = self::timestamp($product['updated_at'] ?? null);
        $state->last_sync_run_id = $run->id;

        $decision = $this->filter->decide($product, $hash, $state->synced_hash, $filterConfig);
        $state->last_decision = $decision->decision->value;
        $state->last_decision_reason = $decision->reason;
        $state->last_decided_at = $now;

        $processing = $state->leaseActive();

        if ($decision->decision->pushes()) {
            $queueFresh = $state->queued_at !== null
                && $state->queued_at->gt($now->copy()->subMinutes((int) config('product_sync.queued_stale_minutes')));
            $coolingDown = ! $changed
                && $state->workflow_status === ProductWorkflowStatus::Failed
                && $state->last_failed_at?->gt($now->copy()->subMinutes((int) config('product_sync.failed_cooldown_minutes')));

            if ($queueFresh) {
                $outcome = 'coalesced';
            } elseif ($coolingDown) {
                $outcome = 'failed_cooldown';
            } elseif (! $changed && $state->needsManualRetry($settings)) {
                // Same data that already failed max_retry_rounds times: stop retrying it.
                $outcome = 'needs_manual_retry';
            } else {
                if ($state->workflow_status === ProductWorkflowStatus::Failed) {
                    // An automatic retry of unchanged data uses up one round.
                    $state->failed_attempts = 0;
                    if (! $changed) {
                        $state->retry_rounds++;
                    }
                }
                $state->queued_at = $now;
                if (! $processing) {
                    $state->workflow_status = ProductWorkflowStatus::Queued;
                }
                $outcome = new SyncProductJob($config->id, $state->sku, $state->desired_version, $run->id);
            }
        } else {
            if (! $processing) {
                $state->workflow_status = match ($decision->decision) {
                    SyncDecision::SkipUnchanged => ProductWorkflowStatus::Synced,
                    SyncDecision::DeferUpdate => ProductWorkflowStatus::Deferred,
                    SyncDecision::SkipCreate => ProductWorkflowStatus::Skipped,
                    default => throw new RuntimeException('unreachable'),
                };
            }
            $outcome = $decision->decision->value;
        }

        $state->save();

        return $outcome;
    }

    public static function timestamp(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('ProductObservationRecorder must be called inside a transaction.');
        }
    }
}
