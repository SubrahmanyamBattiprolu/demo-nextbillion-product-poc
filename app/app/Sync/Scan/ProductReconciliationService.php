<?php

namespace App\Sync\Scan;

use App\Enums\SyncRunType;
use App\Models\IntegrationConfig;
use App\Models\SyncRun;
use App\Sync\Contracts\ErpProductSource;
use App\Sync\Deletion\ProductDeletionService;
use App\Sync\Exceptions\ErpScanException;
use App\Sync\Exceptions\InactiveIntegration;
use App\Sync\Exceptions\InvalidSyncConfiguration;
use App\Sync\Exceptions\ScanAlreadyRunning;
use App\Sync\Observation\ObservationSequence;
use App\Sync\SyncRunLifecycle;
use App\Sync\SyncSettings;
use Throwable;

/**
 * Full scan of the ERP catalog for one integration.
 *
 *  1. Start: lock the integration row, refuse if another scan is alive (fresh
 *     heartbeat), mark abandoned scans failed, create a sync_runs row with a
 *     new UUID. Short transaction (SyncRunLifecycle).
 *  2. For each page: fetch over HTTP (no transaction open), validate it, then
 *     in one short transaction lock the page's product_sync_states rows and
 *     record last_seen_run_id, the desired payload, source_hash and
 *     desired_version, and the decision. Jobs for the page are dispatched after
 *     that transaction commits (ScanPageRecorder).
 *  3. The scan is completed only after every page has been received and
 *     validated and the number of distinct SKUs equals the reported total.
 *     Any failure marks it failed. Products recorded and jobs queued from
 *     earlier pages stay: their data was valid. Only a completed scan proves
 *     which products exist (needed later for deletion).
 */
final class ProductReconciliationService
{
    public function __construct(
        private readonly ErpProductSource $erp,
        private readonly ObservationSequence $sequence,
        private readonly SyncRunLifecycle $runs,
        private readonly ScanPageRecorder $pages,
        private readonly ProductDeletionService $deletion,
    ) {}

    /**
     * @throws InactiveIntegration
     * @throws ScanAlreadyRunning another scan for this integration is alive
     * @throws InvalidSyncConfiguration before any run is created
     */
    public function runFullScan(IntegrationConfig $config): SyncRun
    {
        if (! $config->is_active) {
            throw new InactiveIntegration($config);
        }

        $hashConfig = $config->hashConfig();
        $filterConfig = $config->filterConfig();
        $settings = SyncSettings::for($config);

        $run = $this->runs->startExclusive($config, SyncRunType::Full);

        try {
            $this->scan(new ScanContext($config, $run, $settings, $hashConfig, $filterConfig));
            $this->runs->complete($run);
        } catch (Throwable $e) {
            $this->runs->fail($run, $e->getMessage());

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

    private function scan(ScanContext $scan): void
    {
        $seen = [];
        $total = null;
        $lastPage = null;
        $page = 1;

        do {
            $seq = $this->sequence->next();
            $erpPage = $this->erp->fetchPage($scan->config, $page, $scan->settings);

            if ($total === null) {
                [$total, $lastPage] = [$erpPage->total, $erpPage->lastPage];
            } elseif ($erpPage->total !== $total || $erpPage->lastPage !== $lastPage) {
                throw ErpScanException::page($page, "catalog changed during the scan (total {$total} → {$erpPage->total})");
            }

            foreach ($erpPage->records as $product) {
                if (isset($seen[$product['sku']])) {
                    throw ErpScanException::page($page, "SKU {$product['sku']} was already returned by an earlier page");
                }
                $seen[$product['sku']] = true;
            }

            $this->pages->record($scan, $page, $erpPage->records, count($erpPage->records), $seq, markSeen: true,
                progress: ['total_pages' => $lastPage, 'expected_total' => $total]);

            $page++;
        } while ($page <= $lastPage);

        if (count($seen) !== $total) {
            throw ErpScanException::scan('received '.count($seen)." distinct SKUs, ERP reported {$total}");
        }
    }
}
