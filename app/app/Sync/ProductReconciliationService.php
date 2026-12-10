<?php

namespace App\Sync;

use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Jobs\SyncProductJob;
use App\Models\IntegrationConfig;
use App\Models\SyncRun;
use App\Sync\Clients\ErpChangePage;
use App\Sync\Clients\ErpCursor;
use App\Sync\Clients\ErpPage;
use App\Sync\Clients\ErpProductClient;
use App\Sync\Exceptions\ErpScanException;
use App\Sync\Exceptions\InvalidSyncConfiguration;
use App\Sync\Exceptions\ScanAlreadyRunning;
use App\Sync\Filtering\FilterConfig;
use App\Sync\Hashing\HashConfig;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Full scan of the ERP catalog for one integration.
 *
 *  1. Start: lock the integration row, refuse if another scan is alive (fresh
 *     heartbeat), mark abandoned scans failed, create a sync_runs row with a
 *     new UUID. Short transaction.
 *  2. For each page: fetch over HTTP (no transaction open), validate it, then
 *     in one short transaction lock the page's product_sync_states rows and
 *     record last_seen_run_id, the desired payload, source_hash and
 *     desired_version, and the decision. Jobs for the page are dispatched after
 *     that transaction commits.
 *  3. The scan is completed only after every page has been received and
 *     validated and the number of distinct SKUs equals the reported total.
 *     Any failure marks it failed. Products recorded and jobs queued from
 *     earlier pages stay: their data was valid. Only a completed scan proves
 *     which products exist (needed later for deletion).
 */
final class ProductReconciliationService
{
    public function __construct(
        private readonly ErpProductClient $erp,
        private readonly ProductObservationRecorder $recorder,
        private readonly ProductDeletionService $deletion,
    ) {}

    /**
     * @throws ScanAlreadyRunning another scan for this integration is alive
     * @throws InvalidSyncConfiguration before any run is created
     */
    public function runFullScan(IntegrationConfig $config): SyncRun
    {
        if (! $config->is_active) {
            throw new InvalidArgumentException("Integration {$config->slug} is not active.");
        }

        $hashConfig = $config->hashConfig();
        $filterConfig = $config->filterConfig();
        $settings = SyncSettings::for($config);

        $run = $this->startRun($config, SyncRunType::Full);

        try {
            $this->scan($config, $run, $settings, $hashConfig, $filterConfig);
            $this->finish($run, SyncRunStatus::Completed, null);
        } catch (Throwable $e) {
            $this->finish($run, SyncRunStatus::Failed, $e->getMessage());

            if (! $e instanceof ErpScanException) {
                throw $e;
            }

            // A failed or incomplete scan never reaches deletion.
            return $run->refresh();
        }

        // Only a completed, fully validated snapshot can drive deletions;
        // evaluate() checks that again.
        $this->deletion->evaluate($run->refresh());

        return $run->refresh();
    }

    /**
     * Incremental sync: read the ERP change feed from the saved cursor (minus
     * the configured overlap), page by (updated_at, id).
     *
     *  - Present products go through the same recorder as a full scan, but do
     *    not count as "seen" for absence-based deletion.
     *  - Deleted products are collected and applied only after the whole feed
     *    was read and validated: recorded as deleted in the ERP, then
     *    scheduled through the deletion threshold (evaluateExplicit).
     *  - The cursor moves forward only when the run completes. A failed page
     *    fails the run; changes recorded from earlier pages stay (they are
     *    valid and ordered), and the next run starts from the old cursor.
     *
     * @throws ScanAlreadyRunning another incremental run is alive
     */
    public function runIncremental(IntegrationConfig $config): SyncRun
    {
        if (! $config->is_active) {
            throw new InvalidArgumentException("Integration {$config->slug} is not active.");
        }

        $hashConfig = $config->hashConfig();
        $filterConfig = $config->filterConfig();
        $settings = SyncSettings::for($config);

        $saved = $config->sync_cursor_updated_at !== null
            ? new ErpCursor($config->sync_cursor_updated_at->copy()->utc(), (int) $config->sync_cursor_id)
            : null;
        // Re-read a window before the cursor: late ERP commits and clock skew.
        $from = $saved !== null
            ? new ErpCursor($saved->updatedAt->copy()->subSeconds((int) config('product_sync.incremental.overlap_seconds')), 0)
            : null;

        $run = $this->startRun($config, SyncRunType::Incremental, [
            'cursor' => ['saved' => $saved?->toArray(), 'from' => $from?->toArray(), 'to' => null],
        ]);

        $deleted = [];
        $position = $from;
        $reached = $saved;
        try {
            $page = 0;
            do {
                if (++$page > (int) config('product_sync.incremental.max_pages')) {
                    throw ErpScanException::scan('change feed exceeded incremental.max_pages');
                }
                $seq = ObservationSequence::next();
                $changes = $this->erp->fetchChanges($config->erp_base_url, $position, $page, $settings);
                $jobs = $this->recordChanges($config, $run, $changes, $hashConfig, $filterConfig, $seq);
                foreach ($jobs as $job) {
                    dispatch($job);
                }

                foreach ($changes->deleted as $sku => $at) {
                    $deleted[$sku] = ['deleted_at' => $at, 'seq' => $seq];
                }
                foreach ($changes->present as $product) {
                    unset($deleted[$product['sku']]);
                }
                if ($changes->next !== null) {
                    $position = $changes->next;
                    if ($reached === null || $changes->next->after($reached)) {
                        $reached = $changes->next;
                    }
                }
            } while ($changes->hasMore);
        } catch (Throwable $e) {
            $this->finish($run, SyncRunStatus::Failed, $e->getMessage());
            if (! $e instanceof ErpScanException) {
                throw $e;
            }

            return $run->refresh();
        }

        DB::transaction(function () use ($config, $run, $saved, $from, $reached) {
            $this->finish($run, SyncRunStatus::Completed, null);
            SyncRun::whereKey($run->id)->update(['cursor' => json_encode([
                'saved' => $saved?->toArray(), 'from' => $from?->toArray(), 'to' => $reached?->toArray(),
            ])]);
            if ($reached === null) {
                return;
            }
            // The cursor only moves forward, even if another run got further.
            $locked = IntegrationConfig::whereKey($config->id)->lockForUpdate()->first();
            $current = $locked->sync_cursor_updated_at !== null
                ? new ErpCursor($locked->sync_cursor_updated_at->copy()->utc(), (int) $locked->sync_cursor_id)
                : null;
            if ($current === null || $reached->after($current)) {
                $locked->update(['sync_cursor_updated_at' => $reached->updatedAt, 'sync_cursor_id' => $reached->id]);
            }
        });

        $run->refresh();
        if ($run->status === SyncRunStatus::Completed && $deleted !== []) {
            $recorded = DB::transaction(fn () => $this->recorder->recordDeletions($config, $run, $deleted));
            $this->deletion->evaluateExplicit($run->refresh(), $recorded);
        }

        return $run->refresh();
    }

    /** @return list<SyncProductJob> */
    private function recordChanges(IntegrationConfig $config, SyncRun $run, ErpChangePage $changes, HashConfig $hashConfig, FilterConfig $filterConfig, int $seq): array
    {
        try {
            $hashes = $this->recorder->hashAll($changes->present, $hashConfig);
        } catch (InvalidArgumentException $e) {
            throw ErpScanException::page($changes->page, $e->getMessage());
        }

        return DB::transaction(function () use ($config, $run, $changes, $hashes, $filterConfig, $seq) {
            $alive = SyncRun::whereKey($run->id)->where('status', SyncRunStatus::Running)
                ->update(['heartbeat_at' => now(), 'pages_fetched' => $changes->page]);
            if ($alive === 0) {
                throw ErpScanException::scan('run is no longer running (marked failed by another process)');
            }

            $result = $this->recorder->record($config, $run, $changes->present, $hashes, $filterConfig, $seq, markSeen: false);

            SyncRun::whereKey($run->id)->incrementEach([
                'total_fetched' => count($changes->present) + count($changes->deleted),
                'queued_count' => $result['queued'],
                'skipped_count' => $result['skipped'] + $result['stale'],
            ]);

            return $result['jobs'];
        });
    }

    private function startRun(IntegrationConfig $config, SyncRunType $type, array $attributes = []): SyncRun
    {
        return DB::transaction(function () use ($config, $type, $attributes) {
            // Serializes scan starts for this integration.
            IntegrationConfig::whereKey($config->id)->lockForUpdate()->first();

            $staleBefore = now()->subMinutes((int) config('product_sync.scan.heartbeat_stale_minutes'));
            // Full and incremental runs may overlap (the recorder orders
            // observations by ERP updated_at); two runs of one type may not.
            $running = SyncRun::where('integration_config_id', $config->id)
                ->where('type', $type)
                ->where('status', SyncRunStatus::Running)
                ->get();

            foreach ($running as $other) {
                $heartbeat = $other->heartbeat_at ?? $other->started_at ?? $other->created_at;
                if ($heartbeat->gt($staleBefore)) {
                    throw new ScanAlreadyRunning($other);
                }

                $other->update([
                    'status' => SyncRunStatus::Failed,
                    'finished_at' => now(),
                    'error_message' => 'Abandoned: no heartbeat since '.$heartbeat->toIso8601String(),
                ]);
            }

            return SyncRun::create([
                'integration_config_id' => $config->id,
                'type' => $type,
                'status' => SyncRunStatus::Running,
                'filters' => $config->filters,
                'started_at' => now(),
                'heartbeat_at' => now(),
                ...$attributes,
            ]);
        });
    }

    private function scan(IntegrationConfig $config, SyncRun $run, SyncSettings $settings, HashConfig $hashConfig, FilterConfig $filterConfig): void
    {
        $seen = [];
        $total = null;
        $lastPage = null;
        $page = 1;

        do {
            $seq = ObservationSequence::next();
            $erpPage = $this->erp->fetchPage($config->erp_base_url, $page, $settings);

            if ($total === null) {
                [$total, $lastPage] = [$erpPage->total, $erpPage->lastPage];
            } elseif ($erpPage->total !== $total || $erpPage->lastPage !== $lastPage) {
                throw ErpScanException::page($page, "catalog changed during the scan (total {$total} → {$erpPage->total})");
            }

            foreach ($erpPage->products as $product) {
                if (isset($seen[$product['sku']])) {
                    throw ErpScanException::page($page, "SKU {$product['sku']} was already returned by an earlier page");
                }
                $seen[$product['sku']] = true;
            }

            $dispatches = $this->recordPage($config, $run, $erpPage, $hashConfig, $filterConfig, $total, $lastPage, $seq);

            foreach ($dispatches as $job) {
                dispatch($job);
            }

            $page++;
        } while ($page <= $lastPage);

        if (count($seen) !== $total) {
            throw ErpScanException::scan('received '.count($seen)." distinct SKUs, ERP reported {$total}");
        }
    }

    /** @return list<SyncProductJob> jobs to dispatch once the transaction has committed */
    private function recordPage(IntegrationConfig $config, SyncRun $run, ErpPage $page, HashConfig $hashConfig, FilterConfig $filterConfig, int $total, int $lastPage, int $seq): array
    {
        // Hash before opening the transaction: an unhashable product fails the page.
        try {
            $hashes = $this->recorder->hashAll($page->products, $hashConfig);
        } catch (InvalidArgumentException $e) {
            throw ErpScanException::page($page->page, $e->getMessage());
        }

        return DB::transaction(function () use ($config, $run, $page, $filterConfig, $hashes, $total, $lastPage, $seq) {
            // Abort if this run was marked failed (e.g. abandoned) meanwhile.
            $alive = SyncRun::whereKey($run->id)->where('status', SyncRunStatus::Running)
                ->update(['heartbeat_at' => now(), 'pages_fetched' => $page->page, 'total_pages' => $lastPage, 'expected_total' => $total]);
            if ($alive === 0) {
                throw ErpScanException::scan('run is no longer running (marked failed by another process)');
            }

            $result = $this->recorder->record($config, $run, $page->products, $hashes, $filterConfig, $seq, markSeen: true);

            SyncRun::whereKey($run->id)->incrementEach([
                'total_fetched' => count($page->products),
                'queued_count' => $result['queued'],
                'skipped_count' => $result['skipped'] + $result['stale'],
            ]);

            return $result['jobs'];
        });
    }

    private function finish(SyncRun $run, SyncRunStatus $status, ?string $error): void
    {
        // Only a running run is finished; one marked abandoned keeps that status.
        SyncRun::whereKey($run->id)->where('status', SyncRunStatus::Running)->update([
            'status' => $status,
            'finished_at' => now(),
            'heartbeat_at' => now(),
            'error_message' => $error === null ? null : mb_substr($error, 0, 2000),
        ]);
    }
}
