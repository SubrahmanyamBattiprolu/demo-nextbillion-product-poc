<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductWorkflowStatus;
use App\Models\EcommerceProduct;
use App\Models\ProductSyncState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Feature\Sync\Concerns\SyncTestHelpers;
use Tests\TestCase;

/**
 * Runs SyncProductJob on the real database queue with a real worker.
 */
class DatabaseQueueTest extends TestCase
{
    use RefreshDatabase, SyncTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
        // Backoff assertions compare available_at with now(): freeze the clock.
        $this->freezeSecond();
        Sleep::fake();
        $this->setUpSync();
        $this->fakeApis();
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default', '--stop-when-empty' => true, '--sleep' => 0]);
    }

    public function test_scan_and_worker_sync_the_catalog(): void
    {
        $this->scan();
        $this->assertSame(16, DB::table('jobs')->count());

        // A second scan while the jobs wait adds nothing (coalesced).
        $this->scan();
        $this->assertSame(16, DB::table('jobs')->count());

        $this->work();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(16, EcommerceProduct::count());
        $this->assertSame(16, ProductSyncState::where('workflow_status', ProductWorkflowStatus::Synced)->whereColumn('synced_hash', 'source_hash')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_retries_wait_for_their_backoff_and_end_in_failed_jobs(): void
    {
        config(['mock_apis.ecommerce.simulate_failures.skus' => ['ERP-0001']]);
        $this->scan();

        $this->work();
        $job = DB::table('jobs')->sole();
        $this->assertSame(now()->addSeconds(10)->getTimestamp(), (int) $job->available_at);
        $this->assertSame(15, EcommerceProduct::count());
        $this->assertSame(ProductWorkflowStatus::Retrying, $this->state('ERP-0001')->workflow_status);

        $this->work();
        $this->assertSame(1, DB::table('jobs')->count(), 'not yet due');
        $this->assertSame(1, $this->state('ERP-0001')->failed_attempts);

        $this->travel(11)->seconds();
        $this->work();
        $this->assertSame(now()->addSeconds(20)->getTimestamp(), (int) DB::table('jobs')->sole()->available_at);

        // The store recovers before the last attempt.
        config(['mock_apis.ecommerce.simulate_failures.skus' => []]);
        $this->travel(21)->seconds();
        $this->work();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0001')->workflow_status);
        $this->assertSame(16, EcommerceProduct::count());
    }

    public function test_exhausted_retries_are_recorded_in_failed_jobs(): void
    {
        config(['mock_apis.ecommerce.simulate_failures.skus' => ['ERP-0001']]);
        $this->scan();

        foreach ([0, 11, 21] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->work();
        }

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString('RetryableSyncException', DB::table('failed_jobs')->value('exception'));
        $this->assertSame(ProductWorkflowStatus::Failed, $this->state('ERP-0001')->workflow_status);
        $this->assertNull($this->state('ERP-0001')->synced_hash);
    }
}
