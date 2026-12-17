<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsScans;
use App\Models\SyncRun;
use App\Sync\Scan\ProductReconciliationService;
use Illuminate\Console\Command;

class ProductSyncReconcileCommand extends Command
{
    use RunsScans;

    protected $signature = 'product-sync:reconcile {integration? : Integration slug (default: every active integration)}';

    protected $description = 'Full ERP scan: queue product creates/updates, then evaluate deletions if the scan completed';

    protected $aliases = ['product-sync:scan'];

    public function handle(ProductReconciliationService $service): int
    {
        return $this->runScans(
            $service->runFullScan(...),
            fn (SyncRun $run) => "Pages {$run->pages_fetched}/".($run->total_pages ?? '?')
                .", products {$run->total_fetched}, queued {$run->queued_count}, not pushed {$run->skipped_count}",
        );
    }
}
