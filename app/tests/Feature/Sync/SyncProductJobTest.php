<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncLogStatus;
use App\Jobs\SyncProductJob;
use App\Models\EcommerceProduct;
use App\Models\ErpProduct;
use App\Models\ProductSyncLog;
use App\Models\SyncRun;
use App\Sync\Exceptions\PermanentSyncException;
use App\Sync\Exceptions\RetryableSyncException;
use App\Sync\Hashing\ProductHashService;
use App\Sync\SyncSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Sync\Concerns\SyncTestHelpers;
use Tests\TestCase;

class SyncProductJobTest extends TestCase
{
    use RefreshDatabase, SyncTestHelpers;

    private SyncRun $run;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSync();
        Queue::fake();
        Sleep::fake();
        $this->fakeApis();
        $this->run = $this->scan();
    }

    private function storeWrites(): int
    {
        return count(Http::recorded(fn (Request $r) => self::isStoreWrite($r)));
    }

    private function logs(string $sku): array
    {
        return ProductSyncLog::where('sku', $sku)->orderBy('id')->get()
            ->map(fn ($l) => [$l->attempt, $l->status->value, $l->http_status])->all();
    }

    /** Make the ERP product's desired state newer, as a scan would. */
    private function bumpDesiredState(string $sku, array $changes): void
    {
        $state = $this->state($sku);
        $payload = [...$state->desired_payload, ...$changes];
        $state->desired_payload = $payload;
        $state->source_hash = app(ProductHashService::class)->hash($payload, $this->config->hashConfig());
        $state->desired_version++;
        $state->save();
    }

    public function test_creates_the_product_in_the_store_and_marks_it_synced(): void
    {
        $this->runJob($this->queuedJobFor('ERP-0001'))->assertNotReleased();

        $product = EcommerceProduct::where('sku', 'ERP-0001')->sole();
        $this->assertSame(['Wireless Headphones', '129.99', 45, 'active'], [$product->title, $product->price, $product->inventory_quantity, $product->status->value]);

        $state = $this->state('ERP-0001');
        $this->assertSame(ProductWorkflowStatus::Synced, $state->workflow_status);
        $this->assertSame($state->source_hash, $state->synced_hash);
        $this->assertSame(1, $state->synced_version);
        $this->assertFalse($state->is_pending);
        $this->assertSame($product->id, $state->ecommerce_product_id);
        $this->assertNull($state->lease_token);
        $this->assertNull($state->queued_at);
        $this->assertSame([[1, 'success', 201]], $this->logs('ERP-0001'));
        $this->assertSame(1, $this->run->fresh()->created_count);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['sku'] === 'ERP-0001' && $r['title'] === 'Wireless Headphones');
    }

    public function test_updates_use_put_and_map_status(): void
    {
        $this->runJob($this->queuedJobFor('ERP-0001'));
        ErpProduct::where('sku', 'ERP-0001')->first()->update(['name' => 'Wireless Headphones II', 'status' => 'inactive']);
        $run = $this->scan();

        $this->runJob($this->queuedJobFor('ERP-0001'));

        $product = EcommerceProduct::where('sku', 'ERP-0001')->sole();
        $this->assertSame(['Wireless Headphones II', 'draft'], [$product->title, $product->status->value]);
        $this->assertSame(2, $this->state('ERP-0001')->synced_version);
        $this->assertSame(1, $run->fresh()->updated_count);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/products/ERP-0001'));
    }

    public function test_the_job_pushes_the_latest_desired_state_not_the_one_it_was_queued_for(): void
    {
        $job = $this->queuedJobFor('ERP-0001');
        ErpProduct::where('sku', 'ERP-0001')->first()->update(['price' => '111.00']);
        $this->assertSame(0, $this->scan()->queued_count, 'coalesced into the waiting job');

        $this->assertSame(1, $job->enqueuedVersion);
        $this->runJob($job);

        $this->assertSame('111.00', EcommerceProduct::where('sku', 'ERP-0001')->sole()->price);
        $this->assertSame(2, $this->state('ERP-0001')->synced_version);
        $this->assertFalse($this->state('ERP-0001')->is_pending);
    }

    public function test_duplicate_jobs_push_once(): void
    {
        $job = $this->queuedJobFor('ERP-0001');

        $this->runJob($job);
        $this->runJob($job);
        $this->runJob(new SyncProductJob($this->config->id, 'ERP-0001', 1, $this->run->id));

        $this->assertSame(1, $this->storeWrites());
        $this->assertSame([[1, 'success', 201], [2, 'skipped', null], [3, 'skipped', null]], $this->logs('ERP-0001'));
        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0001')->workflow_status);
    }

    public function test_a_job_waits_while_another_job_holds_the_product(): void
    {
        $state = $this->state('ERP-0001');
        $state->lease_token = (string) Str::uuid();
        $state->lease_expires_at = now()->addMinutes(5);
        $state->save();

        $this->runJob($this->queuedJobFor('ERP-0001'))->assertReleased(15);

        $this->assertSame(0, $this->storeWrites());
        $this->assertNotNull($this->state('ERP-0001')->queued_at);
        $this->assertSame(0, $this->state('ERP-0001')->failed_attempts, 'waiting is not a failure');
    }

    public function test_an_expired_lease_is_taken_over(): void
    {
        $state = $this->state('ERP-0001');
        $state->lease_token = (string) Str::uuid();
        $state->lease_expires_at = now()->subSecond();
        $state->save();

        $this->runJob($this->queuedJobFor('ERP-0001'))->assertNotReleased();

        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0001')->workflow_status);
    }

    public function test_a_store_timeout_is_retried_with_backoff_and_not_marked_synced(): void
    {
        $this->fakeApis(fn (Request $r) => self::isStoreWrite($r) ? Http::failedConnection('cURL error 28: Operation timed out after 10001 milliseconds') : null);

        $this->runJob($this->queuedJobFor('ERP-0001'))->assertReleased(10);

        $state = $this->state('ERP-0001');
        $this->assertSame(ProductWorkflowStatus::Retrying, $state->workflow_status);
        $this->assertSame(1, $state->failed_attempts);
        $this->assertNull($state->synced_hash);
        $this->assertTrue($state->is_pending);
        $this->assertNull($state->lease_token);
        $this->assertNotNull($state->queued_at, 'the waiting retry counts as the queued job');
        $this->assertStringContainsString('timed out', $state->last_error);
        $log = ProductSyncLog::where('sku', 'ERP-0001')->sole();
        $this->assertSame(SyncLogStatus::Failed, $log->status);
        $this->assertStringStartsWith('Will retry: Store request failed', $log->message);
        $this->assertSame(0, EcommerceProduct::count());
    }

    public function test_retries_recover_after_timeout_and_server_error(): void
    {
        $responses = [Http::failedConnection('timed out'), Http::response(['message' => 'Service Unavailable'], 503)];
        $this->fakeApis(function (Request $r) use (&$responses) {
            return self::isStoreWrite($r) ? array_shift($responses) : null;
        });
        $job = $this->queuedJobFor('ERP-0001');

        $this->runJob($job)->assertReleased(10);
        $this->runJob($job)->assertReleased(20);
        $this->runJob($job)->assertNotReleased();

        $state = $this->state('ERP-0001');
        $this->assertSame(ProductWorkflowStatus::Synced, $state->workflow_status);
        $this->assertSame(0, $state->failed_attempts);
        $this->assertNull($state->last_error);
        $this->assertSame([[1, 'failed', null], [2, 'failed', 503], [3, 'success', 201]], $this->logs('ERP-0001'));
    }

    public function test_retries_are_bounded(): void
    {
        // The real failure simulation of the mock store (503 for this SKU).
        config(['mock_apis.ecommerce.simulate_failures.skus' => ['ERP-0001']]);
        $job = $this->queuedJobFor('ERP-0001');

        $this->runJob($job)->assertReleased(10);
        $this->runJob($job)->assertReleased(20);
        $this->runJob($job)->assertFailedWith(RetryableSyncException::class);

        $state = $this->state('ERP-0001');
        $this->assertSame(ProductWorkflowStatus::Failed, $state->workflow_status);
        $this->assertSame(3, $state->failed_attempts, 'max_attempts is 3 in the seeded settings');
        $this->assertNull($state->synced_hash);
        $this->assertNull($state->queued_at);
        $this->assertTrue($state->is_pending);
        $this->assertStringContainsString('Simulated destination failure', $state->last_error);
        $this->assertSame(1, $this->run->fresh()->failed_count);
        $this->assertStringStartsWith('Gave up:', ProductSyncLog::where('sku', 'ERP-0001')->latest('id')->first()->message);
    }

    public function test_a_permanent_error_fails_at_once(): void
    {
        $this->fakeApis(fn (Request $r) => self::isStoreWrite($r) ? Http::response(['message' => 'The title field is required.'], 400) : null);

        $job = $this->runJob($this->queuedJobFor('ERP-0001'));

        $job->assertNotReleased();
        $job->assertFailedWith(PermanentSyncException::class);
        $this->assertSame(ProductWorkflowStatus::Failed, $this->state('ERP-0001')->workflow_status);
        $this->assertSame(1, $this->state('ERP-0001')->failed_attempts);
    }

    public function test_a_create_that_already_happened_becomes_an_update(): void
    {
        // e.g. an earlier create timed out on our side but succeeded in the store
        EcommerceProduct::factory()->create(['sku' => 'ERP-0001', 'title' => 'Old title']);

        $this->runJob($this->queuedJobFor('ERP-0001'));

        $this->assertSame('Wireless Headphones', EcommerceProduct::where('sku', 'ERP-0001')->sole()->title);
        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0001')->workflow_status);
        $this->assertStringStartsWith('updated_existing', ProductSyncLog::where('sku', 'ERP-0001')->sole()->message);
    }

    public function test_an_update_of_a_product_missing_from_the_store_recreates_it(): void
    {
        $this->runJob($this->queuedJobFor('ERP-0001'));
        EcommerceProduct::where('sku', 'ERP-0001')->delete();
        ErpProduct::where('sku', 'ERP-0001')->first()->update(['stock_quantity' => 1]);
        $this->scan();

        $this->runJob($this->queuedJobFor('ERP-0001'));

        $this->assertSame(1, EcommerceProduct::where('sku', 'ERP-0001')->sole()->inventory_quantity);
        $this->assertStringStartsWith('created_missing', ProductSyncLog::where('sku', 'ERP-0001')->latest('id')->first()->message);
    }

    public function test_a_change_during_the_push_stays_pending_and_is_queued_again(): void
    {
        $once = true;
        $this->fakeApis(function (Request $r) use (&$once) {
            if (self::isStoreWrite($r) && $once) {
                $once = false;
                $this->bumpDesiredState('ERP-0001', ['price' => '120.00']);
            }

            return null;
        });

        $this->runJob($this->queuedJobFor('ERP-0001'));

        $state = $this->state('ERP-0001');
        $this->assertSame(1, $state->synced_version, 'only the version actually pushed is synced');
        $this->assertTrue($state->is_pending);
        $this->assertSame(ProductWorkflowStatus::Queued, $state->workflow_status);
        Queue::assertPushed(SyncProductJob::class, fn ($j) => $j->sku === 'ERP-0001' && $j->enqueuedVersion === 2);

        $this->runJob($this->queuedJobFor('ERP-0001'));
        $this->assertSame('120.00', EcommerceProduct::where('sku', 'ERP-0001')->sole()->price);
        $this->assertSame(2, $this->state('ERP-0001')->synced_version);
    }

    public function test_an_older_push_cannot_move_synced_version_backwards(): void
    {
        $once = true;
        $this->fakeApis(function (Request $r) use (&$once) {
            if (self::isStoreWrite($r) && $once) {
                $once = false;
                $state = $this->state('ERP-0001');
                $state->synced_hash = str_repeat('f', 64);
                $state->synced_version = 5;
                $state->save();
            }

            return null;
        });

        $this->runJob($this->queuedJobFor('ERP-0001'));

        $state = $this->state('ERP-0001');
        $this->assertSame(5, $state->synced_version);
        $this->assertSame(str_repeat('f', 64), $state->synced_hash);
    }

    public function test_a_job_that_lost_its_lease_never_marks_the_product_synced(): void
    {
        // Job A claims version 1. While its request is in flight its lease
        // expires, the ERP data changes (version 2) and job B pushes version 2.
        // A's stale write then lands in the store last.
        $jobA = $this->queuedJobFor('ERP-0001');
        $interleaved = false;
        $this->fakeApis(function (Request $r) use (&$interleaved) {
            if (self::isStoreWrite($r) && ! $interleaved) {
                $interleaved = true;
                $state = $this->state('ERP-0001');
                $state->lease_expires_at = now()->subSecond();
                $state->save();
                $this->bumpDesiredState('ERP-0001', ['price' => '150.00']);
                $this->runJob(new SyncProductJob($this->config->id, 'ERP-0001', 2, $this->run->id));
                $this->assertSame('150.00', EcommerceProduct::where('sku', 'ERP-0001')->sole()->price);
            }

            return null; // A's request now reaches the store
        });

        $this->runJob($jobA);

        $state = $this->state('ERP-0001');
        $this->assertSame(2, $state->synced_version, 'A did not record version 1');
        $this->assertSame('129.99', EcommerceProduct::where('sku', 'ERP-0001')->sole()->price, 'stale write landed');
        $this->assertStringStartsWith('Lease lost', ProductSyncLog::where('sku', 'ERP-0001')->latest('id')->first()->message);

        // A queued a forced re-push of the latest state, which repairs the store.
        $force = Queue::pushed(SyncProductJob::class, fn ($j) => $j->forcePush)->sole();
        $this->runJob($force);
        $this->assertSame('150.00', EcommerceProduct::where('sku', 'ERP-0001')->sole()->price);
        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0001')->workflow_status);
        $this->assertSame('forced_repush', $this->state('ERP-0001')->last_decision_reason);
    }

    public function test_filters_are_applied_to_the_latest_state_when_the_job_runs(): void
    {
        $this->bumpDesiredState('ERP-0001', ['stock_quantity' => 0]);

        $this->runJob($this->queuedJobFor('ERP-0001'));

        $this->assertSame(0, $this->storeWrites());
        $this->assertSame(ProductWorkflowStatus::Skipped, $this->state('ERP-0001')->workflow_status);
        $this->assertSame('create_policy_rejected', $this->state('ERP-0001')->last_decision_reason);
    }

    public function test_a_job_for_an_unknown_product_does_nothing(): void
    {
        $this->runJob(new SyncProductJob($this->config->id, 'NOPE', 1, $this->run->id))->assertNotReleased();
        $this->runJob(new SyncProductJob(999999, 'ERP-0001', 1, $this->run->id))->assertNotReleased();

        $this->assertSame(0, $this->storeWrites());
    }

    public function test_an_unexpected_exception_frees_the_product_and_is_rethrown(): void
    {
        $this->fakeApis(fn (Request $r) => self::isStoreWrite($r) ? throw new RuntimeException('bug') : null);

        $job = $this->queuedJobFor('ERP-0001');
        try {
            $this->runJob($job);
            $this->fail('Expected exception');
        } catch (RuntimeException $e) {
            $this->assertSame('bug', $e->getMessage());
        }

        $state = $this->state('ERP-0001');
        $this->assertNull($state->lease_token);
        $this->assertNotNull($state->queued_at);

        $job->failed(new RuntimeException('bug'));
        $this->assertSame(ProductWorkflowStatus::Failed, $this->state('ERP-0001')->workflow_status);
        $this->assertSame('Job failed: bug', $this->state('ERP-0001')->last_error);
        $this->assertSame(1, $this->run->fresh()->failed_count);
    }

    public function test_job_and_timing_configuration(): void
    {
        $job = $this->queuedJobFor('ERP-0001');
        $settings = SyncSettings::for($this->config);

        $this->assertSame(60, $job->timeout);
        $this->assertTrue($job->failOnTimeout);
        $this->assertSame(3, $job->maxExceptions);
        $this->assertSame([10, 20, 40], $job->backoff());
        $this->assertTrue($job->retryUntil() > now()->addHours(11));
        $this->assertLessThan($settings->jobTimeoutSeconds, $settings->httpTimeoutSeconds);
        $this->assertLessThan($settings->leaseSeconds, $settings->jobTimeoutSeconds);

        $this->config->update(['settings' => [...$this->config->settings, 'timeout_seconds' => 999, 'max_attempts' => 99]]);
        $clamped = SyncSettings::for($this->config->fresh());
        $this->assertLessThan($clamped->jobTimeoutSeconds, $clamped->httpTimeoutSeconds);
        $this->assertSame(20, $clamped->maxAttempts);
        $this->assertSame([10, 20, 40, 80, 160, 320, 600, 600], array_map($settings->backoffSeconds(...), range(1, 8)));
    }
}
