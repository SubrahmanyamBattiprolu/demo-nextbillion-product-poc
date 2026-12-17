<?php

namespace App\Sync\Retry;

use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Jobs\SyncProductJob;
use App\Models\IntegrationConfig;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\Contracts\SyncQueue;
use App\Sync\SyncLogger;
use App\Sync\SyncSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Re-queues products whose sync failed for good (workflow_status = failed).
 *
 * Eligible: failed, not tombstoned, has ERP data, no job holds it, and, unless
 * forced, its last failure is older than failed_cooldown_minutes and it has
 * automatic retry rounds left (retry.max_automatic_rounds). A failed pending
 * deletion is retried as a deletion (the job rechecks it first). Each retry
 * gets a fresh failure budget; an automatic one uses up a round, a forced one
 * does not. Retried jobs are grouped under a sync_runs row of type "retry".
 */
final class ProductRetryService
{
    public function __construct(
        private readonly SyncLogger $logger,
        private readonly RequeuePolicy $requeue,
        private readonly SyncQueue $queue,
    ) {}

    /**
     * @param  list<string>  $skus  only these SKUs; empty = all
     * @return list<string> eligible SKUs
     */
    public function eligible(IntegrationConfig $config, array $skus = [], bool $force = false): array
    {
        return $this->query($config, $skus, $force)->get()
            ->reject(fn (ProductSyncState $s) => $s->leaseActive())
            ->pluck('sku')->values()->all();
    }

    /**
     * Failed products whose automatic retries are used up: they wait for an
     * ERP change or a forced retry.
     *
     * @return list<string>
     */
    public function needingManualRetry(IntegrationConfig $config): array
    {
        return ProductSyncState::where('integration_config_id', $config->id)
            ->where('workflow_status', ProductWorkflowStatus::Failed)
            ->whereNull('tombstoned_at')
            ->where('retry_rounds', '>=', SyncSettings::for($config)->maxRetryRounds)
            ->orderBy('sku')->pluck('sku')->all();
    }

    /**
     * @param  list<string>  $skus  only these SKUs; empty = all
     * @return array{run: ?SyncRun, skus: list<string>}
     */
    public function retry(IntegrationConfig $config, array $skus = [], bool $force = false): array
    {
        $eligible = $this->eligible($config, $skus, $force);
        if ($eligible === []) {
            return ['run' => null, 'skus' => []];
        }

        $run = SyncRun::create([
            'integration_config_id' => $config->id,
            'type' => SyncRunType::Retry,
            'status' => SyncRunStatus::Running,
            'started_at' => now(),
            'heartbeat_at' => now(),
        ]);

        [$jobs, $queued] = DB::transaction(function () use ($config, $eligible, $force, $run) {
            $jobs = [];
            $queued = [];
            $states = $this->query($config, $eligible, $force)->orderBy('id')->lockForUpdate()->get();

            foreach ($states as $state) {
                if ($state->leaseActive()) {
                    continue;
                }
                $state->failed_attempts = 0;
                if (! $force) {
                    $state->retry_rounds++;
                }
                $state->last_error = null;
                $state->queued_at = now();
                $state->workflow_status = $state->deletion_requested_at !== null
                    ? ProductWorkflowStatus::PendingDeletion
                    : ProductWorkflowStatus::Queued;
                $state->save();

                $action = $state->deletion_requested_at !== null ? SyncAction::Delete : SyncAction::Update;
                $this->logger->record($run->id, $state->sku, $action, SyncLogStatus::Pending,
                    'Retry requested'.($force ? ' (forced)' : ''));

                // A pending deletion keeps its own run, which the job validates.
                $jobs[] = new SyncProductJob($config->id, $state->sku, $state->desired_version, $state->deletion_run_id ?? $run->id);
                $queued[] = $state->sku;
            }

            return [$jobs, $queued];
        });

        $run->update([
            'status' => SyncRunStatus::Completed,
            'finished_at' => now(),
            'queued_count' => count($queued),
        ]);

        foreach ($jobs as $job) {
            $this->queue->pushProduct($job);
        }

        return ['run' => $run->fresh(), 'skus' => $queued];
    }

    private function query(IntegrationConfig $config, array $skus, bool $force): Builder
    {
        return ProductSyncState::where('integration_config_id', $config->id)
            ->where('workflow_status', ProductWorkflowStatus::Failed)
            ->whereNull('tombstoned_at')
            ->whereNotNull('desired_payload')
            ->when($skus !== [], fn ($q) => $q->whereIn('sku', $skus))
            ->when(! $force, fn ($q) => $q
                ->where('retry_rounds', '<', SyncSettings::for($config)->maxRetryRounds)
                ->where(fn ($q) => $q
                    ->whereNull('last_failed_at')
                    ->orWhere('last_failed_at', '<=', $this->requeue->cooldownCutoff())));
    }
}
