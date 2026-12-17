<?php

namespace App\Sync\Retry;

use App\Enums\ProductWorkflowStatus;
use App\Models\ProductSyncState;
use Illuminate\Support\Carbon;

/** When a product that still needs work may be given a new job. */
final class RequeuePolicy
{
    /** A job is already queued, recently enough not to be considered lost. */
    public function alreadyQueued(ProductSyncState $state): bool
    {
        return $state->queued_at !== null
            && $state->queued_at->gt(now()->subMinutes((int) config('product_sync.queued_stale_minutes')));
    }

    /** It failed too recently to be retried automatically. */
    public function coolingDown(ProductSyncState $state): bool
    {
        return $state->workflow_status === ProductWorkflowStatus::Failed
            && $state->last_failed_at !== null
            && $state->last_failed_at->gt($this->cooldownCutoff());
    }

    /** Failures at or before this moment have cooled down. */
    public function cooldownCutoff(): Carbon
    {
        return now()->subMinutes((int) config('product_sync.failed_cooldown_minutes'));
    }
}
