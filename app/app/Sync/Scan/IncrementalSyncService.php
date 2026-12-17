<?php

namespace App\Sync\Scan;

use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Models\IntegrationConfig;
use App\Models\SyncRun;
use App\Sync\Contracts\ErpProductSource;
use App\Sync\Deletion\ProductDeletionService;
use App\Sync\Erp\ErpCursor;
use App\Sync\Exceptions\ErpScanException;
use App\Sync\Exceptions\InactiveIntegration;
use App\Sync\Exceptions\InvalidSyncConfiguration;
use App\Sync\Exceptions\ScanAlreadyRunning;
use App\Sync\Observation\ObservationSequence;
use App\Sync\Observation\ProductObservationRecorder;
use App\Sync\SyncRunLifecycle;
use App\Sync\SyncSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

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
 */
final class IncrementalSyncService
{
    public function __construct(
        private readonly ErpProductSource $erp,
        private readonly ObservationSequence $sequence,
        private readonly SyncRunLifecycle $runs,
        private readonly ScanPageRecorder $pages,
        private readonly ProductObservationRecorder $recorder,
        private readonly ProductDeletionService $deletion,
    ) {}

    /**
     * @throws InactiveIntegration
     * @throws ScanAlreadyRunning another incremental run is alive
     * @throws InvalidSyncConfiguration before any run is created
     */
    public function runIncremental(IntegrationConfig $config): SyncRun
    {
        if (! $config->is_active) {
            throw new InactiveIntegration($config);
        }

        $hashConfig = $config->hashConfig();
        $filterConfig = $config->filterConfig();
        $settings = SyncSettings::for($config);

        $saved = $this->savedCursor($config);
        // Re-read a window before the cursor: late ERP commits and clock skew.
        $from = $saved !== null
            ? new ErpCursor($saved->updatedAt->copy()->subSeconds((int) config('product_sync.incremental.overlap_seconds')), 0)
            : null;

        $run = $this->runs->startExclusive($config, SyncRunType::Incremental, [
            'cursor' => $this->cursorReport($saved, $from, null),
        ]);

        try {
            [$reached, $deleted] = $this->readFeed(new ScanContext($config, $run, $settings, $hashConfig, $filterConfig), $saved, $from);
        } catch (Throwable $e) {
            $this->runs->fail($run, $e->getMessage());
            if (! $e instanceof ErpScanException) {
                throw $e;
            }

            return $run->refresh();
        }

        DB::transaction(function () use ($config, $run, $saved, $from, $reached) {
            $this->runs->complete($run);
            SyncRun::whereKey($run->id)->update(['cursor' => json_encode($this->cursorReport($saved, $from, $reached))]);
            if ($reached !== null) {
                $this->advanceCursor($config, $reached);
            }
        });

        $run->refresh();
        if ($run->status === SyncRunStatus::Completed && $deleted !== []) {
            $recorded = DB::transaction(fn () => $this->recorder->recordDeletions($config, $run, $deleted));
            $this->deletion->evaluateExplicit($run->refresh(), $recorded);
        }

        return $run->refresh();
    }

    /**
     * Read and record every page of the feed after $from.
     *
     * @return array{0: ?ErpCursor, 1: array<string, array{deleted_at: Carbon, seq: int}>} furthest position reached, and deletions by SKU
     */
    private function readFeed(ScanContext $scan, ?ErpCursor $saved, ?ErpCursor $from): array
    {
        $deleted = [];
        $position = $from;
        $reached = $saved;
        $page = 0;

        do {
            if (++$page > (int) config('product_sync.incremental.max_pages')) {
                throw ErpScanException::scan('change feed exceeded incremental.max_pages');
            }
            $seq = $this->sequence->next();
            $changes = $this->erp->fetchChanges($scan->config, $position, $page, $scan->settings);
            $this->pages->record($scan, $page, $changes->present, count($changes->present) + count($changes->deleted), $seq, markSeen: false);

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

        return [$reached, $deleted];
    }

    private function savedCursor(IntegrationConfig $config): ?ErpCursor
    {
        return $config->sync_cursor_updated_at !== null
            ? new ErpCursor($config->sync_cursor_updated_at->copy()->utc(), (int) $config->sync_cursor_id)
            : null;
    }

    /** The cursor only moves forward, even if another run got further. Call inside a transaction. */
    private function advanceCursor(IntegrationConfig $config, ErpCursor $reached): void
    {
        $locked = IntegrationConfig::whereKey($config->id)->lockForUpdate()->first();
        $current = $this->savedCursor($locked);

        if ($current === null || $reached->after($current)) {
            $locked->update(['sync_cursor_updated_at' => $reached->updatedAt, 'sync_cursor_id' => $reached->id]);
        }
    }

    /** @return array{saved: ?array<string, mixed>, from: ?array<string, mixed>, to: ?array<string, mixed>} */
    private function cursorReport(?ErpCursor $saved, ?ErpCursor $from, ?ErpCursor $to): array
    {
        return ['saved' => $saved?->toArray(), 'from' => $from?->toArray(), 'to' => $to?->toArray()];
    }
}
