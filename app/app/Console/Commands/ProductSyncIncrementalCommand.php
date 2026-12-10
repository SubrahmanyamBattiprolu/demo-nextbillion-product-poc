<?php

namespace App\Console\Commands;

use App\Enums\SyncRunStatus;
use App\Models\IntegrationConfig;
use App\Sync\Exceptions\InvalidSyncConfiguration;
use App\Sync\Exceptions\ScanAlreadyRunning;
use App\Sync\ProductReconciliationService;
use Illuminate\Console\Command;

class ProductSyncIncrementalCommand extends Command
{
    protected $signature = 'product-sync:incremental {integration? : Integration slug (default: every active integration)}';

    protected $description = 'Read the ERP change feed since the saved cursor: queue changed products and handle reported deletions';

    public function handle(ProductReconciliationService $service): int
    {
        $slug = $this->argument('integration');
        $configs = $slug
            ? IntegrationConfig::where('slug', $slug)->get()
            : IntegrationConfig::where('is_active', true)->orderBy('id')->get();

        if ($configs->isEmpty()) {
            $this->error($slug ? "Unknown integration: {$slug}" : 'No active integrations.');

            return self::FAILURE;
        }

        $ok = true;
        foreach ($configs as $config) {
            try {
                $run = $service->runIncremental($config);
            } catch (ScanAlreadyRunning $e) {
                $this->warn("[{$config->slug}] {$e->getMessage()}");
                $ok = false;

                continue;
            } catch (InvalidSyncConfiguration|\InvalidArgumentException $e) {
                $this->error("[{$config->slug}] {$e->getMessage()}");
                $ok = false;

                continue;
            }

            $cursor = $run->cursor ?? [];
            $this->line("[{$config->slug}] Run {$run->uuid}: {$run->status->value}");
            $this->line('  From '.($cursor['from']['updated_at'] ?? 'the beginning')
                .' to '.($cursor['to']['updated_at'] ?? 'no new changes')
                ."; pages {$run->pages_fetched}, changes {$run->total_fetched}, queued {$run->queued_count}, not pushed {$run->skipped_count}");
            if ($run->deletion_status !== null) {
                $this->line("  Deletion: {$run->deletion_status->value} ({$run->deletion_candidates} candidates)");
            }
            if ($run->error_message) {
                $this->error("  {$run->error_message}");
            }
            $ok = $ok && $run->status === SyncRunStatus::Completed;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
