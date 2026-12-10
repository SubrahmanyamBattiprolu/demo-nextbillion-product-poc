<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncRunStatus;
use App\Jobs\SyncProductJob;
use App\Models\ErpProduct;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\Exceptions\InvalidSyncConfiguration;
use App\Sync\Exceptions\ScanAlreadyRunning;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Sync\Concerns\SyncTestHelpers;
use Tests\TestCase;

class ReconciliationScanTest extends TestCase
{
    use RefreshDatabase, SyncTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSync();
        Queue::fake();
        Sleep::fake();
        $this->fakeApis();
    }

    private function skus(int $from, int $to): array
    {
        return array_map(fn ($n) => sprintf('ERP-%04d', $n), range($from, $to));
    }

    public function test_full_scan_records_every_product_and_queues_eligible_ones(): void
    {
        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Completed, $run->status);
        $this->assertTrue(Str::isUuid($run->uuid));
        $this->assertSame([2, 2, 20, 20, 16, 4], [$run->pages_fetched, $run->total_pages, $run->expected_total, $run->total_fetched, $run->queued_count, $run->skipped_count]);
        $this->assertNotNull($run->finished_at);
        $this->assertNull($run->error_message);

        $states = ProductSyncState::orderBy('sku')->get();
        $this->assertSame($this->skus(1, 20), $states->pluck('sku')->all());
        $this->assertTrue($states->every(fn ($s) => $s->last_seen_run_id === $run->id && $s->desired_version === 1 && $s->synced_hash === null && $s->is_pending));
        $this->assertSame(16, $states->where('workflow_status', ProductWorkflowStatus::Queued)->count());
        $this->assertSame(['ERP-0004', 'ERP-0015', 'ERP-0019', 'ERP-0020'],
            $states->where('workflow_status', ProductWorkflowStatus::Skipped)->pluck('sku')->values()->all());
        $this->assertSame('Studio Monitor Pair', $this->state('ERP-0003')->desired_payload['name']);
        $this->assertSame(ErpProduct::where('sku', 'ERP-0003')->value('id'), $this->state('ERP-0003')->erp_product_id);

        Queue::assertPushed(SyncProductJob::class, 16);
        Queue::assertPushedOn('default', SyncProductJob::class);
        Queue::assertPushed(SyncProductJob::class, fn (SyncProductJob $j) => $j->sku === 'ERP-0001' && $j->enqueuedVersion === 1 && $j->syncRunId === $run->id && ! $j->forcePush);
        Http::assertSentCount(2);
    }

    public function test_each_scan_has_its_own_uuid_and_queued_jobs_are_coalesced(): void
    {
        $first = $this->scan();
        $second = $this->scan();

        $this->assertNotSame($first->uuid, $second->uuid);
        $this->assertSame(SyncRunStatus::Completed, $second->status);
        $this->assertSame(0, $second->queued_count, 'jobs from the first scan are still waiting and will read the latest state');
        Queue::assertPushed(SyncProductJob::class, 16);
        $this->assertSame(20, ProductSyncState::where('last_seen_run_id', $second->id)->count());
    }

    public function test_a_stale_queue_marker_is_assumed_lost_and_requeued(): void
    {
        $this->scan();
        $this->travel(31)->minutes();

        $this->assertSame(16, $this->scan()->queued_count);
        Queue::assertPushed(SyncProductJob::class, 32);
    }

    public function test_partial_scan_is_failed_and_keeps_what_was_received(): void
    {
        $this->fakeApis(fn (Request $r) => self::isErpPage($r, 2) ? Http::response(['message' => 'boom'], 500) : null);

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Failed, $run->status);
        $this->assertSame('ERP page 2: HTTP 500', $run->error_message);
        $this->assertSame(1, $run->pages_fetched);
        $this->assertSame(10, $run->total_fetched);
        $this->assertNotNull($run->finished_at);
        // Page 1 products are recorded as seen in this run and their jobs queued; page 2 was never recorded.
        $this->assertSame($this->skus(1, 10), ProductSyncState::where('last_seen_run_id', $run->id)->orderBy('sku')->pluck('sku')->all());
        $this->assertSame(0, ProductSyncState::whereIn('sku', $this->skus(11, 20))->count());
        Queue::assertPushed(SyncProductJob::class, 9);
        // 1 request for page 1, 3 attempts for page 2.
        Http::assertSentCount(4);
    }

    public function test_page_timeout_is_retried_then_fails_the_scan(): void
    {
        $this->fakeApis(fn (Request $r) => self::isErpPage($r, 2) ? Http::failedConnection('cURL error 28: Operation timed out') : null);

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Failed, $run->status);
        $this->assertStringContainsString('ERP page 2: request failed', $run->error_message);
        $this->assertStringContainsString('timed out', $run->error_message);
        Sleep::assertSleptTimes(2);
        Sleep::assertSequence([Sleep::usleep(500_000), Sleep::usleep(1_000_000)]);
    }

    public function test_a_transient_page_error_recovers_within_the_retry_budget(): void
    {
        $calls = 0;
        $this->fakeApis(function (Request $r) use (&$calls) {
            if (self::isErpPage($r, 2) && $calls++ === 0) {
                return Http::response(null, 503);
            }

            return null;
        });

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Completed, $run->status);
        $this->assertSame(20, $run->total_fetched);
    }

    public static function invalidPages(): array
    {
        return [
            'not json' => [fn (array $j) => 'oops', 'response has no data/meta'],
            'meta missing' => [fn (array $j) => ['data' => $j['data']], 'response has no data/meta'],
            'data not a list' => [fn (array $j) => [...$j, 'data' => ['x' => $j['data'][0]]], 'data is not a list'],
            'wrong page' => [fn (array $j) => [...$j, 'meta' => [...$j['meta'], 'current_page' => 2]], 'meta.current_page is 2, expected 1'],
            'wrong page size' => [fn (array $j) => [...$j, 'meta' => [...$j['meta'], 'per_page' => 15]], 'meta.per_page is 15, expected 10'],
            'total not an int' => [fn (array $j) => [...$j, 'meta' => [...$j['meta'], 'total' => '20']], 'meta.total is missing'],
            'short page' => [fn (array $j) => [...$j, 'data' => array_slice($j['data'], 0, 9)], 'contains 9 products, expected 10'],
            'missing sku' => [fn (array $j) => self::mutateProduct($j, 3, ['sku' => null]), 'product 3: sku is missing or invalid'],
            'bad sku' => [fn (array $j) => self::mutateProduct($j, 3, ['sku' => 'has space']), 'product 3: sku is missing or invalid'],
            'bad price' => [fn (array $j) => self::mutateProduct($j, 0, ['price' => 'free']), 'product 0: price is missing or not a decimal'],
            'negative stock' => [fn (array $j) => self::mutateProduct($j, 0, ['stock_quantity' => -1]), 'product 0: stock_quantity'],
            'deleted product' => [fn (array $j) => self::mutateProduct($j, 0, ['deleted_at' => '2026-01-01T00:00:00Z']), 'product 0: is a deleted product'],
            'duplicate sku in page' => [fn (array $j) => self::mutateProduct($j, 1, ['sku' => 'ERP-0001']), 'SKU ERP-0001 appears twice'],
        ];
    }

    private static function mutateProduct(array $json, int $index, array $changes): array
    {
        $json['data'][$index] = [...$json['data'][$index], ...$changes];

        return $json;
    }

    #[DataProvider('invalidPages')]
    public function test_an_invalid_page_fails_the_scan_before_anything_is_recorded(Closure $mutate, string $error): void
    {
        $this->fakeApis(function (Request $r) use ($mutate) {
            if (! self::isErpPage($r, 1)) {
                return null;
            }
            $body = $mutate(json_decode((string) $this->forwardToMockApi($r)->wait()->getBody(), true));

            return is_string($body) ? Http::response($body, 200) : Http::response($body);
        });

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Failed, $run->status);
        $this->assertStringContainsString($error, $run->error_message);
        $this->assertSame(0, ProductSyncState::count());
        Queue::assertNothingPushed();
    }

    public function test_catalog_growth_between_pages_fails_the_scan(): void
    {
        $this->fakeApis(function (Request $r) {
            if (self::isErpPage($r, 2) && ErpProduct::count() === 20) {
                ErpProduct::factory()->create(['sku' => 'ERP-0021']);
            }

            return null;
        });

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Failed, $run->status);
        $this->assertStringContainsString('catalog changed during the scan (total 20 → 21)', $run->error_message);
    }

    public function test_a_sku_repeated_across_pages_fails_the_scan(): void
    {
        $this->fakeApis(function (Request $r) {
            if (! self::isErpPage($r, 2)) {
                return null;
            }
            $json = json_decode((string) $this->forwardToMockApi($r)->wait()->getBody(), true);

            return Http::response(self::mutateProduct($json, 0, ['sku' => 'ERP-0005']));
        });

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Failed, $run->status);
        $this->assertStringContainsString('SKU ERP-0005 was already returned by an earlier page', $run->error_message);
    }

    public function test_an_overlapping_scan_is_refused(): void
    {
        $active = SyncRun::factory()->for($this->config)->create(['status' => SyncRunStatus::Running, 'started_at' => now(), 'heartbeat_at' => now()->subMinutes(5)]);

        try {
            $this->scan();
            $this->fail('Expected ScanAlreadyRunning');
        } catch (ScanAlreadyRunning $e) {
            $this->assertTrue($e->activeRun->is($active));
        }

        $this->assertSame(1, SyncRun::count());
        Http::assertNothingSent();
    }

    public function test_an_abandoned_scan_is_failed_and_a_new_one_starts(): void
    {
        $abandoned = SyncRun::factory()->for($this->config)->create(['status' => SyncRunStatus::Running, 'started_at' => now()->subHour(), 'heartbeat_at' => now()->subMinutes(16)]);

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Completed, $run->status);
        $this->assertSame(SyncRunStatus::Failed, $abandoned->fresh()->status);
        $this->assertStringStartsWith('Abandoned: no heartbeat since', $abandoned->fresh()->error_message);
    }

    public function test_a_scan_marked_failed_by_another_process_stops(): void
    {
        $this->fakeApis(function (Request $r) {
            if (self::isErpPage($r, 2)) {
                SyncRun::where('status', SyncRunStatus::Running)->update(['status' => SyncRunStatus::Failed, 'error_message' => 'Abandoned: test']);
            }

            return null;
        });

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Failed, $run->status);
        $this->assertSame('Abandoned: test', $run->error_message);
        $this->assertSame(0, ProductSyncState::whereIn('sku', $this->skus(11, 20))->count());
    }

    public function test_inactive_or_misconfigured_integrations_do_not_start(): void
    {
        $this->config->update(['is_active' => false]);
        try {
            $this->scan();
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('not active', $e->getMessage());
        }

        $this->config->update(['is_active' => true, 'filters' => ['update_filter' => ['rules' => [['field' => 'price', 'operator' => 'gt', 'value' => 1]]]]]);
        $this->expectException(InvalidSyncConfiguration::class);
        try {
            $this->scan();
        } finally {
            $this->assertSame(0, SyncRun::count());
        }
    }

    public function test_after_sync_only_changed_products_are_queued(): void
    {
        $this->scan();
        $this->runAllQueuedJobs();
        $this->assertSame(16, ProductSyncState::where('workflow_status', ProductWorkflowStatus::Synced)->count());

        ErpProduct::where('sku', 'ERP-0002')->first()->update(['price' => '55.00']);
        ErpProduct::where('sku', 'ERP-0006')->first()->update(['source_payload' => ['warehouse' => 'WH-NORTH'] + ErpProduct::where('sku', 'ERP-0006')->first()->source_payload]);
        $run = $this->scan();

        $this->assertSame(1, $run->queued_count);
        $this->assertSame(2, $this->state('ERP-0002')->desired_version);
        $this->assertSame(1, $this->state('ERP-0006')->desired_version, 'warehouse is not hashed');
        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0006')->workflow_status);
        $this->assertSame('WH-NORTH', $this->state('ERP-0006')->desired_payload['source_payload']['warehouse'], 'latest payload is kept');
        Queue::assertPushed(SyncProductJob::class, fn ($j) => $j->sku === 'ERP-0002' && $j->enqueuedVersion === 2 && $j->syncRunId === $run->id);
    }

    public function test_a_rejected_update_stays_deferred_and_pending(): void
    {
        $this->scan();
        $this->runAllQueuedJobs();
        ErpProduct::where('sku', 'ERP-0003')->first()->update(['status' => 'discontinued']);

        $this->assertSame(0, $this->scan()->queued_count);
        $this->assertSame(0, $this->scan()->queued_count);

        $state = $this->state('ERP-0003');
        $this->assertSame(ProductWorkflowStatus::Deferred, $state->workflow_status);
        $this->assertTrue($state->is_pending);
        $this->assertSame(1, $state->synced_version);
        $this->assertSame(2, $state->desired_version);
    }

    public function test_failed_products_wait_for_the_cooldown_unless_their_data_changes(): void
    {
        $this->scan();
        foreach (['ERP-0001', 'ERP-0002'] as $sku) {
            $state = $this->state($sku);
            $state->workflow_status = ProductWorkflowStatus::Failed;
            $state->failed_attempts = 3;
            $state->last_failed_at = now();
            $state->queued_at = null;
            $state->save();
        }
        ErpProduct::where('sku', 'ERP-0002')->first()->update(['name' => 'Speaker v2']);
        $this->travel(31)->minutes(); // other queue markers go stale too

        $this->scan();
        $this->assertSame(ProductWorkflowStatus::Failed, $this->state('ERP-0001')->workflow_status, 'cooling down');
        $this->assertSame(ProductWorkflowStatus::Queued, $this->state('ERP-0002')->workflow_status, 'changed data is retried at once');
        $this->assertSame(0, $this->state('ERP-0002')->failed_attempts);

        $this->travel(30)->minutes();
        $this->scan();
        $this->assertSame(ProductWorkflowStatus::Queued, $this->state('ERP-0001')->workflow_status);
        $this->assertSame(0, $this->state('ERP-0001')->failed_attempts);
    }

    public function test_a_change_to_a_product_being_pushed_queues_a_job_without_touching_its_status(): void
    {
        $this->scan();
        $state = $this->state('ERP-0001');
        $state->lease_token = (string) Str::uuid();
        $state->lease_expires_at = now()->addMinutes(5);
        $state->workflow_status = ProductWorkflowStatus::Processing;
        $state->queued_at = null;
        $state->save();
        ErpProduct::where('sku', 'ERP-0001')->first()->update(['price' => '99.00']);

        $run = $this->scan();

        $this->assertSame(1, $run->queued_count);
        $this->assertSame(ProductWorkflowStatus::Processing, $this->state('ERP-0001')->workflow_status);
        $this->assertNotNull($this->state('ERP-0001')->queued_at);
    }
}
