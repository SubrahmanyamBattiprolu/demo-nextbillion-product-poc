<?php

namespace App\Jobs;

use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Models\IntegrationConfig;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\Clients\EcommerceProductClient;
use App\Sync\Clients\PushResult;
use App\Sync\Decisions\SyncDecision;
use App\Sync\Exceptions\RetryableSyncException;
use App\Sync\Exceptions\SyncPushException;
use App\Sync\Filtering\ProductFilterService;
use App\Sync\Mapping\EcommerceProductMapper;
use App\Sync\SyncLogger;
use App\Sync\SyncSettings;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pushes one product (integration + SKU) to the store.
 *
 * The job carries only identifiers. When it runs it re-reads the latest
 * desired state from product_sync_states, so a queued job always pushes the
 * newest ERP data and re-applies the filters to it.
 *
 *  1. Claim (short transaction, row locked): if another job holds the lease,
 *     release this job and try later (not counted as a failure). Otherwise
 *     decide; if nothing needs pushing, record the outcome and stop; else
 *     take the lease and note the version and hash being pushed.
 *  2. Push over HTTP. No transaction is open.
 *  3. Complete (short transaction, row locked): only if this job still holds
 *     the lease, and only moving forward: synced_hash/synced_version are set
 *     only if the pushed version is newer than the synced one. If the source
 *     changed during the push, the product stays pending and is queued again.
 *     If the lease was lost, nothing is recorded as synced; a forced re-push
 *     of the latest state is queued instead.
 *
 * Retries: timeouts, 408, 429 and 5xx are retried with exponential backoff
 * up to max_attempts failures per product (counted in the database, reset on
 * success or when the ERP data changes); other 4xx fail at once.
 */
class SyncProductJob implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    public bool $failOnTimeout = true;

    public int $maxExceptions;

    public function __construct(
        public int $integrationConfigId,
        public string $sku,
        /** desired_version when queued; for logging only, the job always uses the latest. */
        public int $enqueuedVersion,
        public int $syncRunId,
        /** Push even if unchanged (after a lost lease the store may hold an older write). */
        public bool $forcePush = false,
    ) {
        $this->timeout = SyncSettings::for()->jobTimeoutSeconds;
        $this->maxExceptions = max(1, (int) config('product_sync.job.max_exceptions'));
        $this->onQueue(config('product_sync.queue'));
    }

    /** Bounds the job overall, including waiting for leases. Attempts are bounded by maxExceptions and max_attempts. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes((int) config('product_sync.job.retry_until_minutes'));
    }

    /** Backoff for unexpected exceptions (pushes manage their own backoff). */
    public function backoff(): array
    {
        $settings = SyncSettings::for();

        return array_map(fn (int $n) => $settings->backoffSeconds($n), range(1, $this->maxExceptions));
    }

    public function handle(ProductFilterService $filter, EcommerceProductClient $store): void
    {
        $config = IntegrationConfig::find($this->integrationConfigId);
        if ($config === null) {
            return;
        }
        $settings = SyncSettings::for($config);

        $claim = $this->claim($config, $filter, $settings);

        if ($claim === 'busy') {
            $this->release($settings->leaseWaitSeconds);

            return;
        }
        if (! is_array($claim)) {
            return; // missing or settled without a push
        }

        $payload = $claim['action'] === 'delete'
            ? ['status' => 'archived']
            : EcommerceProductMapper::fromErp($claim['payload']);

        try {
            $result = $store->push($config->ecommerce_base_url, $claim['action'], $this->sku, $payload, $settings);
        } catch (SyncPushException $e) {
            $this->recordFailure($claim, $e, $payload, $settings);

            return;
        } catch (Throwable $e) {
            $this->releaseLease($claim['token']);

            throw $e;
        }

        $claim['action'] === 'delete'
            ? $this->completeDeletion($claim, $result)
            : $this->complete($claim, $result, $payload);
    }

    /**
     * @return 'missing'|'busy'|'settled'|array{token: string, version: int, hash: string, payload: array, action: string}
     */
    private function claim(IntegrationConfig $config, ProductFilterService $filter, SyncSettings $settings): string|array
    {
        return DB::transaction(function () use ($config, $filter, $settings) {
            $state = $this->lockState();

            if ($state === null || $state->desired_payload === null) {
                return 'missing';
            }
            if ($state->leaseActive()) {
                return 'busy';
            }

            // This job takes over the queue marker; changes from now on queue a new job.
            $state->queued_at = null;

            if ($state->tombstoned_at !== null) {
                $state->save();
                SyncLogger::record($this->syncRunId, $this->sku, SyncAction::Skip, SyncLogStatus::Skipped, 'Already deleted (tombstoned)');

                return 'settled';
            }

            if ($state->deletion_requested_at !== null) {
                if ($this->deletionStillValid($state)) {
                    $token = (string) Str::uuid();
                    $state->lease_token = $token;
                    $state->lease_expires_at = now()->addSeconds($settings->leaseSeconds);
                    $state->workflow_status = ProductWorkflowStatus::Processing;
                    $state->last_decision = SyncAction::Delete->value;
                    $state->last_decision_reason = $state->source_deleted_at !== null ? 'deleted_in_erp' : 'missing_from_completed_scan';
                    $state->last_decided_at = now();
                    $state->save();

                    return [
                        'token' => $token,
                        'version' => $state->desired_version,
                        'hash' => $state->source_hash,
                        'payload' => $state->desired_payload,
                        'action' => 'delete',
                        'deletion_run_id' => $state->deletion_run_id,
                    ];
                }

                $state->deletion_requested_at = null;
                $state->deletion_run_id = null;
                SyncLogger::record($this->syncRunId, $this->sku, SyncAction::Delete, SyncLogStatus::Skipped,
                    'Deletion cancelled: the snapshot no longer justifies it');
            }

            $decision = $filter->decide($state->desired_payload, $state->source_hash, $state->synced_hash, $config->filterConfig());
            $forced = $this->forcePush && $decision->decision === SyncDecision::SkipUnchanged;

            $state->last_decision = $forced ? SyncDecision::Update->value : $decision->decision->value;
            $state->last_decision_reason = $forced ? 'forced_repush' : $decision->reason;
            $state->last_decided_at = now();

            if (! $decision->decision->pushes() && ! $forced) {
                $state->workflow_status = match ($decision->decision) {
                    SyncDecision::SkipUnchanged => ProductWorkflowStatus::Synced,
                    SyncDecision::DeferUpdate => ProductWorkflowStatus::Deferred,
                    default => ProductWorkflowStatus::Skipped,
                };
                $state->save();

                SyncLogger::record($this->syncRunId, $this->sku, SyncAction::Skip, SyncLogStatus::Skipped,
                    "{$decision->decision->value}: {$decision->reason}");

                return 'settled';
            }

            $token = (string) Str::uuid();
            $state->lease_token = $token;
            $state->lease_expires_at = now()->addSeconds($settings->leaseSeconds);
            $state->workflow_status = ProductWorkflowStatus::Processing;
            $state->save();

            return [
                'token' => $token,
                'version' => $state->desired_version,
                'hash' => $state->source_hash,
                'payload' => $state->desired_payload,
                'action' => $state->synced_hash === null && ! $forced ? 'create' : 'update',
            ];
        });
    }

    private function complete(array $claim, PushResult $result, array $payload): void
    {
        $redispatch = DB::transaction(function () use ($claim, $result, $payload) {
            $state = $this->lockState();
            $action = $result->created() ? SyncAction::Create : SyncAction::Update;

            if ($state === null || $state->lease_token !== $claim['token']) {
                SyncLogger::record($this->syncRunId, $this->sku, $action, SyncLogStatus::Failed,
                    "Lease lost before completion; pushed version {$claim['version']} not recorded as synced. Forcing a re-push.",
                    $result->httpStatus, request: $payload, response: $result->responseBody);

                if ($state === null) {
                    return null;
                }
                $state->queued_at = now();
                $state->save();

                return new self($this->integrationConfigId, $this->sku, $state->desired_version, $this->syncRunId, forcePush: true);
            }

            if ($state->synced_version === null || $claim['version'] > $state->synced_version) {
                $state->synced_hash = $claim['hash'];
                $state->synced_version = $claim['version'];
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
                    $redispatch = new self($this->integrationConfigId, $this->sku, $state->desired_version, $state->deletion_run_id ?? $this->syncRunId);
                }
            } elseif (! $state->hasPendingChanges()) {
                $state->workflow_status = ProductWorkflowStatus::Synced;
            } else {
                // The ERP changed during the push. Make sure a job will pick it up.
                $state->workflow_status = ProductWorkflowStatus::Queued;
                if ($state->queued_at === null) {
                    $state->queued_at = now();
                    $redispatch = new self($this->integrationConfigId, $this->sku, $state->desired_version, $this->syncRunId);
                }
            }
            $state->save();

            SyncLogger::record($this->syncRunId, $this->sku, $action, SyncLogStatus::Success,
                "{$result->operation} version {$claim['version']}", $result->httpStatus,
                request: $payload, response: $result->responseBody);
            SyncRun::whereKey($this->syncRunId)->increment($result->created() ? 'created_count' : 'updated_count');

            return $redispatch;
        });

        if ($redispatch !== null) {
            dispatch($redispatch);
        }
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

    private function completeDeletion(array $claim, PushResult $result): void
    {
        $redispatch = DB::transaction(function () use ($claim, $result) {
            $state = $this->lockState();

            if ($state === null || $state->lease_token !== $claim['token']) {
                SyncLogger::record($this->syncRunId, $this->sku, SyncAction::Delete, SyncLogStatus::Failed,
                    'Lease lost before completion; deletion not recorded. Re-evaluating.', $result->httpStatus);
                if ($state === null) {
                    return null;
                }
                $state->queued_at = now();
                $state->save();

                return new self($this->integrationConfigId, $this->sku, $state->desired_version, $this->syncRunId);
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

            if ($state->deletion_requested_at === null || $state->deletion_run_id !== $claim['deletion_run_id']) {
                // The product reappeared while it was being archived: restore it.
                $state->workflow_status = ProductWorkflowStatus::Queued;
                $state->queued_at = now();
                $state->save();
                SyncLogger::record($this->syncRunId, $this->sku, SyncAction::Delete, SyncLogStatus::Success,
                    "{$result->operation}, but the deletion was cancelled meanwhile; restoring", $result->httpStatus);

                return new self($this->integrationConfigId, $this->sku, $state->desired_version, $this->syncRunId);
            }

            $state->tombstoned_at = now();
            $state->deletion_requested_at = null;
            $state->workflow_status = ProductWorkflowStatus::Deleted;
            $state->queued_at = null;
            $state->save();

            SyncLogger::record($this->syncRunId, $this->sku, SyncAction::Delete, SyncLogStatus::Success,
                "{$result->operation}; tombstoned", $result->httpStatus, response: $result->responseBody);
            SyncRun::whereKey($claim['deletion_run_id'])->increment('deleted_count');

            return null;
        });

        if ($redispatch !== null) {
            dispatch($redispatch);
        }
    }

    private function recordFailure(array $claim, SyncPushException $e, array $payload, SyncSettings $settings): void
    {
        $retryable = $e instanceof RetryableSyncException;

        $outcome = DB::transaction(function () use ($claim, $e, $payload, $settings, $retryable) {
            $state = $this->lockState();
            $action = match ($claim['action']) {
                'create' => SyncAction::Create,
                'delete' => SyncAction::Delete,
                default => SyncAction::Update,
            };

            if ($state === null || $state->lease_token !== $claim['token']) {
                SyncLogger::record($this->syncRunId, $this->sku, $action, SyncLogStatus::Failed,
                    'Lease lost; failure not recorded on the product: '.$e->getMessage(), $e->httpStatus);

                return ['lost'];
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
            SyncLogger::record($this->syncRunId, $this->sku, $action, SyncLogStatus::Failed,
                ($exhausted ? 'Gave up: ' : 'Will retry: ').$e->getMessage()." (failure {$state->failed_attempts} of {$settings->maxAttempts}){$manual}",
                $e->httpStatus, request: $payload, response: $e->responseBody);

            if ($exhausted) {
                SyncRun::whereKey($this->syncRunId)->increment('failed_count');

                return ['failed'];
            }

            return ['retry', $settings->backoffSeconds($state->failed_attempts)];
        });

        match ($outcome[0]) {
            'retry' => $this->release($outcome[1]),
            'failed' => $this->fail($e),
            default => null,
        };
    }

    private function releaseLease(string $token): void
    {
        DB::transaction(function () use ($token) {
            $state = $this->lockState();
            if ($state !== null && $state->lease_token === $token) {
                $state->lease_token = null;
                $state->lease_expires_at = null;
                $state->queued_at = now();
                $state->save();
            }
        });
    }

    /** Called by the queue when the job fails for good (also after $this->fail()). */
    public function failed(Throwable $e): void
    {
        if ($e instanceof SyncPushException) {
            return; // already recorded by recordFailure()
        }

        DB::transaction(function () use ($e) {
            $state = $this->lockState();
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

            if (SyncRun::whereKey($this->syncRunId)->exists()) {
                SyncLogger::record($this->syncRunId, $this->sku, SyncAction::Update, SyncLogStatus::Failed,
                    'Job failed: '.$e->getMessage());
                SyncRun::whereKey($this->syncRunId)->increment('failed_count');
            }
        });
    }

    private function lockState(): ?ProductSyncState
    {
        return ProductSyncState::where('integration_config_id', $this->integrationConfigId)
            ->where('sku', $this->sku)
            ->lockForUpdate()
            ->first();
    }
}
