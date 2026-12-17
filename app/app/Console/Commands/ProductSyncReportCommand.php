<?php

namespace App\Console\Commands;

use App\Sync\Deletion\DeletionReporter;
use App\Sync\Reporting\SyncReportService;
use App\Sync\Retry\ProductRetryService;
use Illuminate\Console\Command;

class ProductSyncReportCommand extends Command
{
    protected $signature = 'product-sync:report
        {run? : Run UUID (default: the newest run)}
        {--integration= : Integration slug, to pick its newest run}
        {--json : Print the run and its deletion report as JSON}';

    protected $description = 'Show a sync run, product workflow totals and the deletion report';

    public function handle(SyncReportService $reports, ProductRetryService $retries): int
    {
        $run = $reports->findRun($this->argument('run'), $this->option('integration'));
        if ($run === null) {
            $this->error('No matching run.');

            return self::FAILURE;
        }

        $statuses = $reports->workflowTotals($run->integration_config_id);
        $manual = $retries->needingManualRetry($run->integrationConfig);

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
            $this->line('Report file: storage/app/private/'.DeletionReporter::path($run));
        }

        return self::SUCCESS;
    }
}
