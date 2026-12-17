<?php

namespace App\Sync\Push;

use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Models\IntegrationConfig;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\Decisions\ProductSyncDecision;
use App\Sync\Decisions\SyncDecision;
use App\Sync\Filtering\ProductFilterService;
use App\Sync\SyncLogger;
use App\Sync\SyncSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Decides, under the product's row lock, whether it needs a push, and takes
 * the lease if so. See ProductPushService for the whole flow.
 */
final class ProductClaimer
{
    public function __construct(
        private readonly ProductFilterService $filter,
        private readonly SyncLogger $logger,
    ) {}

    public function claim(PushTarget $target, IntegrationConfig $config, SyncSettings $settings): PushClaim|UnclaimedReason
    {
        return DB::transaction(function () use ($target, $config, $settings) {
            $state = $target->lockState();

            if ($state === null || $state->desired_payload === null) {
                return UnclaimedReason::Missing;
            }
            if ($state->leaseActive()) {
                return UnclaimedReason::Busy;
            }

            // This job takes over the queue marker; changes from now on queue a new job.
            $state->queued_at = null;

            if ($state->tombstoned_at !== null) {
                $state->save();
                $this->logger->record($target->syncRunId, $target->sku, SyncAction::Skip, SyncLogStatus::Skipped, 'Already deleted (tombstoned)');

                return UnclaimedReason::Settled;
            }

            if ($state->deletion_requested_at !== null) {
                if ($this->deletionStillValid($state)) {
                    return $this->claimDeletion($state, $settings);
                }

                $state->deletion_requested_at = null;
                $state->deletion_run_id = null;
                $this->logger->record($target->syncRunId, $target->sku, SyncAction::Delete, SyncLogStatus::Skipped,
                    'Deletion cancelled: the snapshot no longer justifies it');
            }

            $decision = $this->filter->decide($state->desired_payload, $state->source_hash, $state->synced_hash, $config->filterConfig());
            $forced = $target->forcePush && $decision->decision === SyncDecision::SkipUnchanged;

            $state->last_decision = $forced ? SyncDecision::Update->value : $decision->decision->value;
            $state->last_decision_reason = $forced ? 'forced_repush' : $decision->reason;
            $state->last_decided_at = now();

            if (! $decision->decision->pushes() && ! $forced) {
                return $this->settle($target, $state, $decision);
            }

            return $this->lease($state, $settings, $state->synced_hash === null && ! $forced ? SyncAction::Create : SyncAction::Update);
        });
    }

    private function claimDeletion(ProductSyncState $state, SyncSettings $settings): PushClaim
    {
        $state->last_decision = SyncAction::Delete->value;
        $state->last_decision_reason = $state->source_deleted_at !== null ? 'deleted_in_erp' : 'missing_from_completed_scan';
        $state->last_decided_at = now();

        return $this->lease($state, $settings, SyncAction::Delete, $state->deletion_run_id);
    }

    private function lease(ProductSyncState $state, SyncSettings $settings, SyncAction $action, ?int $deletionRunId = null): PushClaim
    {
        $token = (string) Str::uuid();
        $state->lease_token = $token;
        $state->lease_expires_at = now()->addSeconds($settings->leaseSeconds);
        $state->workflow_status = ProductWorkflowStatus::Processing;
        $state->save();

        return new PushClaim($token, $state->desired_version, $state->source_hash, $state->desired_payload, $action, $deletionRunId);
    }

    /** Record a decision that pushes nothing. */
    private function settle(PushTarget $target, ProductSyncState $state, ProductSyncDecision $decision): UnclaimedReason
    {
        $state->workflow_status = match ($decision->decision) {
            SyncDecision::SkipUnchanged => ProductWorkflowStatus::Synced,
            SyncDecision::DeferUpdate => ProductWorkflowStatus::Deferred,
            default => ProductWorkflowStatus::Skipped,
        };
        $state->save();

        $this->logger->record($target->syncRunId, $target->sku, SyncAction::Skip, SyncLogStatus::Skipped,
            "{$decision->decision->value}: {$decision->reason}");

        return UnclaimedReason::Settled;
    }

    /**
     * The deletion is still justified, checked again under the lock:
     *  - explicit (the ERP reported the product deleted): the latest ERP read
     *    still says deleted and its run completed;
     *  - absence-based: its scan is a completed, fully validated full scan and
     *    the product has not been seen since.
     */
    private function deletionStillValid(ProductSyncState $state): bool
    {
        $run = $state->deletion_run_id ? SyncRun::find($state->deletion_run_id) : null;
        if ($run === null || $run->status !== SyncRunStatus::Completed || $state->synced_hash === null) {
            return false;
        }

        if ($run->type !== SyncRunType::Full) {
            // Any later ERP read that found the product cleared source_deleted_at.
            return $state->source_deleted_at !== null;
        }

        return $run->total_pages !== null && $run->pages_fetched === $run->total_pages
            && $run->expected_total !== null && $run->total_fetched === $run->expected_total
            && ($state->last_seen_run_id === null || $state->last_seen_run_id < $run->id);
    }
}
