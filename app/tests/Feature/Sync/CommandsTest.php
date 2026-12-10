<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Jobs\SyncProductJob;
use App\Models\ErpProduct;
use App\Models\IntegrationConfig;
use App\Models\SyncRun;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Feature\Sync\Concerns\SyncTestHelpers;
use Tests\TestCase;

class CommandsTest extends TestCase
{
    use RefreshDatabase, SyncTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpSync();
        Queue::fake();
        Sleep::fake();
        $this->fakeApis();
    }

    /** Make products fail for good through the mock store's failure simulation. */
    private function failProducts(string ...$skus): void
    {
        config(['mock_apis.ecommerce.simulate_failures.skus' => $skus]);
        $this->scan();
        foreach ($skus as $sku) {
            $job = $this->queuedJobFor($sku);
            foreach (range(1, 3) as $_) {
                $this->runJob($job);
            }
            $this->assertSame(ProductWorkflowStatus::Failed, $this->state($sku)->workflow_status);
        }
        config(['mock_apis.ecommerce.simulate_failures.skus' => []]);
    }

    // ----- product-sync:reconcile -------------------------------------------

    public function test_reconcile_runs_every_active_integration(): void
    {
        IntegrationConfig::factory()->inactive()->create();

        $this->artisan('product-sync:reconcile')
            ->expectsOutputToContain('[mock-erp-to-mock-store] Run ')
            ->expectsOutputToContain('Pages 2/2, products 20, queued 16, not pushed 4')
            ->expectsOutputToContain('Deletion: no_candidates (0 candidates)')
            ->assertSuccessful();

        $this->assertSame(1, SyncRun::count());
    }

    public function test_reconcile_reports_failures(): void
    {
        $this->fakeApis(fn (Request $r) => self::isErpPage($r, 1) ? Http::response(null, 500) : null);

        $this->artisan('product-sync:reconcile', ['integration' => 'mock-erp-to-mock-store'])
            ->expectsOutputToContain('ERP page 1: HTTP 500')
            ->assertFailed();
        $this->artisan('product-sync:reconcile', ['integration' => 'nope'])->assertFailed();
    }

    public function test_reconcile_refuses_to_overlap_and_keeps_the_scan_alias(): void
    {
        SyncRun::factory()->for($this->config)->create(['status' => SyncRunStatus::Running, 'heartbeat_at' => now()]);

        $this->artisan('product-sync:scan')->expectsOutputToContain('already running')->assertFailed();
    }

    // ----- product-sync:retry-failed ----------------------------------------

    public function test_retry_failed_respects_the_cooldown_unless_forced(): void
    {
        $this->failProducts('ERP-0001', 'ERP-0002');

        $this->artisan('product-sync:retry-failed', ['--dry-run' => true])
            ->expectsOutput('[mock-erp-to-mock-store] Eligible: 0')->assertSuccessful();
        $this->artisan('product-sync:retry-failed', ['--dry-run' => true, '--force' => true])
            ->expectsOutput('[mock-erp-to-mock-store] Eligible: 2 (ERP-0001, ERP-0002)')->assertSuccessful();
        $this->assertSame(ProductWorkflowStatus::Failed, $this->state('ERP-0001')->workflow_status, 'dry run changes nothing');

        $this->travel(61)->minutes();
        $pushed = Queue::pushed(SyncProductJob::class)->count();
        $this->artisan('product-sync:retry-failed')->expectsOutputToContain('Queued 2 (ERP-0001, ERP-0002)')->assertSuccessful();

        $run = SyncRun::where('type', SyncRunType::Retry)->sole();
        $this->assertSame([SyncRunStatus::Completed, 2], [$run->status, $run->queued_count]);
        $this->assertSame($pushed + 2, Queue::pushed(SyncProductJob::class)->count());
        $state = $this->state('ERP-0001');
        $this->assertSame([ProductWorkflowStatus::Queued, 0], [$state->workflow_status, $state->failed_attempts]);

        $this->runJob($this->queuedJobFor('ERP-0001'));
        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0001')->workflow_status);
        $this->assertSame(1, $run->fresh()->created_count);
    }

    public function test_retry_failed_filters_by_sku_and_skips_products_being_processed(): void
    {
        $this->failProducts('ERP-0001', 'ERP-0002', 'ERP-0003');
        $state = $this->state('ERP-0003');
        $state->lease_token = (string) Str::uuid();
        $state->lease_expires_at = now()->addMinutes(5);
        $state->save();

        $this->artisan('product-sync:retry-failed', ['--force' => true, '--sku' => ['ERP-0002', 'ERP-0003']])
            ->expectsOutputToContain('Queued 1 (ERP-0002)')->assertSuccessful();

        $this->assertSame(ProductWorkflowStatus::Failed, $this->state('ERP-0001')->workflow_status);
        $this->artisan('product-sync:retry-failed', ['--force' => true, '--sku' => ['ERP-0002']])
            ->expectsOutput('[mock-erp-to-mock-store] Queued 0')->assertSuccessful();
    }

    // ----- product-sync:report ----------------------------------------------

    public function test_report_shows_the_run_and_its_deletion_report(): void
    {
        $this->scan();
        $this->runAllQueuedJobs();
        ErpProduct::whereIn('sku', ['ERP-0001', 'ERP-0002', 'ERP-0003', 'ERP-0005'])->get()->each->delete();
        $run = $this->scan();

        $this->artisan('product-sync:report')
            ->expectsOutputToContain("Run {$run->uuid} (mock-erp-to-mock-store, full)")
            ->expectsOutputToContain('Deletion report (deletion_review): in scope 16, candidates 4 (25%), threshold 10 / 20%')
            ->expectsOutputToContain("Report file: storage/app/private/sync-reports/{$run->uuid}-deletions.json")
            ->assertSuccessful();

        Artisan::call('product-sync:report', ['run' => $run->uuid, '--json' => true]);
        $json = json_decode(Artisan::output(), true);
        $this->assertSame('deletion_review', $json['run']['deletion_status']);
        $this->assertEquals(['synced' => 16, 'skipped' => 4], $json['workflow_status']);
        $this->assertCount(4, $json['deletion_report']['candidates']);

        $this->artisan('product-sync:report', ['run' => 'unknown'])->assertFailed();
    }

    // ----- schedule -------------------------------------------------------

    public function test_the_schedule_runs_every_sync_command_without_overlap(): void
    {
        $events = collect(app(Schedule::class)->events())->keyBy(fn (Event $e) => Str::after($e->command, "'artisan' "));

        $this->assertSame([
            'product-sync:reconcile' => '0 * * * *',
            'product-sync:incremental' => '*/5 * * * *',
            'product-sync:replay-webhooks' => '5 * * * *',
            'product-sync:retry-failed' => '5 * * * *',
        ], $events->only(['product-sync:reconcile', 'product-sync:incremental', 'product-sync:replay-webhooks', 'product-sync:retry-failed'])
            ->map->expression->all());

        foreach ($events->filter(fn ($e, $command) => str_starts_with($command, 'product-sync:')) as $event) {
            $this->assertTrue($event->withoutOverlapping);
            $this->assertTrue($event->onOneServer);
        }
    }
}
