<?php

namespace App\Console\Commands\Concerns;

use App\Enums\SyncRunStatus;
use App\Models\IntegrationConfig;
use App\Models\SyncRun;
use App\Sync\Exceptions\ScanAlreadyRunning;
use Closure;
use InvalidArgumentException;

/** Runs a scan for each selected integration and prints the result. */
trait RunsScans
{
    use SelectsIntegrations;

    /**
     * @param  Closure(IntegrationConfig): SyncRun  $scan
     * @param  Closure(SyncRun): string  $summary
     */
    private function runScans(Closure $scan, Closure $summary): int
    {
        $configs = $this->selectedIntegrations();
        $ok = $configs->isNotEmpty();

        foreach ($configs as $config) {
            try {
                $run = $scan($config);
            } catch (ScanAlreadyRunning $e) {
                $this->warn("[{$config->slug}] {$e->getMessage()}");
                $ok = false;

                continue;
            } catch (InvalidArgumentException $e) { // inactive or wrongly configured
                $this->error("[{$config->slug}] {$e->getMessage()}");
                $ok = false;

                continue;
            }

            $this->line("[{$config->slug}] Run {$run->uuid}: {$run->status->value}");
            $this->line('  '.$summary($run));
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
