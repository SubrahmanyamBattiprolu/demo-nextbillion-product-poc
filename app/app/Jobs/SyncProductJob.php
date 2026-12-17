<?php

namespace App\Jobs;

use App\Sync\Push\ProductPushService;
use App\Sync\Push\PushResultRecorder;
use App\Sync\Push\PushTarget;
use App\Sync\SyncSettings;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Pushes one product (integration + SKU) to the store.
 *
 * The job carries only identifiers; ProductPushService re-reads the latest
 * desired state, pushes it and says whether to retry or fail the job.
 */
class SyncProductJob implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    public bool $failOnTimeout = true;

    public int $maxExceptions;

    public function __construct(
        public int $integrationConfigId,
        public string $sku,
        /** desired_version when queued; for logging only, the job always uses the latest. */
        public int $enqueuedVersion,
        public int $syncRunId,
        /** Push even if unchanged (after a lost lease the store may hold an older write). */
        public bool $forcePush = false,
    ) {
        $this->timeout = SyncSettings::for()->jobTimeoutSeconds;
        $this->maxExceptions = max(1, (int) config('product_sync.job.max_exceptions'));
        $this->onConnection(config('product_sync.queue_connection'));
        $this->onQueue(config('product_sync.queue'));
    }

    /** Bounds the job overall, including waiting for leases. Attempts are bounded by maxExceptions and max_attempts. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes((int) config('product_sync.job.retry_until_minutes'));
    }

    /**
     * Backoff for unexpected exceptions (pushes manage their own backoff).
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        $settings = SyncSettings::for();

        return array_map(fn (int $n) => $settings->backoffSeconds($n), range(1, $this->maxExceptions));
    }

    public function handle(ProductPushService $pushes): void
    {
        $outcome = $pushes->push($this->target());

        if ($outcome->failure !== null) {
            $this->fail($outcome->failure);
        } elseif ($outcome->retryAfterSeconds !== null) {
            $this->release($outcome->retryAfterSeconds);
        }
    }

    /** Called by the queue when the job fails for good (also after $this->fail()). */
    public function failed(Throwable $e): void
    {
        // The queue calls failed() without injecting dependencies.
        app(PushResultRecorder::class)->recordJobFailure($this->target(), $e);
    }

    private function target(): PushTarget
    {
        return new PushTarget($this->integrationConfigId, $this->sku, $this->syncRunId, $this->forcePush);
    }
}
