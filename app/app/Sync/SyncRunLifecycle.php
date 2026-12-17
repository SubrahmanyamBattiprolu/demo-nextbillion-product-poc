<?php

namespace App\Sync;

use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Models\IntegrationConfig;
use App\Models\SyncRun;
use App\Sync\Exceptions\ErpScanException;
use App\Sync\Exceptions\ScanAlreadyRunning;
use Illuminate\Support\Facades\DB;

/** Starts, advances and finishes the sync_runs rows of ERP reads. */
final class SyncRunLifecycle
{
    /** @param  array<string, mixed>  $attributes */
    public function start(IntegrationConfig $config, SyncRunType $type, array $attributes = []): SyncRun
    {
        return SyncRun::create([
            'integration_config_id' => $config->id,
            'type' => $type,
            'status' => SyncRunStatus::Running,
            'filters' => $config->filters,
            'started_at' => now(),
            'heartbeat_at' => now(),
            ...$attributes,
        ]);
    }

    /**
     * Start a run unless one of the same type is alive (fresh heartbeat).
     * Abandoned runs of that type are marked failed.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws ScanAlreadyRunning
     */
    public function startExclusive(IntegrationConfig $config, SyncRunType $type, array $attributes = []): SyncRun
    {
        return DB::transaction(function () use ($config, $type, $attributes) {
            // Serializes scan starts for this integration.
            IntegrationConfig::whereKey($config->id)->lockForUpdate()->first();

            $staleBefore = now()->subMinutes((int) config('product_sync.scan.heartbeat_stale_minutes'));
            // Full and incremental runs may overlap (the recorder orders
            // observations by read ticket); two runs of one type may not.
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

            return $this->start($config, $type, $attributes);
        });
    }

    /**
     * Record progress and a heartbeat.
     *
     * @param  array<string, mixed>  $progress
     *
     * @throws ErpScanException when the run was marked failed (e.g. abandoned) meanwhile
     */
    public function advance(SyncRun $run, array $progress): void
    {
        $alive = SyncRun::whereKey($run->id)->where('status', SyncRunStatus::Running)
            ->update(['heartbeat_at' => now(), ...$progress]);

        if ($alive === 0) {
            throw ErpScanException::scan('run is no longer running (marked failed by another process)');
        }
    }

    public function complete(SyncRun $run): void
    {
        $this->finish($run, SyncRunStatus::Completed, null);
    }

    public function fail(SyncRun $run, string $error): void
    {
        $this->finish($run, SyncRunStatus::Failed, $error);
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
