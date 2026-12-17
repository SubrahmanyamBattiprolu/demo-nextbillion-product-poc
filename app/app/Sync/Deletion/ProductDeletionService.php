<?php

namespace App\Sync\Deletion;

use App\Enums\DeletionStatus;
use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Jobs\SyncProductJob;
use App\Models\SyncRun;
use App\Sync\Contracts\SyncQueue;
use App\Sync\Exceptions\DeletionNotAllowed;
use App\Sync\SyncLogger;
use App\Sync\SyncSettings;
use Illuminate\Support\Facades\DB;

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
    public function __construct(
        private readonly DeletionAssessor $assessor,
        private readonly DeletionScheduler $scheduler,
        private readonly SyncLogger $logger,
        private readonly DeletionReporter $reporter,
        private readonly SyncQueue $queue,
    ) {}

    /** @throws DeletionNotAllowed */
    public function evaluate(SyncRun $run): DeletionStatus
    {
        $this->assertEligible($run);

        return $this->apply($run, $this->assessor->absent($run));
    }

    /**
     * Deletions the ERP reported explicitly (change feed or webhook) for a
     * completed incremental or webhook run.
     *
     * @param  list<string>  $skus  products whose ERP deletion was recorded
     *
     * @throws DeletionNotAllowed
     */
    public function evaluateExplicit(SyncRun $run, array $skus): DeletionStatus
    {
        if ($run->type === SyncRunType::Full || $run->status !== SyncRunStatus::Completed) {
            throw DeletionNotAllowed::notExplicit($run);
        }

        return $this->apply($run, $this->assessor->reported($run, $skus));
    }

    /**
     * Approve a run held in deletion_review: schedule the candidates it still
     * has. For a full scan this is refused unless the run is the newest
     * completed full scan, so an approval can never act on an outdated
     * snapshot. For explicit deletions, each product must still be deleted in
     * the ERP (checked under its lock).
     *
     * @throws DeletionNotAllowed
     */
    public function approve(SyncRun $run): int
    {
        if ($run->deletion_status !== DeletionStatus::Review) {
            throw DeletionNotAllowed::notInReview($run);
        }

        if ($run->type === SyncRunType::Full) {
            $this->assertEligible($run);
            $candidates = $this->assessor->absent($run)->candidates;
        } else {
            $candidates = array_column($run->deletion_report['candidates'] ?? [], 'sku');
        }

        $jobs = DB::transaction(fn () => $this->scheduler->schedule($run, $candidates));

        $this->reporter->recordApproval($run, count($jobs));

        foreach ($jobs as $job) {
            $this->queue->pushProduct($job);
        }

        return count($jobs);
    }

    /** @throws DeletionNotAllowed */
    private function assertEligible(SyncRun $run): void
    {
        $reason = match (true) {
            $run->type !== SyncRunType::Full => 'not a full scan',
            $run->status !== SyncRunStatus::Completed => "scan status is {$run->status->value}",
            $run->total_pages === null || $run->pages_fetched !== $run->total_pages => 'not every page was fetched',
            $run->expected_total === null || $run->total_fetched !== $run->expected_total => 'product count does not match the ERP total',
            $this->newestCompletedFullRunId($run->integration_config_id) !== $run->id => 'a newer completed scan exists',
            default => null,
        };

        if ($reason !== null) {
            throw DeletionNotAllowed::ineligible($run, $reason);
        }
    }

    private function newestCompletedFullRunId(int $integrationConfigId): ?int
    {
        return SyncRun::where('integration_config_id', $integrationConfigId)
            ->where('type', SyncRunType::Full)
            ->where('status', SyncRunStatus::Completed)
            ->max('id');
    }

    /** Decide what happens to the assessed products, schedule or log it, and write the report. */
    private function apply(SyncRun $run, DeletionAssessment $assessment): DeletionStatus
    {
        $settings = SyncSettings::for($run->integrationConfig);

        $status = match (true) {
            ! $settings->deletionEnabled => DeletionStatus::Disabled,
            $assessment->candidates === [] => DeletionStatus::NoCandidates,
            $settings->deletionThresholdExceeded($assessment->counted, $assessment->inScope) => DeletionStatus::Review,
            default => DeletionStatus::Scheduled,
        };

        $jobs = DB::transaction(function () use ($run, $status, $assessment) {
            foreach ($assessment->excluded as $sku => $reason) {
                $this->logger->record($run->id, $sku, SyncAction::Delete, SyncLogStatus::Skipped, "Not deleted: {$reason}");
            }

            $jobs = $this->scheduler->requeueLost($run, $assessment->pending);

            if ($status === DeletionStatus::Scheduled) {
                return [...$jobs, ...$this->scheduler->schedule($run, $assessment->candidates)];
            }

            $reason = $status === DeletionStatus::Review
                ? 'Not deleted: threshold exceeded, held for review'
                : 'Not deleted: deletion is disabled';
            foreach ($assessment->candidates as $sku) {
                $this->logger->record($run->id, $sku, SyncAction::Delete, SyncLogStatus::Skipped, $reason);
            }

            return $jobs;
        });

        $this->reporter->recordDecision($run, $status, $assessment, $settings);

        foreach ($jobs as $job) {
            $this->queue->pushProduct($job);
        }

        return $status;
    }
}
