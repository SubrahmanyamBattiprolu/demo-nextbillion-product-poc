<?php

namespace App\Sync\Webhooks;

use App\Enums\WebhookEventStatus;
use App\Models\IntegrationConfig;
use App\Models\WebhookEvent;
use App\Sync\Contracts\SyncQueue;
use Illuminate\Database\Eloquent\Collection;

/** Queues failed and stuck webhook events for processing again. */
final class WebhookReplayService
{
    public function __construct(private readonly SyncQueue $queue) {}

    /**
     * Failed events, and events left received or processing for $stuckMinutes.
     *
     * @param  ?IntegrationConfig  $config  null = every integration
     * @param  list<string>  $eventIds  only these events; empty = all
     * @return Collection<int, WebhookEvent>
     */
    public function eligible(?IntegrationConfig $config, array $eventIds, int $stuckMinutes): Collection
    {
        return WebhookEvent::query()
            ->when($config, fn ($q) => $q->where('integration_config_id', $config->id))
            ->when($eventIds, fn ($q, $ids) => $q->whereIn('event_id', $ids))
            ->where(fn ($q) => $q->where('status', WebhookEventStatus::Failed)
                ->orWhere(fn ($q) => $q->whereIn('status', [WebhookEventStatus::Received, WebhookEventStatus::Processing])
                    ->where('updated_at', '<', now()->subMinutes($stuckMinutes))))
            ->orderBy('id')
            ->get();
    }

    /** @param  Collection<int, WebhookEvent>  $events */
    public function replay(Collection $events): void
    {
        foreach ($events as $event) {
            $event->update(['status' => WebhookEventStatus::Received]);
            $this->queue->pushWebhookEvent($event->id);
        }
    }
}
