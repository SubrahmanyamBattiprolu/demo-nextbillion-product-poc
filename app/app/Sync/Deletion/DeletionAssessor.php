<?php

namespace App\Sync\Deletion;

use App\Enums\DeletionStatus;
use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncRunType;
use App\Models\ProductSyncState;
use App\Models\SyncRun;

/** Sorts the products a run could delete into candidates, exclusions and pending deletions. */
final class DeletionAssessor
{
    /** Products in scope that the full scan did not see. */
    public function absent(SyncRun $run): DeletionAssessment
    {
        $scope = ProductSyncState::inStore($run->integration_config_id);

        $inScope = (clone $scope)->count();
        $absent = (clone $scope)
            ->where(fn ($q) => $q->whereNull('last_seen_run_id')->orWhere('last_seen_run_id', '<', $run->id))
            ->orderBy('sku')
            ->get();

        $candidates = [];
        $excluded = [];
        $pending = [];
        foreach ($absent as $state) {
            if ($state->deletion_requested_at !== null) {
                $pending[] = $state->sku;
            } elseif (in_array($state->workflow_status, [ProductWorkflowStatus::Deferred, ProductWorkflowStatus::Skipped], true)) {
                $excluded[$state->sku] = "filtered ({$state->workflow_status->value})";
            } elseif ($state->leaseActive()) {
                $excluded[$state->sku] = 'in_progress (a job holds the product)';
            } else {
                $candidates[] = $state->sku;
            }
        }

        return new DeletionAssessment($candidates, $excluded, $pending, $inScope, count($candidates));
    }

    /** @param  list<string>  $skus  products the ERP reported deleted */
    public function reported(SyncRun $run, array $skus): DeletionAssessment
    {
        $configId = $run->integration_config_id;
        $states = ProductSyncState::where('integration_config_id', $configId)->whereIn('sku', $skus)->orderBy('sku')->get();

        $candidates = [];
        $excluded = [];
        $pending = [];
        foreach ($states as $state) {
            if ($state->tombstoned_at !== null || $state->synced_hash === null) {
                $excluded[$state->sku] = 'not in the store';
            } elseif ($state->deletion_requested_at !== null) {
                $pending[] = $state->sku;
            } else {
                $candidates[] = $state->sku;
            }
        }
        $inScope = ProductSyncState::inStore($configId)->count();

        // Webhook deletions arrive one by one: the threshold counts the whole
        // window, measured against the store as it was when the window began
        // (deletions already done in the window no longer count as in scope).
        $counted = count($candidates);
        if ($run->type === SyncRunType::Webhook) {
            $window = SyncRun::where('integration_config_id', $configId)
                ->where('type', SyncRunType::Webhook)
                ->whereKeyNot($run->id)
                ->whereIn('deletion_status', [DeletionStatus::Scheduled, DeletionStatus::Approved])
                ->where('created_at', '>=', now()->subMinutes((int) config('product_sync.webhooks.deletion_window_minutes')));
            $counted += (int) (clone $window)->sum('deletion_candidates');
            $inScope += (int) (clone $window)->sum('deleted_count');
        }

        return new DeletionAssessment($candidates, $excluded, $pending, $inScope, $counted);
    }
}
