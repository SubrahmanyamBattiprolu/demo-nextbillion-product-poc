<?php

namespace Tests\Feature\Sync;

use App\Enums\DeletionStatus;
use App\Enums\EcommerceProductStatus;
use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncAction;
use App\Enums\SyncRunStatus;
use App\Jobs\SyncProductJob;
use App\Models\EcommerceProduct;
use App\Models\ErpProduct;
use App\Models\IntegrationConfig;
use App\Models\ProductSyncLog;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\Deletion\DeletionReporter;
use App\Sync\Deletion\ProductDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Sync\Concerns\SyncTestHelpers;
use Tests\TestCase;

class DeletionTest extends TestCase
{
    use RefreshDatabase, SyncTestHelpers;

    private const SYNCED = 16;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpSync();
        Queue::fake();
        Sleep::fake();
        $this->fakeApis();

        // Baseline: 16 products created in the store.
        $this->scan();
        $this->runAllQueuedJobs();
        $this->assertSame(self::SYNCED, ProductSyncState::where('workflow_status', ProductWorkflowStatus::Synced)->count());
    }

    private function removeFromErp(string ...$skus): void
    {
        ErpProduct::whereIn('sku', $skus)->get()->each->delete();
    }

    private function deletionLogs(?string $sku = null): array
    {
        return ProductSyncLog::where('action', SyncAction::Delete)
            ->when($sku, fn ($q) => $q->where('sku', $sku))
            ->orderBy('id')->get()
            ->map(fn ($l) => "{$l->sku} {$l->status->value}: {$l->message}")->all();
    }

    private function storeStatus(string $sku): string
    {
        return EcommerceProduct::where('sku', $sku)->sole()->status->value;
    }

    private function setDeletionSettings(array $deletion): void
    {
        $this->config->update(['settings' => [...$this->config->settings, 'deletion' => $deletion]]);
    }

    private function storeWrites(string $sku): int
    {
        return count(Http::recorded(fn (Request $r) => self::isStoreWrite($r) && str_contains($r->url(), $sku)));
    }

    // ----- incomplete scans never delete ----------------------------------

    public function test_a_failed_scan_never_deletes(): void
    {
        $this->removeFromErp('ERP-0001', 'ERP-0012');
        $this->fakeApis(fn (Request $r) => self::isErpPage($r, 2) ? Http::failedConnection('timed out') : null);
        $pushedBefore = Queue::pushed(SyncProductJob::class)->count();

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Failed, $run->status);
        $this->assertNull($run->deletion_status);
        $this->assertSame(0, ProductSyncState::whereNotNull('deletion_requested_at')->count());
        $this->assertSame([], $this->deletionLogs());
        $this->assertSame($pushedBefore, Queue::pushed(SyncProductJob::class)->count());
        $this->assertSame(self::SYNCED, EcommerceProduct::where('status', EcommerceProductStatus::Active)->count());
        Storage::disk('local')->assertMissing(DeletionReporter::path($run));
    }

    public function test_a_scan_that_fails_validation_never_deletes(): void
    {
        $this->removeFromErp('ERP-0001');
        // Page 2 claims more products than it returns: the snapshot is incomplete.
        $this->fakeApis(function (Request $r) {
            if (! self::isErpPage($r, 2)) {
                return null;
            }
            $json = json_decode((string) $this->forwardToMockApi($r)->wait()->getBody(), true);
            array_pop($json['data']);

            return Http::response($json);
        });

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Failed, $run->status);
        $this->assertNull($run->deletion_status);
        $this->assertSame(0, ProductSyncState::whereNotNull('deletion_requested_at')->count());
    }

    public function test_ineligible_runs_are_refused(): void
    {
        $service = app(ProductDeletionService::class);
        $completed = SyncRun::where('status', SyncRunStatus::Completed)->sole();

        $cases = [
            'scan status is failed' => ['status' => SyncRunStatus::Failed],
            'scan status is running' => ['status' => SyncRunStatus::Running],
            'not every page was fetched' => ['status' => SyncRunStatus::Completed, 'pages_fetched' => 1],
            'product count does not match' => ['status' => SyncRunStatus::Completed, 'total_fetched' => 19],
        ];
        foreach ($cases as $reason => $attributes) {
            $run = SyncRun::factory()->for($this->config)->create([
                'pages_fetched' => 2, 'total_pages' => 2, 'expected_total' => 20, 'total_fetched' => 20, ...$attributes,
            ]);
            try {
                $service->evaluate($run);
                $this->fail("Expected refusal: {$reason}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($reason, $e->getMessage());
            }
            $run->delete();
        }

        $this->scan(); // newer completed scan
        $this->expectExceptionMessage('a newer completed scan exists');
        $service->evaluate($completed->fresh());
    }

    // ----- successful scans detect missing products ------------------------

    public function test_a_completed_scan_detects_and_archives_missing_products(): void
    {
        $this->removeFromErp('ERP-0001');

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Completed, $run->status);
        $this->assertSame(DeletionStatus::Scheduled, $run->deletion_status);
        $this->assertSame(1, $run->deletion_candidates);
        $state = $this->state('ERP-0001');
        $this->assertSame(ProductWorkflowStatus::PendingDeletion, $state->workflow_status);
        $this->assertSame($run->id, $state->deletion_run_id);
        Queue::assertPushed(SyncProductJob::class, fn ($j) => $j->sku === 'ERP-0001' && $j->syncRunId === $run->id);
        $this->assertSame(["ERP-0001 pending: Deletion scheduled: missing from completed scan {$run->uuid}"], $this->deletionLogs());

        $report = json_decode(Storage::disk('local')->get(DeletionReporter::path($run)), true);
        $this->assertSame('scheduled', $report['decision']);
        $this->assertSame(['ERP-0001'], array_column($report['candidates'], 'sku'));
        $this->assertSame(16, $report['in_scope']);

        $this->runAllQueuedJobs();

        $state = $this->state('ERP-0001');
        $this->assertSame(ProductWorkflowStatus::Deleted, $state->workflow_status);
        $this->assertNotNull($state->tombstoned_at);
        $this->assertNull($state->synced_hash);
        $this->assertFalse($state->is_pending);
        $this->assertSame('archived', $this->storeStatus('ERP-0001'), 'soft deletion: archived, not removed');
        $this->assertSame(1, $run->fresh()->deleted_count);
        $this->assertSame('ERP-0001 success: archived; tombstoned', $this->deletionLogs('ERP-0001')[1]);
    }

    public function test_out_of_scope_and_filtered_products_are_excluded(): void
    {
        // ERP-0003: its last change was held back by the update filter (deferred).
        ErpProduct::where('sku', 'ERP-0003')->first()->update(['status' => 'discontinued']);
        $this->scan();
        $this->assertSame(ProductWorkflowStatus::Deferred, $this->state('ERP-0003')->workflow_status);

        // ERP-0005: a job is pushing it right now.
        $state = $this->state('ERP-0005');
        $state->lease_token = (string) Str::uuid();
        $state->lease_expires_at = now()->addMinutes(5);
        $state->save();

        // Another integration's product with the same SKU, synced and never seen by this integration.
        $other = IntegrationConfig::factory()->create();
        $foreign = ProductSyncState::create(['integration_config_id' => $other->id, 'sku' => 'ERP-0006']);
        $foreign->markSynced(str_repeat('a', 64));

        // ERP-0004 was never created in the store (create policy): out of scope.
        $this->removeFromErp('ERP-0003', 'ERP-0004', 'ERP-0005', 'ERP-0006');
        $run = $this->scan();

        $this->assertSame(DeletionStatus::Scheduled, $run->deletion_status);
        $this->assertSame(['ERP-0006'], array_column($run->deletion_report['candidates'], 'sku'));
        $this->assertSame(
            ['ERP-0003' => 'filtered (deferred)', 'ERP-0005' => 'in_progress (a job holds the product)'],
            array_column($run->deletion_report['excluded'], 'reason', 'sku'),
        );
        $this->assertNull($this->state('ERP-0004')->deletion_requested_at);
        $this->assertNull($foreign->fresh()->deletion_requested_at);
        $this->assertContains('ERP-0003 skipped: Not deleted: filtered (deferred)', $this->deletionLogs());
        $this->assertSame([], $this->deletionLogs('ERP-0004'));
    }

    // ----- threshold breaches halt deletion --------------------------------

    public function test_exceeding_the_percentage_threshold_halts_deletion(): void
    {
        // 4 of 16 synced products = 25% > 20%.
        $this->removeFromErp('ERP-0001', 'ERP-0002', 'ERP-0003', 'ERP-0005');
        $pushedBefore = Queue::pushed(SyncProductJob::class)->count();

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Completed, $run->status);
        $this->assertSame(DeletionStatus::Review, $run->deletion_status);
        $this->assertSame(4, $run->deletion_candidates);
        $this->assertSame(0, ProductSyncState::whereNotNull('deletion_requested_at')->count());
        $this->assertSame($pushedBefore, Queue::pushed(SyncProductJob::class)->count());
        $this->assertSame(self::SYNCED, EcommerceProduct::where('status', EcommerceProductStatus::Active)->count());
        $this->assertCount(4, array_filter($this->deletionLogs(), fn ($l) => str_contains($l, 'threshold exceeded, held for review')));

        $report = json_decode(Storage::disk('local')->get(DeletionReporter::path($run)), true);
        $this->assertSame('deletion_review', $report['decision']);
        $this->assertSame(25, (int) $report['threshold']['candidate_percent']);
        $this->assertSame(['ERP-0001', 'ERP-0002', 'ERP-0003', 'ERP-0005'], array_column($report['candidates'], 'sku'));

        // The next scan reaches the same verdict and still deletes nothing.
        $this->assertSame(DeletionStatus::Review, $this->scan()->deletion_status);
        $this->assertSame(0, ProductSyncState::whereNotNull('deletion_requested_at')->count());
    }

    public function test_exceeding_the_count_threshold_halts_deletion(): void
    {
        $this->setDeletionSettings(['max_count' => 2, 'max_percent' => 100]);
        $this->removeFromErp('ERP-0001', 'ERP-0002', 'ERP-0003');

        $this->assertSame(DeletionStatus::Review, $this->scan()->deletion_status);

        $this->setDeletionSettings(['max_count' => 3, 'max_percent' => 100]);
        $this->assertSame(DeletionStatus::Scheduled, $this->scan()->deletion_status);
    }

    public function test_an_emptied_catalog_is_held_for_review(): void
    {
        ErpProduct::query()->get()->each->delete();

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Completed, $run->status);
        $this->assertSame(0, $run->expected_total);
        $this->assertSame(DeletionStatus::Review, $run->deletion_status);
        $this->assertSame(self::SYNCED, $run->deletion_candidates);
    }

    public function test_a_reviewed_run_can_be_approved_only_while_it_is_the_newest(): void
    {
        $this->removeFromErp('ERP-0001', 'ERP-0002', 'ERP-0003', 'ERP-0005');
        $run = $this->scan();

        $this->artisan('product-sync:approve-deletions', ['run' => $run->uuid, '--force' => true])
            ->expectsOutput('Scheduled 4 deletion(s).')
            ->assertSuccessful();
        $this->assertSame(DeletionStatus::Approved, $run->fresh()->deletion_status);
        $this->artisan('product-sync:approve-deletions', ['run' => $run->uuid, '--force' => true])->assertFailed();

        $this->runAllQueuedJobs();
        $this->assertSame(4, ProductSyncState::where('workflow_status', ProductWorkflowStatus::Deleted)->count());
        $this->assertSame(4, $run->fresh()->deleted_count);

        // A review superseded by a newer scan cannot be approved.
        $this->removeFromErp('ERP-0006', 'ERP-0007', 'ERP-0008');
        $review = $this->scan();
        $this->assertSame(DeletionStatus::Review, $review->deletion_status);
        $this->scan();
        $this->artisan('product-sync:approve-deletions', ['run' => $review->uuid, '--force' => true])
            ->expectsOutputToContain('a newer completed scan exists')
            ->assertFailed();
    }

    public function test_deletion_can_be_disabled(): void
    {
        $this->setDeletionSettings(['enabled' => false]);
        $this->removeFromErp('ERP-0001');

        $run = $this->scan();

        $this->assertSame(DeletionStatus::Disabled, $run->deletion_status);
        $this->assertNull($this->state('ERP-0001')->deletion_requested_at);
        $this->assertSame(['ERP-0001 skipped: Not deleted: deletion is disabled'], $this->deletionLogs());
    }

    // ----- repeated runs are safe ------------------------------------------

    public function test_repeated_scans_and_jobs_delete_once(): void
    {
        $this->removeFromErp('ERP-0001');
        $first = $this->scan();
        $jobsAfterFirst = Queue::pushed(SyncProductJob::class)->count();

        $second = $this->scan();
        $this->assertSame(DeletionStatus::NoCandidates, $second->deletion_status);
        $this->assertSame(['ERP-0001'], array_column($second->deletion_report['already_pending'], 'sku'));
        $this->assertSame($jobsAfterFirst, Queue::pushed(SyncProductJob::class)->count(), 'no second job while one waits');
        $this->assertSame($first->id, $this->state('ERP-0001')->deletion_run_id);

        $this->runAllQueuedJobs();
        $job = $this->queuedJobFor('ERP-0001');
        $this->runJob($job);
        $this->runJob($job);

        $third = $this->scan();
        $this->assertSame(DeletionStatus::NoCandidates, $third->deletion_status);
        $this->assertSame([], $third->deletion_report['already_pending']);
        $this->assertSame(1, $this->storeWrites('ERP-0001'), 'archived exactly once');
        $this->assertSame(1, $first->fresh()->deleted_count);
        $this->assertCount(1, array_filter($this->deletionLogs('ERP-0001'), fn ($l) => str_contains($l, 'Deletion scheduled')));
        $this->assertSame(ProductWorkflowStatus::Deleted, $this->state('ERP-0001')->workflow_status);
    }

    public function test_a_lost_deletion_job_is_requeued_by_a_later_scan(): void
    {
        $this->removeFromErp('ERP-0001');
        $this->scan();
        $count = Queue::pushed(SyncProductJob::class)->count();

        $this->travel(31)->minutes();
        $this->scan();

        $this->assertSame($count + 1, Queue::pushed(SyncProductJob::class)->count());
    }

    // ----- reappearing products --------------------------------------------

    public function test_a_product_that_reappears_before_deletion_is_kept(): void
    {
        $this->removeFromErp('ERP-0001');
        $this->scan();
        ErpProduct::withTrashed()->where('sku', 'ERP-0001')->first()->restore();
        $this->scan();

        $this->runAllQueuedJobs();

        $this->assertNull($this->state('ERP-0001')->deletion_requested_at);
        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0001')->workflow_status);
        $this->assertSame('active', $this->storeStatus('ERP-0001'));
        $this->assertContains('ERP-0001 skipped: Deletion cancelled: product is present in the ERP again', $this->deletionLogs());
    }

    public function test_a_tombstoned_product_that_reappears_is_restored(): void
    {
        $this->removeFromErp('ERP-0001');
        $this->scan();
        $this->runAllQueuedJobs();
        $this->assertSame('archived', $this->storeStatus('ERP-0001'));

        ErpProduct::withTrashed()->where('sku', 'ERP-0001')->first()->restore();
        $this->scan();
        $this->runAllQueuedJobs();

        $state = $this->state('ERP-0001');
        $this->assertNull($state->tombstoned_at);
        $this->assertSame(ProductWorkflowStatus::Synced, $state->workflow_status);
        $this->assertSame('active', $this->storeStatus('ERP-0001'));
        $this->assertSame('updated_existing version 1', ProductSyncLog::where('sku', 'ERP-0001')->latest('id')->first()->message);
    }

    public function test_a_product_that_reappears_while_being_archived_is_restored(): void
    {
        $this->removeFromErp('ERP-0001');
        $this->scan();
        $once = true;
        $this->fakeApis(function (Request $r) use (&$once) {
            if ($once && self::isStoreWrite($r) && str_contains($r->url(), 'ERP-0001')) {
                $once = false;
                ErpProduct::withTrashed()->where('sku', 'ERP-0001')->first()->restore();
                // What a concurrent scan does when it sees the product again.
                $state = $this->state('ERP-0001');
                $state->deletion_requested_at = null;
                $state->deletion_run_id = null;
                $state->save();
            }

            return null;
        });

        $this->runAllQueuedJobs();

        $this->assertNull($this->state('ERP-0001')->tombstoned_at);
        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0001')->workflow_status);
        $this->assertSame('active', $this->storeStatus('ERP-0001'));
    }

    public function test_the_job_rechecks_the_snapshot_before_deleting(): void
    {
        $this->removeFromErp('ERP-0001');
        $run = $this->scan();
        $run->update(['status' => SyncRunStatus::Failed]);

        $this->runAllQueuedJobs();

        $this->assertNull($this->state('ERP-0001')->tombstoned_at);
        $this->assertSame('active', $this->storeStatus('ERP-0001'));
        $this->assertContains('ERP-0001 skipped: Deletion cancelled: the snapshot no longer justifies it', $this->deletionLogs());
    }

    public function test_a_failed_deletion_can_be_retried(): void
    {
        $this->removeFromErp('ERP-0001');
        $this->scan();
        config(['mock_apis.ecommerce.simulate_failures.skus' => ['ERP-0001']]);
        $job = $this->queuedJobFor('ERP-0001');
        $this->runJob($job)->assertReleased(10);
        $this->runJob($job)->assertReleased(20);
        $this->runJob($job)->assertFailed();
        $this->assertSame(ProductWorkflowStatus::Failed, $this->state('ERP-0001')->workflow_status);
        $this->assertNotNull($this->state('ERP-0001')->deletion_requested_at, 'still pending deletion');

        config(['mock_apis.ecommerce.simulate_failures.skus' => []]);
        $this->artisan('product-sync:retry-failed', ['--force' => true])->assertSuccessful();
        $this->runJob($this->queuedJobFor('ERP-0001'));

        $this->assertSame(ProductWorkflowStatus::Deleted, $this->state('ERP-0001')->workflow_status);
        $this->assertSame('archived', $this->storeStatus('ERP-0001'));
    }
}
