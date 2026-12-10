<?php

namespace App\Console\Commands;

use App\Enums\WebhookEventStatus;
use App\Jobs\ProcessErpWebhookJob;
use App\Models\IntegrationConfig;
use App\Models\WebhookEvent;
use Illuminate\Console\Command;

class ProductSyncReplayWebhooksCommand extends Command
{
    protected $signature = 'product-sync:replay-webhooks
        {integration? : Integration slug (default: all)}
        {--event=* : Only these event ids}
        {--stuck=30 : Also replay events left received/processing for this many minutes}
        {--dry-run : List the events without queuing them}';

    protected $description = 'Queue failed (and stuck) ERP webhook events for processing again';

    public function handle(): int
    {
        $slug = $this->argument('integration');
        $config = $slug ? IntegrationConfig::where('slug', $slug)->first() : null;
        if ($slug && $config === null) {
            $this->error("Unknown integration: {$slug}");

            return self::FAILURE;
        }

        $stuckBefore = now()->subMinutes((int) $this->option('stuck'));
        $events = WebhookEvent::query()
            ->when($config, fn ($q) => $q->where('integration_config_id', $config->id))
            ->when($this->option('event'), fn ($q, $ids) => $q->whereIn('event_id', $ids))
            ->where(fn ($q) => $q->where('status', WebhookEventStatus::Failed)
                ->orWhere(fn ($q) => $q->whereIn('status', [WebhookEventStatus::Received, WebhookEventStatus::Processing])
                    ->where('updated_at', '<', $stuckBefore)))
            ->orderBy('id')
            ->get();

        $ids = $events->pluck('event_id')->implode(', ');
        if ($this->option('dry-run')) {
            $this->line('Eligible: '.$events->count().($ids ? " ({$ids})" : ''));

            return self::SUCCESS;
        }

        foreach ($events as $event) {
            $event->update(['status' => WebhookEventStatus::Received]);
            ProcessErpWebhookJob::dispatch($event->id);
        }
        $this->line('Queued '.$events->count().($ids ? " ({$ids})" : ''));

        return self::SUCCESS;
    }
}
