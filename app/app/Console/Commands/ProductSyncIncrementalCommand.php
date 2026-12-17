<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsScans;
use App\Models\SyncRun;
use App\Sync\Scan\IncrementalSyncService;
use Illuminate\Console\Command;

class ProductSyncIncrementalCommand extends Command
{
    use RunsScans;

    protected $signature = 'product-sync:incremental {integration? : Integration slug (default: every active integration)}';

    protected $description = 'Read the ERP change feed since the saved cursor: queue changed products and handle reported deletions';

    public function handle(IncrementalSyncService $service): int
    {
        return $this->runScans(
            $service->runIncremental(...),
            fn (SyncRun $run) => 'From '.($run->cursor['from']['updated_at'] ?? 'the beginning')
                .' to '.($run->cursor['to']['updated_at'] ?? 'no new changes')
                ."; pages {$run->pages_fetched}, changes {$run->total_fetched}, queued {$run->queued_count}, not pushed {$run->skipped_count}",
        );
    }
}
