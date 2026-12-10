<?php

namespace App\Jobs;

use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Enums\WebhookEventStatus;
use App\Models\SyncRun;
use App\Models\WebhookEvent;
use App\Sync\Clients\ErpProductClient;
use App\Sync\Exceptions\ErpScanException;
use App\Sync\ObservationSequence;
use App\Sync\ProductDeletionService;
use App\Sync\ProductObservationRecorder;
use App\Sync\SyncLogger;
use App\Sync\SyncSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Process one stored ERP webhook event.
 *
 * The event is only a hint that a product changed: the job re-fetches the
 * product from the ERP (deleted ones included) and records what it gets
 * through ProductObservationRecorder, exactly like a scan would. Old,
 * duplicated or reordered events therefore cannot push stale data; the
 * recorder's updated_at guard covers races with scans.
 *
 * A deleted product is recorded as deleted in the ERP and goes through the
 * deletion threshold (webhook window). Each processing attempt gets its own
 * sync run (type webhook) so every decision is logged.
 */
class ProcessErpWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout = 60;

    public function __construct(public int $webhookEventId)
    {
        $this->tries = (int) config('product_sync.webhooks.max_attempts');
        $this->onQueue(config('product_sync.queue'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 60, 120];
    }

    public function handle(ErpProductClient $erp, ProductObservationRecorder $recorder, ProductDeletionService $deletion): void
    {
        $event = DB::transaction(function () {
            $event = WebhookEvent::whereKey($this->webhookEventId)->lockForUpdate()->first();
            if ($event === null || in_array($event->status, [WebhookEventStatus::Processed, WebhookEventStatus::Ignored], true)) {
                return null;
            }
            $event->update(['status' => WebhookEventStatus::Processing, 'attempts' => $event->attempts + 1]);

            return $event;
        });
        if ($event === null) {
            return;
        }

        $config = $event->integrationConfig;
        if (! $config->is_active) {
            $event->update(['status' => WebhookEventStatus::Ignored, 'last_error' => 'integration inactive', 'processed_at' => now()]);

            return;
        }
        $settings = SyncSettings::for($config);

        $run = SyncRun::create([
            'integration_config_id' => $config->id,
            'type' => SyncRunType::Webhook,
            'status' => SyncRunStatus::Running,
            'filters' => $config->filters,
            'started_at' => now(),
            'heartbeat_at' => now(),
        ]);
        $event->update(['sync_run_id' => $run->id]);

        $seq = ObservationSequence::next();
        try {
            $product = $erp->fetchProduct($config->erp_base_url, $event->sku, $settings);
        } catch (ErpScanException $e) {
            $this->finishRun($run, SyncRunStatus::Failed, $e->getMessage());
            $event->update(['status' => WebhookEventStatus::Received, 'last_error' => $e->getMessage()]);

            throw $e; // retried with backoff; failed() records the final failure
        }

        if ($product === null) {
            SyncLogger::record($run->id, $event->sku, SyncAction::Skip, SyncLogStatus::Skipped,
                "Webhook {$event->event_id} ({$event->type}): the ERP does not know this SKU");
            $this->finishRun($run, SyncRunStatus::Completed, null);
            $event->update(['status' => WebhookEventStatus::Ignored, 'last_error' => null, 'processed_at' => now()]);

            return;
        }

        $run->update(['total_fetched' => 1]);

        if ($product['deleted_at'] !== null) {
            $recorded = DB::transaction(fn () => $recorder->recordDeletions(
                $config, $run, [$event->sku => ['deleted_at' => ProductObservationRecorder::timestamp($product['deleted_at']) ?? now(), 'seq' => $seq]]
            ));
            $this->finishRun($run, SyncRunStatus::Completed, null);
            $deletion->evaluateExplicit($run->refresh(), $recorded);
        } else {
            try {
                $hashes = $recorder->hashAll([$product], $config->hashConfig());
            } catch (InvalidArgumentException $e) {
                $this->finishRun($run, SyncRunStatus::Failed, $e->getMessage());
                $event->update(['status' => WebhookEventStatus::Failed, 'last_error' => $e->getMessage()]);
                $this->fail($e);

                return;
            }
            $result = DB::transaction(fn () => $recorder->record($config, $run, [$product], $hashes, $config->filterConfig(), $seq, markSeen: false));
            $run->update(['queued_count' => $result['queued'], 'skipped_count' => $result['skipped'] + $result['stale']]);
            $this->finishRun($run, SyncRunStatus::Completed, null);
            foreach ($result['jobs'] as $job) {
                dispatch($job);
            }
        }

        $event->update(['status' => WebhookEventStatus::Processed, 'last_error' => null, 'processed_at' => now()]);
    }

    public function failed(?Throwable $e): void
    {
        WebhookEvent::whereKey($this->webhookEventId)
            ->whereNotIn('status', [WebhookEventStatus::Processed->value, WebhookEventStatus::Ignored->value])
            ->update(['status' => WebhookEventStatus::Failed->value, 'last_error' => mb_substr((string) $e?->getMessage(), 0, 2000)]);
    }

    private function finishRun(SyncRun $run, SyncRunStatus $status, ?string $error): void
    {
        $run->update([
            'status' => $status,
            'finished_at' => now(),
            'heartbeat_at' => now(),
            'error_message' => $error === null ? null : mb_substr($error, 0, 2000),
        ]);
    }
}
