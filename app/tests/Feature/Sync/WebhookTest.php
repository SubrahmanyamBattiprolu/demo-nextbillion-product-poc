<?php

namespace Tests\Feature\Sync;

use App\Enums\DeletionStatus;
use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncRunType;
use App\Enums\WebhookEventStatus;
use App\Jobs\ProcessErpWebhookJob;
use App\Jobs\SendMockErpWebhookJob;
use App\Jobs\SyncProductJob;
use App\Models\EcommerceProduct;
use App\Models\ErpProduct;
use App\Models\ProductSyncLog;
use App\Models\SyncRun;
use App\Models\WebhookEvent;
use App\Sync\Exceptions\ErpScanException;
use App\Sync\Webhooks\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Sync\Concerns\SyncTestHelpers;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase, SyncTestHelpers;

    private const URL = '/api/webhooks/erp/mock-erp-to-mock-store';

    private int $eventNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Storage::fake('local');
        $this->setUpSync();
        Queue::fake();
        Sleep::fake();
        $this->fakeApis();

        $this->scan();
        $this->runAllQueuedJobs();
    }

    private function event(string $type, string $sku, ?string $id = null): array
    {
        return ['id' => $id ?? 'evt_'.++$this->eventNumber, 'type' => $type, 'occurred_at' => now()->toIso8601String(), 'data' => ['sku' => $sku]];
    }

    private function deliver(array $event, ?string $secret = null, ?int $timestamp = null, ?string $url = null): TestResponse
    {
        $timestamp ??= time();
        $signature = WebhookSignature::sign($secret ?? 'mock-erp-webhook-secret', $timestamp, json_encode($event));

        return $this->withHeaders([
            WebhookSignature::TIMESTAMP_HEADER => (string) $timestamp,
            WebhookSignature::SIGNATURE_HEADER => $signature,
        ])->postJson($url ?? self::URL, $event);
    }

    /** Run every queued webhook job once, then every product job. */
    private function processWebhooks(): void
    {
        foreach (Queue::pushed(ProcessErpWebhookJob::class) as $job) {
            if (! in_array($job->webhookEventId, $this->processed, true)) {
                $this->processed[] = $job->webhookEventId;
                $this->runWebhookJob($job);
            }
        }
        $this->runAllQueuedJobs();
    }

    private array $processed = [];

    private function runWebhookJob(ProcessErpWebhookJob $job): ProcessErpWebhookJob
    {
        $job = clone $job;
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }

    public function test_an_update_webhook_syncs_the_product(): void
    {
        ErpProduct::where('sku', 'ERP-0002')->sole()->update(['price' => '42.00']);

        $this->deliver($this->event('product.updated', 'ERP-0002'))
            ->assertStatus(202)->assertJson(['status' => 'accepted', 'event' => 'evt_1']);
        Queue::assertPushed(ProcessErpWebhookJob::class, 1);

        $this->processWebhooks();

        $event = WebhookEvent::sole();
        $this->assertSame(WebhookEventStatus::Processed, $event->status);
        $this->assertSame(SyncRunType::Webhook, $event->syncRun->type);
        $this->assertSame(1, $event->syncRun->queued_count);
        $this->assertSame('42.00', EcommerceProduct::where('sku', 'ERP-0002')->value('price'));
        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0002')->workflow_status);
    }

    public function test_a_created_webhook_creates_the_product(): void
    {
        ErpProduct::factory()->create(['sku' => 'ERP-0100', 'status' => 'active', 'stock_quantity' => 5]);

        $this->deliver($this->event('product.created', 'ERP-0100'))->assertStatus(202);
        $this->processWebhooks();

        $this->assertTrue(EcommerceProduct::where('sku', 'ERP-0100')->exists());
    }

    public function test_a_repeated_delivery_is_stored_and_processed_once(): void
    {
        $event = $this->event('product.updated', 'ERP-0002');
        $this->deliver($event)->assertStatus(202);
        $this->deliver($event)->assertOk()->assertJson(['status' => 'duplicate']);

        $this->assertSame(1, WebhookEvent::count());
        Queue::assertPushed(ProcessErpWebhookJob::class, 1);

        // A redelivered job for a processed event does nothing.
        $this->processWebhooks();
        $runs = SyncRun::count();
        $this->runWebhookJob(Queue::pushed(ProcessErpWebhookJob::class)->first());
        $this->assertSame($runs, SyncRun::count());
    }

    public function test_requests_that_fail_verification_are_rejected(): void
    {
        $event = $this->event('product.updated', 'ERP-0002');

        $this->deliver($event, secret: 'wrong')->assertStatus(401);
        $this->deliver($event, timestamp: time() - 301)->assertStatus(401);
        $this->postJson(self::URL, $event)->assertStatus(401);
        $this->deliver($event, url: '/api/webhooks/erp/unknown')->assertNotFound();
        $this->deliver(['id' => 'evt_x', 'type' => 'product.exploded', 'data' => ['sku' => 'ERP-0002']])->assertStatus(422);

        // A signature over a different body.
        $timestamp = time();
        $this->withHeaders([
            WebhookSignature::TIMESTAMP_HEADER => (string) $timestamp,
            WebhookSignature::SIGNATURE_HEADER => WebhookSignature::sign('mock-erp-webhook-secret', $timestamp, json_encode($event)),
        ])->postJson(self::URL, [...$event, 'data' => ['sku' => 'ERP-0003']])->assertStatus(401);

        $this->config->update(['webhook_secret' => null]);
        $this->deliver($event)->assertNotFound();

        $this->assertSame(0, WebhookEvent::count());
        Queue::assertNotPushed(ProcessErpWebhookJob::class);
    }

    public function test_the_secret_is_stored_encrypted_and_never_serialized(): void
    {
        $raw = \DB::table('integration_configs')->where('id', $this->config->id)->value('webhook_secret');
        $this->assertNotSame('mock-erp-webhook-secret', $raw);
        $this->assertSame('mock-erp-webhook-secret', $this->config->fresh()->webhook_secret);
        $this->assertArrayNotHasKey('webhook_secret', $this->config->fresh()->toArray());
    }

    public function test_a_deleted_webhook_archives_the_product(): void
    {
        ErpProduct::where('sku', 'ERP-0001')->sole()->delete();

        $this->deliver($this->event('product.deleted', 'ERP-0001'))->assertStatus(202);
        $this->processWebhooks();

        $run = WebhookEvent::sole()->syncRun;
        $this->assertSame(DeletionStatus::Scheduled, $run->deletion_status);
        $this->assertSame(ProductWorkflowStatus::Deleted, $this->state('ERP-0001')->workflow_status);
        $this->assertSame('archived', EcommerceProduct::where('sku', 'ERP-0001')->value('status')->value);
        $this->assertSame(1, $run->fresh()->deleted_count);
    }

    public function test_the_event_type_is_only_a_hint(): void
    {
        // "deleted" for a product the ERP still has: nothing is deleted.
        $this->deliver($this->event('product.deleted', 'ERP-0002'))->assertStatus(202);
        // "updated" for a product the ERP has deleted: it is deleted.
        ErpProduct::where('sku', 'ERP-0003')->sole()->delete();
        $this->deliver($this->event('product.updated', 'ERP-0003'))->assertStatus(202);

        $this->processWebhooks();

        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0002')->workflow_status);
        $this->assertNull($this->state('ERP-0002')->source_deleted_at);
        $this->assertSame(ProductWorkflowStatus::Deleted, $this->state('ERP-0003')->workflow_status);
    }

    public function test_events_processed_out_of_order_end_in_the_current_state(): void
    {
        $product = ErpProduct::where('sku', 'ERP-0002')->sole();
        $product->update(['price' => '10.00']);
        $first = $this->event('product.updated', 'ERP-0002');
        $product->update(['price' => '20.00']);
        $second = $this->event('product.updated', 'ERP-0002');

        $this->deliver($second)->assertStatus(202);
        $this->deliver($first)->assertStatus(202);
        $this->processWebhooks();

        $this->assertSame('20.00', EcommerceProduct::where('sku', 'ERP-0002')->value('price'));
    }

    public function test_an_unknown_sku_is_ignored(): void
    {
        $this->deliver($this->event('product.created', 'NOPE-1'))->assertStatus(202);
        $this->processWebhooks();

        $this->assertSame(WebhookEventStatus::Ignored, WebhookEvent::sole()->status);
        $this->assertContains('Webhook evt_1 (product.created): the ERP does not know this SKU',
            ProductSyncLog::where('sku', 'NOPE-1')->pluck('message')->all());
    }

    public function test_a_failed_erp_read_is_retried_and_can_be_replayed(): void
    {
        $this->fakeApis(fn (Request $r) => str_contains($r->url(), '/erp/products/ERP-0002') ? Http::response(null, 503) : null);
        $this->deliver($this->event('product.updated', 'ERP-0002'))->assertStatus(202);
        $job = Queue::pushed(ProcessErpWebhookJob::class)->first();

        try {
            $this->runWebhookJob($job);
            $this->fail('expected the ERP read to fail');
        } catch (ErpScanException) {
        }
        $event = WebhookEvent::sole();
        $this->assertSame(WebhookEventStatus::Received, $event->status);
        $this->assertStringContainsString('HTTP 503', $event->last_error);

        // Retries exhausted.
        $job->failed(new ErpScanException('HTTP 503'));
        $this->assertSame(WebhookEventStatus::Failed, $event->fresh()->status);

        $this->fakeApis();
        ErpProduct::where('sku', 'ERP-0002')->sole()->update(['price' => '33.00']);
        $this->artisan('product-sync:replay-webhooks', ['--dry-run' => true])->expectsOutput('Eligible: 1 (evt_1)')->assertSuccessful();
        $this->artisan('product-sync:replay-webhooks')->expectsOutput('Queued 1 (evt_1)')->assertSuccessful();

        $this->runWebhookJob(Queue::pushed(ProcessErpWebhookJob::class)->last());
        $this->runAllQueuedJobs();
        $this->assertSame(WebhookEventStatus::Processed, $event->fresh()->status);
        $this->assertSame(2, $event->fresh()->attempts);
        $this->assertSame('33.00', EcommerceProduct::where('sku', 'ERP-0002')->value('price'));
    }

    public function test_webhook_deletions_are_limited_per_window(): void
    {
        // 16 products in the store, 20% allowed: the 4th deletion within the hour is held.
        foreach (['ERP-0001', 'ERP-0002', 'ERP-0003', 'ERP-0005'] as $sku) {
            ErpProduct::where('sku', $sku)->sole()->delete();
            $this->deliver($this->event('product.deleted', $sku))->assertStatus(202);
            $this->processWebhooks();
        }

        $statuses = WebhookEvent::orderBy('id')->get()->map(fn ($e) => $e->syncRun->deletion_status)->all();
        $this->assertSame([DeletionStatus::Scheduled, DeletionStatus::Scheduled, DeletionStatus::Scheduled, DeletionStatus::Review], $statuses);
        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('ERP-0005')->workflow_status);
        $this->assertContains('ERP-0005 skipped: Not deleted: threshold exceeded, held for review',
            ProductSyncLog::where('sku', 'ERP-0005')->get()->map(fn ($l) => "{$l->sku} {$l->status->value}: {$l->message}")->all());

        // After the window, the next one goes through.
        $this->travel(61)->minutes();
        ErpProduct::where('sku', 'ERP-0006')->sole()->delete();
        $this->deliver($this->event('product.deleted', 'ERP-0006'))->assertStatus(202);
        $this->processWebhooks();
        $this->assertSame(ProductWorkflowStatus::Deleted, $this->state('ERP-0006')->workflow_status);
    }

    public function test_the_mock_erp_sends_signed_webhooks_when_enabled(): void
    {
        ErpProduct::where('sku', 'ERP-0002')->sole()->update(['price' => '1.00']);
        Queue::assertNotPushed(SendMockErpWebhookJob::class);

        config(['mock_apis.erp_webhooks.enabled' => true]);
        ErpProduct::where('sku', 'ERP-0002')->sole()->update(['price' => '2.00']);
        ErpProduct::where('sku', 'ERP-0003')->sole()->delete();
        ErpProduct::withTrashed()->where('sku', 'ERP-0003')->sole()->restore();

        $types = Queue::pushed(SendMockErpWebhookJob::class)->map(fn ($j) => $j->event['type'].' '.$j->event['data']['sku'])->all();
        $this->assertSame(['product.updated ERP-0002', 'product.deleted ERP-0003', 'product.created ERP-0003'], array_values($types));

        // Delivery: signed so the receiver accepts it.
        $this->fakeApis(function (Request $r) {
            if (! str_contains($r->url(), '/api/webhooks/erp/')) {
                return null;
            }
            $response = $this->call('POST', parse_url($r->url(), PHP_URL_PATH), server: [
                'HTTP_'.strtoupper(str_replace('-', '_', WebhookSignature::TIMESTAMP_HEADER)) => $r->header(WebhookSignature::TIMESTAMP_HEADER)[0],
                'HTTP_'.strtoupper(str_replace('-', '_', WebhookSignature::SIGNATURE_HEADER)) => $r->header(WebhookSignature::SIGNATURE_HEADER)[0],
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ], content: $r->body());

            return Http::response($response->getContent(), $response->getStatusCode());
        });
        app()->call([Queue::pushed(SendMockErpWebhookJob::class)->first(), 'handle']);

        $this->assertSame('product.updated', WebhookEvent::sole()->type);
        Queue::assertPushed(SyncProductJob::class);
    }
}
