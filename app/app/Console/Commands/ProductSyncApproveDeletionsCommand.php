<?php

namespace App\Console\Commands;

use App\Models\SyncRun;
use App\Sync\Deletion\ProductDeletionService;
use Illuminate\Console\Command;
use RuntimeException;

class ProductSyncApproveDeletionsCommand extends Command
{
    protected $signature = 'product-sync:approve-deletions {run : UUID of a run in deletion_review} {--force : Do not ask for confirmation}';

    protected $description = 'Schedule the deletions of a run held in deletion_review (only the newest completed scan)';

    public function handle(ProductDeletionService $service): int
    {
        $run = SyncRun::where('uuid', $this->argument('run'))->first();
        if ($run === null) {
            $this->error('Unknown run.');

            return self::FAILURE;
        }

        $count = $run->deletion_candidates;
        if (! $this->option('force') && ! $this->confirm("Archive up to {$count} products missing from run {$run->uuid}?")) {
            return self::FAILURE;
        }

        try {
            $scheduled = $service->approve($run);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Scheduled {$scheduled} deletion(s).");

        return self::SUCCESS;
    }
}
