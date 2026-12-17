<?php

namespace App\Sync\Push;

use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\Contracts\SyncQueue;
use App\Sync\Exceptions\RetryableSyncException;
use App\Sync\Exceptions\SyncPushException;
use App\Sync\Store\PushResult;
use App\Sync\SyncLogger;
use App\Sync\SyncSettings;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Records the result of a push on the product, each in one short transaction
 * with the row locked, and only while the push still holds the lease. See
 * ProductPushService for the whole flow.
 */
final class PushResultRecorder
{
    public function __construct(
        private readonly SyncLogger $logger,
        private readonly SyncQueue $queue,
    ) {}

    /** @param  array<string, mixed>  $payload  data sent to the store */
    public function completePush(PushTarget $target, PushClaim $claim, PushResult $result, array $payload): void
    {
        $redispatch = DB::transaction(function () use ($target, $claim, $result, $payload) {
            $state = $target->lockState();
            $action = $result->created() ? SyncAction::Create : SyncAction::Update;

            if ($state === null || $state->lease_token !== $claim->token) {
                $this->logger->record($target->syncRunId, $target->sku, $action, SyncLogStatus::Failed,
                    "Lease lost before completion; pushed version {$claim->version} not recorded as synced. Forcing a re-push.",
                    $result->httpStatus, request: $payload, response: $result->responseBody);

                if ($state === null) {
                    return null;
                }
                $state->queued_at = now();
                $state->save();

                return $target->newJob($state, forcePush: true);
            }

            if ($state->synced_version === null || $claim->version > $state->synced_version) {
                $state->synced_hash = $claim->hash;
                $state->synced_version = $claim->version;
                $state->synced_at = now();
            }
            $state->ecommerce_product_id = $result->remoteId ?? $state->ecommerce_product_id;
            $state->failed_attempts = 0;
            $state->retry_rounds = 0;
            $state->last_error = null;
            $state->last_failed_at = null;
            $state->lease_token = null;
            $state->lease_expires_at = null;

            $redispatch = null;
            if ($state->deletion_requested_at !== null) {
                // A deletion was scheduled while this update was in flight: run it next.
                $state->workflow_status = ProductWorkflowStatus::PendingDeletion;
                if ($state->queued_at === null) {
                    $state->queued_at = now();
                    $redispatch = $target->newJob($state, $state->deletion_run_id);
                }
            } elseif (! $state->hasPendingChanges()) {
                $state->workflow_status = ProductWorkflowStatus::Synced;
            } else {
                // The ERP changed during the push. Make sure a job will pick it up.
                $state->workflow_status = ProductWorkflowStatus::Queued;
                if ($state->queued_at === null) {
                    $state->queued_at = now();
                    $redispatch = $target->newJob($state);
                }
            }
            $state->save();

            $this->logger->record($target->syncRunId, $target->sku, $action, SyncLogStatus::Success,
                "{$result->operation->value} version {$claim->version}", $result->httpStatus,
                request: $payload, response: $result->responseBody);
            SyncRun::whereKey($target->syncRunId)->increment($result->created() ? 'created_count' : 'updated_count');

            return $redispatch;
        });

        if ($redispatch !== null) {
            $this->queue->pushProduct($redispatch);
        }
    }

    public function completeDeletion(PushTarget $target, PushClaim $claim, PushResult $result): void
    {
        $redispatch = DB::transaction(function () use ($target, $claim, $result) {
            $state = $target->lockState();

            if ($state === null || $state->lease_token !== $claim->token) {
                $this->logger->record($target->syncRunId, $target->sku, SyncAction::Delete, SyncLogStatus::Failed,
                    'Lease lost before completion; deletion not recorded. Re-evaluating.', $result->httpStatus);
                if ($state === null) {
                    return null;
                }
                $state->queued_at = now();
                $state->save();

                return $target->newJob($state);
            }

            $state->lease_token = null;
            $state->lease_expires_at = null;
            $state->failed_attempts = 0;
            $state->retry_rounds = 0;
            $state->last_error = null;
            $state->last_failed_at = null;
            // Whatever happens next, the store copy is archived now.
            $state->synced_hash = null;
            $state->synced_version = null;

            if ($state->deletion_requested_at === null || $state->deletion_run_id !== $claim->deletionRunId) {
                // The product reappeared while it was being archived: restore it.
                $state->workflow_status = ProductWorkflowStatus::Queued;
                $state->queued_at = now();
                $state->save();
                $this->logger->record($target->syncRunId, $target->sku, SyncAction::Delete, SyncLogStatus::Success,
                    "{$result->operation->value}, but the deletion was cancelled meanwhile; restoring", $result->httpStatus);

                return $target->newJob($state);
            }

            $state->tombstoned_at = now();
            $state->deletion_requested_at = null;
            $state->workflow_status = ProductWorkflowStatus::Deleted;
            $state->queued_at = null;
            $state->save();

            $this->logger->record($target->syncRunId, $target->sku, SyncAction::Delete, SyncLogStatus::Success,
                "{$result->operation->value}; tombstoned", $result->httpStatus, response: $result->responseBody);
            SyncRun::whereKey($claim->deletionRunId)->increment('deleted_count');

            return null;
        });

        if ($redispatch !== null) {
            $this->queue->pushProduct($redispatch);
        }
    }

    /** @param  array<string, mixed>  $payload  data sent to the store */
    public function recordFailure(PushTarget $target, PushClaim $claim, SyncPushException $e, array $payload, SyncSettings $settings): PushOutcome
    {
        $retryable = $e instanceof RetryableSyncException;

        return DB::transaction(function () use ($target, $claim, $e, $payload, $settings, $retryable) {
            $state = $target->lockState();

            if ($state === null || $state->lease_token !== $claim->token) {
                $this->logger->record($target->syncRunId, $target->sku, $claim->action, SyncLogStatus::Failed,
                    'Lease lost; failure not recorded on the product: '.$e->getMessage(), $e->httpStatus);

                return PushOutcome::done();
            }

            $state->lease_token = null;
            $state->lease_expires_at = null;
            $state->failed_attempts++;
            $state->last_error = mb_substr($e->getMessage(), 0, ProductSyncState::MAX_ERROR_LENGTH);
            $state->last_failed_at = now();

            $exhausted = ! $retryable || $state->failed_attempts >= $settings->maxAttempts;
            $state->workflow_status = $exhausted ? ProductWorkflowStatus::Failed : ProductWorkflowStatus::Retrying;
            if (! $retryable) {
                // The store rejected this data; resending the same data cannot
                // succeed, so no automatic rounds. An ERP change resets this.
                $state->retry_rounds = max($state->retry_rounds, $settings->maxRetryRounds);
            }
            // While this job waits to retry it counts as the queued job (coalescing).
            $state->queued_at = $exhausted ? null : now();
            $state->save();

            $manual = $exhausted && $state->needsManualRetry($settings)
                ? '. Automatic retries used up; waits for an ERP change or product-sync:retry-failed --force'
                : '';
            $this->logger->record($target->syncRunId, $target->sku, $claim->action, SyncLogStatus::Failed,
                ($exhausted ? 'Gave up: ' : 'Will retry: ').$e->getMessage()." (failure {$state->failed_attempts} of {$settings->maxAttempts}){$manual}",
                $e->httpStatus, request: $payload, response: $e->responseBody);

            if ($exhausted) {
                SyncRun::whereKey($target->syncRunId)->increment('failed_count');

                return PushOutcome::failed($e);
            }

            return PushOutcome::retryAfter($settings->backoffSeconds($state->failed_attempts));
        });
    }

    /** Give the product back after an unexpected error; the job is retried by the queue. */
    public function releaseLease(PushTarget $target, string $token): void
    {
        DB::transaction(function () use ($target, $token) {
            $state = $target->lockState();
            if ($state !== null && $state->lease_token === $token) {
                $state->lease_token = null;
                $state->lease_expires_at = null;
                $state->queued_at = now();
                $state->save();
            }
        });
    }

    /** Record that the job failed for good. */
    public function recordJobFailure(PushTarget $target, Throwable $e): void
    {
        if ($e instanceof SyncPushException) {
            return; // already recorded by recordFailure()
        }

        DB::transaction(function () use ($target, $e) {
            $state = $target->lockState();
            if ($state === null) {
                return;
            }
            // A lease, if any, is left to expire: it may belong to another job.
            if (! $state->leaseActive()) {
                $state->workflow_status = ProductWorkflowStatus::Failed;
                $state->queued_at = null;
            }
            $state->last_error = mb_substr('Job failed: '.$e->getMessage(), 0, ProductSyncState::MAX_ERROR_LENGTH);
            $state->last_failed_at = now();
            $state->save();

            if (SyncRun::whereKey($target->syncRunId)->exists()) {
                $this->logger->record($target->syncRunId, $target->sku, SyncAction::Update, SyncLogStatus::Failed,
                    'Job failed: '.$e->getMessage());
                SyncRun::whereKey($target->syncRunId)->increment('failed_count');
            }
        });
    }
}
