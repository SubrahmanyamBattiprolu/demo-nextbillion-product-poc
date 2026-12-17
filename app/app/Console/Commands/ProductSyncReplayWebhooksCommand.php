<?php

namespace App\Console\Commands;

use App\Models\IntegrationConfig;
use App\Sync\Webhooks\WebhookReplayService;
use Illuminate\Console\Command;

class ProductSyncReplayWebhooksCommand extends Command
{
    protected $signature = 'product-sync:replay-webhooks
        {integration? : Integration slug (default: all)}
        {--event=* : Only these event ids}
        {--stuck=30 : Also replay events left received/processing for this many minutes}
        {--dry-run : List the events without queuing them}';

    protected $description = 'Queue failed (and stuck) ERP webhook events for processing again';

    public function handle(WebhookReplayService $replays): int
    {
        $slug = $this->argument('integration');
        $config = $slug ? IntegrationConfig::where('slug', $slug)->first() : null;
        if ($slug && $config === null) {
            $this->error("Unknown integration: {$slug}");

            return self::FAILURE;
        }

        $events = $replays->eligible($config, (array) $this->option('event'), (int) $this->option('stuck'));
        $ids = $events->pluck('event_id')->implode(', ');
        if ($this->option('dry-run')) {
            $this->line('Eligible: '.$events->count().($ids ? " ({$ids})" : ''));

            return self::SUCCESS;
        }

        $replays->replay($events);
        $this->line('Queued '.$events->count().($ids ? " ({$ids})" : ''));

        return self::SUCCESS;
    }
}
