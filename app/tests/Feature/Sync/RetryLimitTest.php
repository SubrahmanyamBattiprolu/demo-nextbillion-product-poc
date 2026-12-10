<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductWorkflowStatus;
use App\Jobs\SyncProductJob;
use App\Models\ErpProduct;
use App\Models\ProductSyncLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Feature\Sync\Concerns\SyncTestHelpers;
use Tests\TestCase;

/**
 * Automatic retries of a failed product are capped (retry.max_automatic_rounds,
 * default 3) across every path that re-queues it: scheduled retry-failed, full
 * scans after the cooldown, and the deletion step. Permanent store rejections
 * get no automatic rounds. An ERP change, a successful push or a forced retry
 * gets it moving again.
 */
class RetryLimitTest extends TestCase
{
    use RefreshDatabase, SyncTestHelpers;

    private const SKU = 'ERP-0001';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpSync();
        Queue::fake();
        Sleep::fake();
        $this->fakeApis();
    }

    private function storeRejects(?int $status = 503): void
    {
        config([
            'mock_apis.ecommerce.simulate_failures.skus' => $status === null ? [] : [self::SKU],
            'mock_apis.ecommerce.simulate_failures.status' => $status ?? 503,
        ]);
    }

    private function jobsFor(string $sku): int
    {
        return Queue::pushed(SyncProductJob::class, fn ($j) => $j->sku === $sku)->count();
    }

    /** Run the product's latest job until it gives up (seeded integration: 3 attempts). */
    private function failRound(): void
    {
        $job = $this->queuedJobFor(self::SKU);
        foreach (range(1, 3) as $_) {
            $this->runJob($job);
            if ($this->state(self::SKU)->workflow_status === ProductWorkflowStatus::Failed) {
                return;
            }
        }
        $this->fail('expected the product to end failed');
    }

    private function retryFailed(array $options = []): string
    {
        Artisan::call('product-sync:retry-failed', $options);

        return Artisan::output();
    }

    public function test_scheduled_retries_stop_after_the_cap_and_a_forced_retry_still_works(): void
    {
        $this->storeRejects();
        $this->scan();
        $this->failRound();
        $this->assertSame(0, $this->state(self::SKU)->retry_rounds);

        foreach ([1, 2, 3] as $round) {
            $this->travel(61)->minutes();
            $this->assertStringContainsString('Queued 1 ('.self::SKU.')', $this->retryFailed());
            $this->failRound();
            $this->assertSame($round, $this->state(self::SKU)->retry_rounds);
        }

        $this->travel(61)->minutes();
        $output = $this->retryFailed();
        $this->assertStringContainsString('Queued 0', $output);
        $this->assertStringContainsString('Needs manual retry (automatic retries used up): 1 ('.self::SKU.')', $output);
        $this->assertStringContainsString('Eligible: 0', $this->retryFailed(['--dry-run' => true]));
        $this->assertStringContainsString('Automatic retries used up', ProductSyncLog::where('sku', self::SKU)->latest('id')->value('message'));

        Artisan::call('product-sync:report', ['--json' => true]);
        $this->assertSame([self::SKU], json_decode(Artisan::output(), true)['needs_manual_retry']);

        // The store is fixed; an operator forces the retry.
        $this->storeRejects(null);
        $this->assertStringContainsString('Queued 1 ('.self::SKU.')', $this->retryFailed(['--force' => true]));
        $this->runJob($this->queuedJobFor(self::SKU));

        $state = $this->state(self::SKU);
        $this->assertSame([ProductWorkflowStatus::Synced, 0], [$state->workflow_status, $state->retry_rounds]);
    }

    public function test_full_scans_count_against_the_cap_and_an_erp_change_resets_it(): void
    {
        $this->storeRejects();
        $this->scan();
        $this->failRound();

        foreach ([1, 2, 3] as $round) {
            $this->travel(61)->minutes();
            $before = $this->jobsFor(self::SKU);
            $this->scan();
            $this->assertSame($before + 1, $this->jobsFor(self::SKU), "scan {$round} retries");
            $this->failRound();
        }

        $this->travel(61)->minutes();
        $before = $this->jobsFor(self::SKU);
        $this->scan();
        $this->assertSame($before, $this->jobsFor(self::SKU), 'no fourth automatic round');
        $this->assertSame(ProductWorkflowStatus::Failed, $this->state(self::SKU)->workflow_status);

        // New ERP data deserves a fresh start.
        ErpProduct::where('sku', self::SKU)->sole()->update(['price' => '12.34']);
        $this->scan();
        $this->assertSame($before + 1, $this->jobsFor(self::SKU));
        $this->assertSame(0, $this->state(self::SKU)->retry_rounds);
    }

    public function test_a_permanent_rejection_gets_no_automatic_retries(): void
    {
        $this->storeRejects(422);
        $this->scan();
        $this->runJob($this->queuedJobFor(self::SKU));

        $state = $this->state(self::SKU);
        $this->assertSame(ProductWorkflowStatus::Failed, $state->workflow_status);
        $this->assertSame(1, $state->failed_attempts, 'a permanent error fails at once');
        $this->assertSame(3, $state->retry_rounds);

        $this->travel(61)->minutes();
        $before = $this->jobsFor(self::SKU);
        $this->assertStringContainsString('Queued 0', $this->retryFailed());
        $this->scan();
        $this->assertSame($before, $this->jobsFor(self::SKU));

        $this->assertStringContainsString('Queued 1 ('.self::SKU.')', $this->retryFailed(['--force' => true]));
    }

    public function test_failed_deletions_are_capped_too(): void
    {
        $this->scan();
        $this->runAllQueuedJobs();
        ErpProduct::where('sku', self::SKU)->sole()->delete();
        $this->scan();
        $this->storeRejects();
        $this->failRound();
        $this->assertNotNull($this->state(self::SKU)->deletion_requested_at);

        foreach ([1, 2, 3] as $round) {
            $this->travel(61)->minutes();
            $before = $this->jobsFor(self::SKU);
            $this->scan();
            $this->assertSame($before + 1, $this->jobsFor(self::SKU), "deletion retry {$round}");
            $this->assertSame(ProductWorkflowStatus::PendingDeletion, $this->state(self::SKU)->workflow_status);
            $this->failRound();
        }

        $this->travel(61)->minutes();
        $before = $this->jobsFor(self::SKU);
        $this->scan();
        $this->retryFailed();
        $this->assertSame($before, $this->jobsFor(self::SKU));

        $this->storeRejects(null);
        $this->retryFailed(['--force' => true]);
        $this->runJob($this->queuedJobFor(self::SKU));
        $this->assertSame(ProductWorkflowStatus::Deleted, $this->state(self::SKU)->workflow_status);
    }

    public function test_the_cap_can_be_set_per_integration(): void
    {
        $this->config->update(['settings' => [...$this->config->settings, 'max_retry_rounds' => 0]]);
        $this->storeRejects();
        $this->scan();
        $this->failRound();

        $this->travel(61)->minutes();
        $this->assertStringContainsString('Queued 0', $this->retryFailed());
    }
}
