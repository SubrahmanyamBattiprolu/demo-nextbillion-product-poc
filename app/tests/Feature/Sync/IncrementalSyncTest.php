<?php

namespace Tests\Feature\Sync;

use App\Enums\DeletionStatus;
use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Jobs\SyncProductJob;
use App\Models\EcommerceProduct;
use App\Models\ErpProduct;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\Deletion\DeletionReporter;
use App\Sync\Exceptions\ScanAlreadyRunning;
use App\Sync\Observation\ObservationSequence;
use App\Sync\Observation\ProductObservationRecorder;
use App\Sync\Scan\IncrementalSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Feature\Sync\Concerns\SyncTestHelpers;
use Tests\TestCase;

class IncrementalSyncTest extends TestCase
{
    use RefreshDatabase, SyncTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        // ERP updated_at values drive the feed: keep them deterministic.
        $this->freezeSecond();
        Storage::fake('local');
        $this->setUpSync();
        Queue::fake();
        Sleep::fake();
        $this->fakeApis();

        $this->scan();
        $this->runAllQueuedJobs();
    }

    private function incremental(): SyncRun
    {
        return app(IncrementalSyncService::class)->runIncremental($this->config->fresh());
    }

    private function updateErp(string $sku, array $attributes): void
    {
        ErpProduct::where('sku', $sku)->sole()->update($attributes);
    }

    private static function isFeed(Request $r): bool
    {
        return str_contains($r->url(), '/api/mock/erp/products/changes');
    }

    private function cursor(): ?string
    {
        return $this->config->fresh()->sync_cursor_updated_at?->toIso8601String();
    }

    public function test_the_first_run_reads_the_whole_feed_and_saves_the_cursor(): void
    {
        $run = $this->incremental();

        $this->assertSame([SyncRunType::Incremental, SyncRunStatus::Completed], [$run->type, $run->status]);
        $this->assertSame(20, $run->total_fetched);
        $this->assertSame(0, $run->queued_count, 'nothing changed since the full scan');
        $this->assertNull($run->cursor['from']);
        $last = ErpProduct::orderByDesc('updated_at')->orderByDesc('id')->first();
        // assertEquals: MySQL JSON columns reorder object keys.
        $this->assertEquals(['updated_at' => $last->updated_at->toIso8601String(), 'id' => $last->id], $run->cursor['to']);
        $this->assertSame($last->updated_at->toIso8601String(), $this->cursor());
        $this->assertNull($run->deletion_status);
    }

    public function test_later_runs_read_only_changes_since_the_cursor(): void
    {
        $this->incremental();
        $this->travel(5)->minutes();
        $this->updateErp('ERP-0002', ['price' => '99.99']);
        $this->travel(5)->minutes();
        $pushed = Queue::pushed(SyncProductJob::class)->count();

        $run = $this->incremental();

        // The cursor was still at the seed time, so the 2-minute overlap re-reads
        // the 19 unchanged products too; only the change is queued.
        $this->assertSame(20, $run->total_fetched);
        $this->assertSame(1, $run->queued_count);
        $this->assertSame($pushed + 1, Queue::pushed(SyncProductJob::class)->count());
        $this->runAllQueuedJobs();
        $this->assertSame('99.99', EcommerceProduct::where('sku', 'ERP-0002')->value('price'));

        $again = $this->incremental();
        $this->assertSame(1, $again->total_fetched, 'the cursor moved: only the overlap window is re-read');
        $this->assertSame(0, $again->queued_count, 're-reading is harmless');
        $this->assertSame(Queue::pushed(SyncProductJob::class)->count(), $pushed + 1);
    }

    public function test_the_overlap_catches_a_change_written_behind_the_cursor(): void
    {
        $this->incremental();
        $this->travel(5)->minutes();
        $this->updateErp('ERP-0002', ['price' => '50.00']);
        $this->incremental(); // cursor = now

        // An ERP transaction that committed late, stamped 60 s before the cursor.
        $this->travel(-60)->seconds();
        $this->updateErp('ERP-0003', ['price' => '51.00']);
        $this->travel(61)->seconds();

        $run = $this->incremental();
        $this->assertSame(1, $run->queued_count);
        $this->assertSame('51.00', $this->state('ERP-0003')->desired_payload['price']);
    }

    public function test_a_deletion_in_the_feed_archives_the_product_without_a_full_scan(): void
    {
        $this->incremental();
        $this->travel(5)->minutes();
        ErpProduct::where('sku', 'ERP-0001')->sole()->delete();

        $run = $this->incremental();

        $this->assertSame(DeletionStatus::Scheduled, $run->deletion_status);
        $this->assertSame('deleted_in_erp (incremental)', $run->deletion_report['source']);
        $state = $this->state('ERP-0001');
        $this->assertSame(ProductWorkflowStatus::PendingDeletion, $state->workflow_status);
        $this->assertNotNull($state->source_deleted_at);
        $this->assertSame(SyncRunType::Full, SyncRun::find($state->last_seen_run_id)->type, 'no full scan involved');

        $this->runAllQueuedJobs();

        $this->assertSame(ProductWorkflowStatus::Deleted, $this->state('ERP-0001')->workflow_status);
        $this->assertSame('archived', EcommerceProduct::where('sku', 'ERP-0001')->value('status')->value);
        $this->assertSame(1, $run->fresh()->deleted_count);

        // Restored in the ERP: the next run restores it in the store.
        $this->travel(5)->minutes();
        ErpProduct::withTrashed()->where('sku', 'ERP-0001')->sole()->restore();
        $this->incremental();
        $this->runAllQueuedJobs();
        $this->assertNull($this->state('ERP-0001')->source_deleted_at);
        $this->assertSame('active', EcommerceProduct::where('sku', 'ERP-0001')->value('status')->value);
    }

    public function test_feed_deletions_over_the_threshold_are_held_for_review(): void
    {
        $this->incremental();
        $this->travel(5)->minutes();
        ErpProduct::whereIn('sku', ['ERP-0001', 'ERP-0002', 'ERP-0003', 'ERP-0005'])->get()->each->delete();

        $run = $this->incremental();

        $this->assertSame(DeletionStatus::Review, $run->deletion_status);
        $this->assertSame(0, ProductSyncState::whereNotNull('deletion_requested_at')->count());
        Storage::disk('local')->assertExists(DeletionReporter::path($run));

        $this->artisan('product-sync:approve-deletions', ['run' => $run->uuid, '--force' => true])
            ->expectsOutput('Scheduled 4 deletion(s).')->assertSuccessful();
        $this->runAllQueuedJobs();
        $this->assertSame(4, ProductSyncState::where('workflow_status', ProductWorkflowStatus::Deleted)->count());
    }

    public function test_a_failed_page_keeps_the_cursor_and_applies_no_deletions(): void
    {
        $this->incremental();
        $cursor = $this->cursor();
        $this->travel(5)->minutes();
        // 12 changes: two pages of 10. The deletion is the last change, on page 2.
        foreach (range(2, 12) as $n) {
            $this->updateErp(sprintf('ERP-%04d', $n), ['stock_quantity' => 70 + $n]);
        }
        $this->travel(1)->seconds();
        ErpProduct::where('sku', 'ERP-0001')->sole()->delete();
        $this->fakeApis(fn (Request $r) => self::isFeed($r) && (int) ($r->data()['after_id'] ?? 0) !== 0 ? Http::failedConnection('timed out') : null);

        $run = $this->incremental();

        $this->assertSame(SyncRunStatus::Failed, $run->status);
        $this->assertSame(1, $run->pages_fetched);
        $this->assertSame($cursor, $this->cursor(), 'cursor not moved');
        $this->assertNull($this->state('ERP-0001')->source_deleted_at);
        $this->assertNull($this->state('ERP-0001')->deletion_requested_at);
        $this->assertNull($run->deletion_status);

        $this->fakeApis();
        $retry = $this->incremental();
        $this->assertSame(SyncRunStatus::Completed, $retry->status);
        $this->assertSame(DeletionStatus::Scheduled, $retry->deletion_status);
    }

    public function test_an_out_of_order_feed_fails_the_run(): void
    {
        $this->fakeApis(function (Request $r) {
            if (! self::isFeed($r)) {
                return null;
            }
            $json = json_decode((string) $this->forwardToMockApi($r)->wait()->getBody(), true);
            $json['data'] = array_reverse($json['data']);

            return Http::response($json);
        });

        $run = $this->incremental();

        $this->assertSame(SyncRunStatus::Failed, $run->status);
        $this->assertStringContainsString('out of (updated_at, id) order', $run->error_message);
        $this->assertNull($this->cursor());
    }

    public function test_incremental_runs_do_not_overlap_each_other_but_may_overlap_a_full_scan(): void
    {
        SyncRun::factory()->for($this->config)->create(['type' => SyncRunType::Full, 'status' => SyncRunStatus::Running, 'heartbeat_at' => now()]);
        $this->assertSame(SyncRunStatus::Completed, $this->incremental()->status);

        SyncRun::factory()->for($this->config)->create(['type' => SyncRunType::Incremental, 'status' => SyncRunStatus::Running, 'heartbeat_at' => now()]);
        $this->expectException(ScanAlreadyRunning::class);
        $this->incremental();
    }

    public function test_an_earlier_read_never_overwrites_a_later_one(): void
    {
        $recorder = app(ProductObservationRecorder::class);
        $hashConfig = $this->config->hashConfig();
        $old = $this->state('ERP-0002')->desired_payload;
        $new = [...$old, 'price' => '77.00'];

        // A scan page read first (lower ticket) but saved after a webhook's later read.
        $earlier = app(ObservationSequence::class)->next();
        $later = app(ObservationSequence::class)->next();
        $run = SyncRun::latest('id')->first();
        $record = fn (array $p, int $seq) => DB::transaction(fn () => $recorder->record(
            $this->config, $run, [$p], $recorder->hashAll([$p], $hashConfig), $this->config->filterConfig(), $seq, markSeen: false));

        $record($new, $later);
        $result = $record($old, $earlier);

        $this->assertSame(1, $result['stale']);
        $this->assertSame('77.00', $this->state('ERP-0002')->desired_payload['price']);

        // Same for deletions: an earlier "deleted" read cannot undo a later "present" read.
        $recorded = DB::transaction(fn () => $recorder->recordDeletions($this->config, $run, ['ERP-0002' => ['deleted_at' => now(), 'seq' => $earlier]]));
        $this->assertSame([], $recorded);
        $this->assertNull($this->state('ERP-0002')->source_deleted_at);
    }

    public function test_the_incremental_command(): void
    {
        $this->artisan('product-sync:incremental')
            ->expectsOutputToContain('From the beginning to ')
            ->expectsOutputToContain('changes 20, queued 0')
            ->assertSuccessful();
        $this->artisan('product-sync:incremental', ['integration' => 'nope'])->assertFailed();
    }
}
