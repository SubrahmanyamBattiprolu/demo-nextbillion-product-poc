<?php

namespace App\Sync\Scan;

use App\Models\SyncRun;
use App\Sync\Contracts\SyncQueue;
use App\Sync\Exceptions\ErpScanException;
use App\Sync\Observation\ProductObservationRecorder;
use App\Sync\SyncRunLifecycle;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Saves one page of an ERP scan: the products, the run's progress and its
 * counters in one short transaction. The jobs are dispatched after it commits.
 */
final class ScanPageRecorder
{
    public function __construct(
        private readonly ProductObservationRecorder $recorder,
        private readonly SyncRunLifecycle $runs,
        private readonly SyncQueue $queue,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $products  products the ERP reports as present
     * @param  int  $fetched  products on the page, deleted ones included
     * @param  int  $seq  ObservationSequence ticket taken before the read
     * @param  bool  $markSeen  see ProductObservationRecorder::record()
     * @param  array<string, mixed>  $progress  further sync_runs columns to update
     *
     * @throws ErpScanException for an unhashable product, or when the run is no longer running
     */
    public function record(ScanContext $scan, int $page, array $products, int $fetched, int $seq, bool $markSeen, array $progress = []): void
    {
        // Hash before opening the transaction: an unhashable product fails the page.
        try {
            $hashes = $this->recorder->hashAll($products, $scan->hashConfig);
        } catch (InvalidArgumentException $e) {
            throw ErpScanException::page($page, $e->getMessage());
        }

        $jobs = DB::transaction(function () use ($scan, $page, $products, $fetched, $seq, $markSeen, $progress, $hashes) {
            $this->runs->advance($scan->run, ['pages_fetched' => $page, ...$progress]);

            $result = $this->recorder->record($scan->config, $scan->run, $products, $hashes, $scan->filterConfig, $seq, $markSeen);

            SyncRun::whereKey($scan->run->id)->incrementEach([
                'total_fetched' => $fetched,
                'queued_count' => $result['queued'],
                'skipped_count' => $result['skipped'] + $result['stale'],
            ]);

            return $result['jobs'];
        });

        foreach ($jobs as $job) {
            $this->queue->pushProduct($job);
        }
    }
}
