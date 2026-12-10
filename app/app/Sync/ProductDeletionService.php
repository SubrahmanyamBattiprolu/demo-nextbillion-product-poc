<?php

namespace App\Sync;

use App\Enums\DeletionStatus;
use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Jobs\SyncProductJob;
use App\Models\IntegrationConfig;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Absence-based deletion.
 *
 * Gate (all required, checked again by the job before it deletes):
 *  - the run is a full scan with status completed;
 *  - it passed validation: every page fetched and total_fetched equals the
 *    total the ERP reported;
 *  - it is the newest completed full scan of its integration.
 *
 * Scope: product_sync_states of the run's integration that this integration
 * has pushed to the store (synced_hash set) and that are not tombstoned.
 * Products never created in the store (filtered out by create_policy) are
 * outside the scope.
 *
 * A product in scope that the run did not see (last_seen_run_id < run id) is:
 *  - already_pending: deletion already scheduled; never scheduled twice;
 *  - excluded "filtered": its latest change was held back by a filter
 *    (deferred) or it was skipped; left alone and reported;
 *  - excluded "in_progress": a job holds its lease right now; next scan decides;
 *  - otherwise a candidate.
 *
 * If deletion is disabled, or the candidates exceed the threshold, nothing is
 * scheduled: the run is set to disabled / deletion_review and a report is
 * written. Otherwise each candidate is scheduled (rows locked, rechecked) and
 * a SyncProductJob archives it in the store. Every decision is logged.
 *
 * Explicit deletion (evaluateExplicit): the ERP itself reported products
 * deleted, through the incremental change feed or a webhook. No snapshot is
 * needed; each product is rechecked under its lock (the recorded ERP deletion
 * is still the newest thing known about it) and again by the job. The same
 * count/percent threshold applies per run; for webhooks it applies to all
 * webhook deletions in a rolling window (webhooks.deletion_window_minutes).
 */
final class ProductDeletionService
{
    public function evaluate(SyncRun $run): DeletionStatus
    {
        $this->assertEligible($run);
        $config = $run->integrationConfig;
        $settings = SyncSettings::for($config);

        [$candidates, $excluded, $pending, $inScope] = $this->classify($config, $run);

        $status = match (true) {
            ! $settings->deletionEnabled => DeletionStatus::Disabled,
            $candidates === [] => DeletionStatus::NoCandidates,
            $settings->deletionThresholdExceeded(count($candidates), $inScope) => DeletionStatus::Review,
            default => DeletionStatus::Scheduled,
        };

        $jobs = DB::transaction(function () use ($run, $status, $candidates, $excluded, $pending) {
            foreach ($excluded as $sku => $reason) {
                SyncLogger::record($run->id, $sku, SyncAction::Delete, SyncLogStatus::Skipped, "Not deleted: {$reason}");
            }

            $jobs = $this->requeueLostDeletions($run, $pending);

            if ($status === DeletionStatus::Scheduled) {
                return [...$jobs, ...$this->schedule($run, $candidates)];
            }

            $reason = $status === DeletionStatus::Review
                ? 'Not deleted: threshold exceeded, held for review'
                : 'Not deleted: deletion is disabled';
            foreach ($candidates as $sku) {
                SyncLogger::record($run->id, $sku, SyncAction::Delete, SyncLogStatus::Skipped, $reason);
            }

            return $jobs;
        });

        $this->finishRun($run, $status, $candidates, $excluded, $pending, $inScope, $settings);

        foreach ($jobs as $job) {
            dispatch($job);
        }

        return $status;
    }

    /**
     * Deletions the ERP reported explicitly (change feed or webhook) for a
     * completed incremental or webhook run.
     *
     * @param  list<string>  $skus  products whose ERP deletion was recorded
     */
    public function evaluateExplicit(SyncRun $run, array $skus): DeletionStatus
    {
        if ($run->type === SyncRunType::Full || $run->status !== SyncRunStatus::Completed) {
            throw new RuntimeException("Run {$run->uuid} cannot drive explicit deletions.");
        }
        $config = $run->integrationConfig;
        $settings = SyncSettings::for($config);

        $states = ProductSyncState::where('integration_config_id', $config->id)->whereIn('sku', $skus)->orderBy('sku')->get();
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
        $inScope = ProductSyncState::where('integration_config_id', $config->id)
            ->whereNull('tombstoned_at')->whereNotNull('synced_hash')->count();

        // Webhook deletions arrive one by one: the threshold counts the whole
        // window, measured against the store as it was when the window began
        // (deletions already done in the window no longer count as in scope).
        $counted = count($candidates);
        if ($run->type === SyncRunType::Webhook) {
            $window = SyncRun::where('integration_config_id', $config->id)
                ->where('type', SyncRunType::Webhook)
                ->whereKeyNot($run->id)
                ->whereIn('deletion_status', [DeletionStatus::Scheduled, DeletionStatus::Approved])
                ->where('created_at', '>=', now()->subMinutes((int) config('product_sync.webhooks.deletion_window_minutes')));
            $counted += (int) (clone $window)->sum('deletion_candidates');
            $inScope += (int) (clone $window)->sum('deleted_count');
        }

        $status = match (true) {
            ! $settings->deletionEnabled => DeletionStatus::Disabled,
            $candidates === [] => DeletionStatus::NoCandidates,
            $settings->deletionThresholdExceeded($counted, $inScope) => DeletionStatus::Review,
            default => DeletionStatus::Scheduled,
        };

        $jobs = DB::transaction(function () use ($run, $status, $candidates, $excluded, $pending) {
            foreach ($excluded as $sku => $reason) {
                SyncLogger::record($run->id, $sku, SyncAction::Delete, SyncLogStatus::Skipped, "Not deleted: {$reason}");
            }
            $jobs = $this->requeueLostDeletions($run, $pending);
            if ($status === DeletionStatus::Scheduled) {
                return [...$jobs, ...$this->schedule($run, $candidates)];
            }
            $reason = $status === DeletionStatus::Review
                ? 'Not deleted: threshold exceeded, held for review'
                : 'Not deleted: deletion is disabled';
            foreach ($candidates as $sku) {
                SyncLogger::record($run->id, $sku, SyncAction::Delete, SyncLogStatus::Skipped, $reason);
            }

            return $jobs;
        });

        $this->finishRun($run, $status, $candidates, $excluded, $pending, $inScope, $settings, $counted);

        foreach ($jobs as $job) {
            dispatch($job);
        }

        return $status;
    }

    /**
     * Approve a run held in deletion_review: schedule the candidates it still
     * has. For a full scan this is refused unless the run is the newest
     * completed full scan, so an approval can never act on an outdated
     * snapshot. For explicit deletions, each product must still be deleted in
     * the ERP (checked under its lock).
     */
    public function approve(SyncRun $run): int
    {
        if ($run->deletion_status !== DeletionStatus::Review) {
            throw new RuntimeException("Run {$run->uuid} is not in deletion_review.");
        }

        if ($run->type === SyncRunType::Full) {
            $this->assertEligible($run);
            [$candidates] = $this->classify($run->integrationConfig, $run);
        } else {
            $candidates = array_column($run->deletion_report['candidates'] ?? [], 'sku');
        }

        $jobs = DB::transaction(fn () => $this->schedule($run, $candidates));

        $report = $run->deletion_report ?? [];
        $report['approved_at'] = now()->toIso8601String();
        $report['approved_count'] = count($jobs);
        $run->update(['deletion_status' => DeletionStatus::Approved, 'deletion_report' => $report]);
        $this->writeReport($run->fresh());

        foreach ($jobs as $job) {
            dispatch($job);
        }

        return count($jobs);
    }

    public function assertEligible(SyncRun $run): void
    {
        $reason = match (true) {
            $run->type !== SyncRunType::Full => 'not a full scan',
            $run->status !== SyncRunStatus::Completed => "scan status is {$run->status->value}",
            $run->total_pages === null || $run->pages_fetched !== $run->total_pages => 'not every page was fetched',
            $run->expected_total === null || $run->total_fetched !== $run->expected_total => 'product count does not match the ERP total',
            self::newestCompletedFullRunId($run->integration_config_id) !== $run->id => 'a newer completed scan exists',
            default => null,
        };

        if ($reason !== null) {
            throw new RuntimeException("Run {$run->uuid} cannot drive deletions: {$reason}.");
        }
    }

    public static function newestCompletedFullRunId(int $integrationConfigId): ?int
    {
        return SyncRun::where('integration_config_id', $integrationConfigId)
            ->where('type', SyncRunType::Full)
            ->where('status', SyncRunStatus::Completed)
            ->max('id');
    }

    /** @return array{0: list<string>, 1: array<string, string>, 2: list<string>, 3: int} */
    private function classify(IntegrationConfig $config, SyncRun $run): array
    {
        $scope = ProductSyncState::where('integration_config_id', $config->id)
            ->whereNull('tombstoned_at')
            ->whereNotNull('synced_hash');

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

        return [$candidates, $excluded, $pending, $inScope];
    }

    /** @return list<SyncProductJob> */
    private function schedule(SyncRun $run, array $skus): array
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
                SyncLogger::record($run->id, $state->sku, SyncAction::Delete, SyncLogStatus::Skipped,
                    'Not deleted: state changed before scheduling');

                continue;
            }

            $state->deletion_requested_at = $now;
            $state->deletion_run_id = $run->id;
            if (! $state->leaseActive()) {
                $state->workflow_status = ProductWorkflowStatus::PendingDeletion;
            }
            $state->failed_attempts = 0;
            $queued = $this->queueFresh($state);
            $state->queued_at = $now;
            $state->save();

            SyncLogger::record($run->id, $state->sku, SyncAction::Delete, SyncLogStatus::Pending, $explicit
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
     * @return list<SyncProductJob>
     */
    private function requeueLostDeletions(SyncRun $run, array $skus): array
    {
        $jobs = [];
        $cooldown = now()->subMinutes((int) config('product_sync.failed_cooldown_minutes'));
        $settings = SyncSettings::for($run->integrationConfig);

        $states = ProductSyncState::where('integration_config_id', $run->integration_config_id)
            ->whereIn('sku', $skus)->orderBy('id')->lockForUpdate()->get();

        foreach ($states as $state) {
            $coolingDown = $state->workflow_status === ProductWorkflowStatus::Failed && $state->last_failed_at?->gt($cooldown);
            if ($this->queueFresh($state) || $state->leaseActive() || $coolingDown || $state->needsManualRetry($settings)) {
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

    private function queueFresh(ProductSyncState $state): bool
    {
        return $state->queued_at !== null
            && $state->queued_at->gt(now()->subMinutes((int) config('product_sync.queued_stale_minutes')));
    }

    private function finishRun(SyncRun $run, DeletionStatus $status, array $candidates, array $excluded, array $pending, int $inScope, SyncSettings $settings, ?int $counted = null): void
    {
        $states = ProductSyncState::where('integration_config_id', $run->integration_config_id)
            ->whereIn('sku', [...$candidates, ...array_keys($excluded), ...$pending])
            ->with('lastSeenRun:id,uuid')
            ->get()
            ->keyBy('sku');

        $describe = fn (string $sku) => [
            'sku' => $sku,
            'erp_product_id' => $states[$sku]->erp_product_id ?? null,
            'ecommerce_product_id' => $states[$sku]->ecommerce_product_id ?? null,
            'workflow_status' => $states[$sku]->workflow_status->value ?? null,
            'last_seen_at' => $states[$sku]->last_seen_at?->toIso8601String(),
            'last_seen_run' => $states[$sku]->lastSeenRun?->uuid,
        ];

        $report = [
            'run' => $run->uuid,
            'integration' => $run->integrationConfig->slug,
            'generated_at' => now()->toIso8601String(),
            'decision' => $status->value,
            'source' => $run->type === SyncRunType::Full ? 'absent_from_full_scan' : "deleted_in_erp ({$run->type->value})",
            'snapshot' => ['pages' => $run->pages_fetched, 'products' => $run->total_fetched, 'erp_total' => $run->expected_total],
            'in_scope' => $inScope,
            'threshold' => [
                'enabled' => $settings->deletionEnabled,
                'max_count' => $settings->deletionMaxCount,
                'max_percent' => $settings->deletionMaxPercent,
                'counted' => $counted ?? count($candidates),
                'candidate_percent' => $inScope > 0 ? round(($counted ?? count($candidates)) * 100 / $inScope, 2) : 0,
            ],
            'candidates' => array_map($describe, $candidates),
            'excluded' => array_map(fn ($sku) => [...$describe($sku), 'reason' => $excluded[$sku]], array_keys($excluded)),
            'already_pending' => array_map($describe, $pending),
        ];

        $run->update([
            'deletion_status' => $status,
            'deletion_candidates' => count($candidates),
            'deletion_report' => $report,
        ]);

        if ($candidates !== [] || $excluded !== [] || $pending !== []) {
            $this->writeReport($run->fresh());
        }
    }

    public static function reportPath(SyncRun $run): string
    {
        return trim((string) config('product_sync.deletion.report_directory'), '/')."/{$run->uuid}-deletions.json";
    }

    private function writeReport(SyncRun $run): void
    {
        Storage::disk(config('product_sync.deletion.report_disk'))->put(
            self::reportPath($run),
            json_encode($run->deletion_report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
