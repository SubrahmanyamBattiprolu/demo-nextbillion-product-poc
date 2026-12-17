<?php

namespace App\Sync\Webhooks;

use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Enums\SyncRunType;
use App\Enums\WebhookEventStatus;
use App\Models\IntegrationConfig;
use App\Models\SyncRun;
use App\Models\WebhookEvent;
use App\Sync\Contracts\ErpProductSource;
use App\Sync\Contracts\SyncQueue;
use App\Sync\Deletion\ProductDeletionService;
use App\Sync\Exceptions\ErpScanException;
use App\Sync\Exceptions\UnprocessableWebhookEvent;
use App\Sync\Observation\ObservationSequence;
use App\Sync\Observation\ProductObservationRecorder;
use App\Sync\Support\ErpTimestamp;
use App\Sync\SyncLogger;
use App\Sync\SyncRunLifecycle;
use App\Sync\SyncSettings;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Processes one stored ERP webhook event.
 *
 * The event is only a hint that a product changed: the product is re-fetched
 * from the ERP (deleted ones included) and recorded through
 * ProductObservationRecorder, exactly like a scan would. Old, duplicated or
 * reordered events therefore cannot push stale data; the recorder's ordering
 * guard covers races with scans.
 *
 * A deleted product is recorded as deleted in the ERP and goes through the
 * deletion threshold (webhook window). Each processing attempt gets its own
 * sync run (type webhook) so every decision is logged.
 */
final class ErpWebhookProcessor
{
    public function __construct(
        private readonly ErpProductSource $erp,
        private readonly ObservationSequence $sequence,
        private readonly SyncRunLifecycle $runs,
        private readonly ProductObservationRecorder $recorder,
        private readonly ProductDeletionService $deletion,
        private readonly SyncLogger $logger,
        private readonly SyncQueue $queue,
    ) {}

    /**
     * @throws ErpScanException the ERP could not be read; worth retrying
     * @throws UnprocessableWebhookEvent retrying will not help
     */
    public function process(int $webhookEventId): void
    {
        $event = $this->claim($webhookEventId);
        if ($event === null) {
            return;
        }

        $config = $event->integrationConfig;
        if (! $config->is_active) {
            $event->update(['status' => WebhookEventStatus::Ignored, 'last_error' => 'integration inactive', 'processed_at' => now()]);

            return;
        }

        $run = $this->runs->start($config, SyncRunType::Webhook);
        $event->update(['sync_run_id' => $run->id]);

        $seq = $this->sequence->next();
        try {
            $product = $this->erp->fetchProduct($config, $event->sku, SyncSettings::for($config));
        } catch (ErpScanException $e) {
            $this->runs->fail($run, $e->getMessage());
            $event->update(['status' => WebhookEventStatus::Received, 'last_error' => $e->getMessage()]);

            throw $e; // markFailed() records the final failure
        }

        if ($product === null) {
            $this->logger->record($run->id, $event->sku, SyncAction::Skip, SyncLogStatus::Skipped,
                "Webhook {$event->event_id} ({$event->type}): the ERP does not know this SKU");
            $this->runs->complete($run);
            $event->update(['status' => WebhookEventStatus::Ignored, 'last_error' => null, 'processed_at' => now()]);

            return;
        }

        $run->update(['total_fetched' => 1]);

        $product['deleted_at'] !== null
            ? $this->recordDeleted($config, $run, $product, $seq)
            : $this->recordPresent($config, $run, $event, $product, $seq);

        $event->update(['status' => WebhookEventStatus::Processed, 'last_error' => null, 'processed_at' => now()]);
    }

    /** Record that processing failed for good, unless the event was settled. */
    public function markFailed(int $webhookEventId, string $error): void
    {
        WebhookEvent::whereKey($webhookEventId)
            ->whereNotIn('status', [WebhookEventStatus::Processed->value, WebhookEventStatus::Ignored->value])
            ->update(['status' => WebhookEventStatus::Failed->value, 'last_error' => mb_substr($error, 0, 2000)]);
    }

    /** Null when the event is unknown or already settled. */
    private function claim(int $webhookEventId): ?WebhookEvent
    {
        return DB::transaction(function () use ($webhookEventId) {
            $event = WebhookEvent::whereKey($webhookEventId)->lockForUpdate()->first();
            if ($event === null || in_array($event->status, [WebhookEventStatus::Processed, WebhookEventStatus::Ignored], true)) {
                return null;
            }
            $event->update(['status' => WebhookEventStatus::Processing, 'attempts' => $event->attempts + 1]);

            return $event;
        });
    }

    /** @param  array<string, mixed>  $product */
    private function recordDeleted(IntegrationConfig $config, SyncRun $run, array $product, int $seq): void
    {
        $recorded = DB::transaction(fn () => $this->recorder->recordDeletions(
            $config, $run, [$product['sku'] => ['deleted_at' => ErpTimestamp::parse($product['deleted_at']) ?? now(), 'seq' => $seq]]
        ));
        $this->runs->complete($run);
        $this->deletion->evaluateExplicit($run->refresh(), $recorded);
    }

    /** @param  array<string, mixed>  $product */
    private function recordPresent(IntegrationConfig $config, SyncRun $run, WebhookEvent $event, array $product, int $seq): void
    {
        try {
            $hashes = $this->recorder->hashAll([$product], $config->hashConfig());
        } catch (InvalidArgumentException $e) {
            $this->runs->fail($run, $e->getMessage());
            $event->update(['status' => WebhookEventStatus::Failed, 'last_error' => $e->getMessage()]);

            throw new UnprocessableWebhookEvent($e->getMessage(), previous: $e);
        }

        $result = DB::transaction(fn () => $this->recorder->record($config, $run, [$product], $hashes, $config->filterConfig(), $seq, markSeen: false));
        $run->update(['queued_count' => $result['queued'], 'skipped_count' => $result['skipped'] + $result['stale']]);
        $this->runs->complete($run);

        foreach ($result['jobs'] as $job) {
            $this->queue->pushProduct($job);
        }
    }
}
