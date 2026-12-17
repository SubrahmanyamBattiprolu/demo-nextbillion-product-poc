<?php

namespace App\Sync\Deletion;

use App\Enums\DeletionStatus;
use App\Enums\SyncRunType;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\SyncSettings;
use Illuminate\Support\Facades\Storage;

/** Keeps the deletion report of a run: on the sync_runs row and as a JSON file. */
final class DeletionReporter
{
    public static function path(SyncRun $run): string
    {
        return trim((string) config('product_sync.deletion.report_directory'), '/')."/{$run->uuid}-deletions.json";
    }

    public function recordDecision(SyncRun $run, DeletionStatus $status, DeletionAssessment $assessment, SyncSettings $settings): void
    {
        $run->update([
            'deletion_status' => $status,
            'deletion_candidates' => count($assessment->candidates),
            'deletion_report' => $this->build($run, $status, $assessment, $settings),
        ]);

        if (! $assessment->isEmpty()) {
            $this->write($run->fresh());
        }
    }

    public function recordApproval(SyncRun $run, int $approvedCount): void
    {
        $report = $run->deletion_report ?? [];
        $report['approved_at'] = now()->toIso8601String();
        $report['approved_count'] = $approvedCount;

        $run->update(['deletion_status' => DeletionStatus::Approved, 'deletion_report' => $report]);
        $this->write($run->fresh());
    }

    /** @return array<string, mixed> */
    private function build(SyncRun $run, DeletionStatus $status, DeletionAssessment $assessment, SyncSettings $settings): array
    {
        $states = ProductSyncState::where('integration_config_id', $run->integration_config_id)
            ->whereIn('sku', [...$assessment->candidates, ...array_keys($assessment->excluded), ...$assessment->pending])
            ->with('lastSeenRun:id,uuid')
            ->get()
            ->keyBy('sku');

        $describe = fn (string $sku) => [
            'sku' => $sku,
            'erp_product_id' => $states[$sku]->erp_product_id ?? null,
            'ecommerce_product_id' => $states[$sku]->ecommerce_product_id ?? null,
            'workflow_status' => $states[$sku]->workflow_status->value ?? null,
            'last_seen_at' => $states[$sku]->last_seen_at?->toIso8601String(),
            'last_seen_run' => $states[$sku]->lastSeenRun?->uuid,
        ];

        return [
            'run' => $run->uuid,
            'integration' => $run->integrationConfig->slug,
            'generated_at' => now()->toIso8601String(),
            'decision' => $status->value,
            'source' => $run->type === SyncRunType::Full ? 'absent_from_full_scan' : "deleted_in_erp ({$run->type->value})",
            'snapshot' => ['pages' => $run->pages_fetched, 'products' => $run->total_fetched, 'erp_total' => $run->expected_total],
            'in_scope' => $assessment->inScope,
            'threshold' => [
                'enabled' => $settings->deletionEnabled,
                'max_count' => $settings->deletionMaxCount,
                'max_percent' => $settings->deletionMaxPercent,
                'counted' => $assessment->counted,
                'candidate_percent' => $assessment->inScope > 0 ? round($assessment->counted * 100 / $assessment->inScope, 2) : 0,
            ],
            'candidates' => array_map($describe, $assessment->candidates),
            'excluded' => array_map(fn ($sku) => [...$describe($sku), 'reason' => $assessment->excluded[$sku]], array_keys($assessment->excluded)),
            'already_pending' => array_map($describe, $assessment->pending),
        ];
    }

    private function write(SyncRun $run): void
    {
        Storage::disk(config('product_sync.deletion.report_disk'))->put(
            self::path($run),
            json_encode($run->deletion_report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
