<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\SelectsIntegrations;
use App\Models\IntegrationConfig;
use App\Sync\Retry\ProductRetryService;
use Illuminate\Console\Command;

class ProductSyncRetryFailedCommand extends Command
{
    use SelectsIntegrations;

    protected $signature = 'product-sync:retry-failed
        {integration? : Integration slug (default: every active integration)}
        {--sku=* : Only these SKUs}
        {--force : Ignore the failure cooldown}
        {--dry-run : List eligible products without queueing them}';

    protected $description = 'Re-queue products whose sync failed (after the cooldown unless --force)';

    public function handle(ProductRetryService $service): int
    {
        $configs = $this->selectedIntegrations();
        if ($configs->isEmpty()) {
            return self::FAILURE;
        }

        foreach ($configs as $config) {
            $skus = (array) $this->option('sku');
            $force = (bool) $this->option('force');

            if ($this->option('dry-run')) {
                $eligible = $service->eligible($config, $skus, $force);
                $this->line("[{$config->slug}] Eligible: ".count($eligible).($eligible ? ' ('.implode(', ', $eligible).')' : ''));
                $this->reportManual($service, $config, $force);

                continue;
            }

            $result = $service->retry($config, $skus, $force);
            $this->line("[{$config->slug}] Queued ".count($result['skus'])
                .($result['skus'] ? ' ('.implode(', ', $result['skus']).") in run {$result['run']->uuid}" : ''));
            $this->reportManual($service, $config, $force);
        }

        return self::SUCCESS;
    }

    /** Failed products left out because their automatic retries are used up. */
    private function reportManual(ProductRetryService $service, IntegrationConfig $config, bool $force): void
    {
        $manual = $force ? [] : $service->needingManualRetry($config);
        if ($manual !== []) {
            $this->warn("[{$config->slug}] Needs manual retry (automatic retries used up): ".count($manual)
                .' ('.implode(', ', $manual).'). Fix the cause, then run with --force.');
        }
    }
}
