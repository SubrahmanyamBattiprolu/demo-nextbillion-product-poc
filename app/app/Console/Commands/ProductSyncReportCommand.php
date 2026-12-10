<?php

namespace App\Console\Commands;

use App\Models\IntegrationConfig;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\ProductDeletionService;
use App\Sync\ProductRetryService;
use Illuminate\Console\Command;

class ProductSyncReportCommand extends Command
{
    protected $signature = 'product-sync:report
        {run? : Run UUID (default: the newest run)}
        {--integration= : Integration slug, to pick its newest run}
        {--json : Print the run and its deletion report as JSON}';

    protected $description = 'Show a sync run, product workflow totals and the deletion report';

    public function handle(): int
    {
        $query = SyncRun::with('integrationConfig')->latest('id');
        if ($this->argument('run')) {
            $query->where('uuid', $this->argument('run'));
        }
        if ($slug = $this->option('integration')) {
            $query->whereIn('integration_config_id', IntegrationConfig::where('slug', $slug)->select('id'));
        }
        $run = $query->first();

        if ($run === null) {
            $this->error('No matching run.');

            return self::FAILURE;
        }

        $statuses = ProductSyncState::where('integration_config_id', $run->integration_config_id)
            ->selectRaw('workflow_status, count(*) as total')
            ->groupBy('workflow_status')->orderBy('workflow_status')
            ->pluck('total', 'workflow_status')->map(fn ($n) => (int) $n)->all();

        $manual = app(ProductRetryService::class)->needingManualRetry($run->integrationConfig);

        if ($this->option('json')) {
            $this->line(json_encode([
                'run' => $run->only(['uuid', 'type', 'status', 'started_at', 'finished_at', 'pages_fetched', 'total_pages',
                    'expected_total', 'total_fetched', 'queued_count', 'skipped_count', 'created_count', 'updated_count',
                    'deleted_count', 'failed_count', 'deletion_status', 'deletion_candidates', 'error_message']),
                'integration' => $run->integrationConfig->slug,
                'workflow_status' => $statuses,
                'needs_manual_retry' => $manual,
                'deletion_report' => $run->deletion_report,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info("Run {$run->uuid} ({$run->integrationConfig->slug}, {$run->type->value})");
        $this->table(['Field', 'Value'], [
            ['Status', $run->status->value],
            ['Started / finished', ($run->started_at?->toDateTimeString() ?? '-').' / '.($run->finished_at?->toDateTimeString() ?? '-')],
            ['Pages', "{$run->pages_fetched}/".($run->total_pages ?? '?')],
            ['Products (fetched / ERP total)', "{$run->total_fetched} / ".($run->expected_total ?? '?')],
            ['Queued / not pushed', "{$run->queued_count} / {$run->skipped_count}"],
            ['Created / updated / deleted / failed', "{$run->created_count} / {$run->updated_count} / {$run->deleted_count} / {$run->failed_count}"],
            ['Deletion', ($run->deletion_status?->value ?? '-')." ({$run->deletion_candidates} candidates)"],
            ['Error', $run->error_message ?? '-'],
        ]);

        $this->table(['Workflow status', 'Products'], collect($statuses)->map(fn ($n, $s) => [$s, $n])->values()->all());
        if ($manual !== []) {
            $this->warn('Needs manual retry (automatic retries used up): '.implode(', ', $manual));
        }

        $report = $run->deletion_report;
        if ($report && ($report['candidates'] || $report['excluded'] || $report['already_pending'])) {
            $this->line("Deletion report ({$report['decision']}): in scope {$report['in_scope']}, "
                .'candidates '.count($report['candidates'])." ({$report['threshold']['candidate_percent']}%), "
                ."threshold {$report['threshold']['max_count']} / {$report['threshold']['max_percent']}%");
            $rows = [
                ...array_map(fn ($c) => [$c['sku'], 'candidate', $c['last_seen_at'] ?? '-'], $report['candidates']),
                ...array_map(fn ($c) => [$c['sku'], 'excluded: '.$c['reason'], $c['last_seen_at'] ?? '-'], $report['excluded']),
                ...array_map(fn ($c) => [$c['sku'], 'already pending', $c['last_seen_at'] ?? '-'], $report['already_pending']),
            ];
            $this->table(['SKU', 'Decision', 'Last seen'], $rows);
            $this->line('Report file: storage/app/private/'.ProductDeletionService::reportPath($run));
        }

        return self::SUCCESS;
    }
}
