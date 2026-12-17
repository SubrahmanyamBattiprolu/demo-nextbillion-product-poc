<?php

namespace App\Sync\Deletion;

use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Enums\SyncRunType;
use App\Jobs\SyncProductJob;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\Retry\RequeuePolicy;
use App\Sync\SyncLogger;
use App\Sync\SyncSettings;

/**
 * Schedules deletions, each product rechecked under its row lock. Call it
 * inside a transaction, and queue the returned jobs after it commits.
 */
final class DeletionScheduler
{
    public function __construct(
        private readonly SyncLogger $logger,
        private readonly RequeuePolicy $requeue,
    ) {}

    /**
     * Mark products for deletion and return the jobs they need.
     *
     * @param  list<string>  $skus
     * @return list<SyncProductJob>
     */
    public function schedule(SyncRun $run, array $skus): array
    {
        $now = now();
        $jobs = [];

        $states = ProductSyncState::where('integration_config_id', $run->integration_config_id)
            ->whereIn('sku', $skus)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $explicit = $run->type !== SyncRunType::Full;

        foreach ($states as $state) {
            // Recheck under the lock: still gone, in scope and not already scheduled.
            $stillGone = $explicit
                ? $state->source_deleted_at !== null
                : ($state->last_seen_run_id === null || $state->last_seen_run_id < $run->id) && ! $state->leaseActive();
            if (! $stillGone || $state->tombstoned_at !== null || $state->synced_hash === null
                || $state->deletion_requested_at !== null) {
                $this->logger->record($run->id, $state->sku, SyncAction::Delete, SyncLogStatus::Skipped,
                    'Not deleted: state changed before scheduling');

                continue;
            }

            $state->deletion_requested_at = $now;
            $state->deletion_run_id = $run->id;
            if (! $state->leaseActive()) {
                $state->workflow_status = ProductWorkflowStatus::PendingDeletion;
            }
            $state->failed_attempts = 0;
            $queued = $this->requeue->alreadyQueued($state);
            $state->queued_at = $now;
            $state->save();

            $this->logger->record($run->id, $state->sku, SyncAction::Delete, SyncLogStatus::Pending, $explicit
                ? "Deletion scheduled: deleted in the ERP ({$run->type->value} run {$run->uuid})"
                : "Deletion scheduled: missing from completed scan {$run->uuid}");

            if (! $queued) {
                $jobs[] = new SyncProductJob($state->integration_config_id, $state->sku, $state->desired_version, $run->id);
            }
        }

        return $jobs;
    }

    /**
     * Pending deletions whose job was lost (stale queue marker), or whose
     * failure cooldown has passed, get a new job. Others are left alone.
     *
     * @param  list<string>  $skus
     * @return list<SyncProductJob>
     */
    public function requeueLost(SyncRun $run, array $skus): array
    {
        $jobs = [];
        $settings = SyncSettings::for($run->integrationConfig);

        $states = ProductSyncState::where('integration_config_id', $run->integration_config_id)
            ->whereIn('sku', $skus)->orderBy('id')->lockForUpdate()->get();

        foreach ($states as $state) {
            if ($this->requeue->alreadyQueued($state) || $state->leaseActive() || $this->requeue->coolingDown($state) || $state->needsManualRetry($settings)) {
                continue;
            }
            if ($state->workflow_status === ProductWorkflowStatus::Failed) {
                // An automatic retry of a failed deletion uses up one round.
                $state->retry_rounds++;
                $state->failed_attempts = 0;
                $state->workflow_status = ProductWorkflowStatus::PendingDeletion;
            }
            $state->queued_at = now();
            $state->save();
            $jobs[] = new SyncProductJob($state->integration_config_id, $state->sku, $state->desired_version, $state->deletion_run_id ?? $run->id);
        }

        return $jobs;
    }
}
