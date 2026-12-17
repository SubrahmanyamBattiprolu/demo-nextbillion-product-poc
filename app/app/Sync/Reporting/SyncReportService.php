<?php

namespace App\Sync\Reporting;

use App\Models\IntegrationConfig;
use App\Models\ProductSyncState;
use App\Models\SyncRun;

/** Reads sync runs and product totals for reports. */
final class SyncReportService
{
    /** The newest run that matches the given UUID and integration slug, if any. */
    public function findRun(?string $uuid = null, ?string $integrationSlug = null): ?SyncRun
    {
        return SyncRun::with('integrationConfig')
            ->when($uuid, fn ($q) => $q->where('uuid', $uuid))
            ->when($integrationSlug, fn ($q) => $q->whereIn('integration_config_id', IntegrationConfig::where('slug', $integrationSlug)->select('id')))
            ->latest('id')
            ->first();
    }

    /** @return array<string, int> workflow status => number of products */
    public function workflowTotals(int $integrationConfigId): array
    {
        return ProductSyncState::where('integration_config_id', $integrationConfigId)
            ->selectRaw('workflow_status, count(*) as total')
            ->groupBy('workflow_status')->orderBy('workflow_status')
            ->pluck('total', 'workflow_status')->map(fn ($n) => (int) $n)->all();
    }
}
