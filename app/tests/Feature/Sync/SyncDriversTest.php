<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductWorkflowStatus;
use App\Enums\SyncRunStatus;
use App\Jobs\ProcessErpWebhookJob;
use App\Jobs\SyncProductJob;
use App\Models\ProductSyncLog;
use App\Sync\Contracts\ErpProductSource;
use App\Sync\Contracts\StoreProductDestination;
use App\Sync\Contracts\SyncQueue;
use App\Sync\Erp\ErpProductClient;
use App\Sync\Exceptions\InvalidSyncConfiguration;
use App\Sync\Queue\LaravelSyncQueue;
use App\Sync\Store\EcommerceProductClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use stdClass;
use Tests\Feature\Sync\Concerns\SyncTestHelpers;
use Tests\Feature\Sync\Fakes\InMemoryErp;
use Tests\Feature\Sync\Fakes\InMemoryQueue;
use Tests\Feature\Sync\Fakes\InMemoryStore;
use Tests\TestCase;

class SyncDriversTest extends TestCase
{
    use RefreshDatabase, SyncTestHelpers;

    public function test_default_drivers(): void
    {
        $this->assertInstanceOf(ErpProductClient::class, app(ErpProductSource::class));
        $this->assertInstanceOf(EcommerceProductClient::class, app(StoreProductDestination::class));
        $this->assertInstanceOf(LaravelSyncQueue::class, app(SyncQueue::class));
    }

    public function test_every_system_can_be_swapped_by_configuration(): void
    {
        $this->setUpSync();
        Http::preventStrayRequests();
        Queue::fake();
        config([
            'product_sync.available.erp.memory' => InMemoryErp::class,
            'product_sync.available.store.memory' => InMemoryStore::class,
            'product_sync.available.queue.memory' => InMemoryQueue::class,
            'product_sync.drivers' => ['erp' => 'memory', 'store' => 'memory', 'queue' => 'memory'],
        ]);
        // Keep one instance of each, to look inside.
        $this->app->singleton(InMemoryStore::class);
        $this->app->singleton(InMemoryQueue::class);

        $run = $this->scan();

        $this->assertSame(SyncRunStatus::Completed, $run->status);
        $queue = app(InMemoryQueue::class);
        $this->assertSame(['MEM-1'], array_column($queue->products, 'sku'));
        Queue::assertNothingPushed();

        $this->runJob($queue->products[0]);

        $this->assertSame(['MEM-1' => ['label' => 'In memory']], app(InMemoryStore::class)->products);
        $this->assertSame(ProductWorkflowStatus::Synced, $this->state('MEM-1')->workflow_status);
        $this->assertSame(['label' => 'In memory'], ProductSyncLog::where('sku', 'MEM-1')->latest('id')->first()->request_payload);
    }

    public function test_jobs_use_the_configured_queue_connection(): void
    {
        $this->assertNull((new ProcessErpWebhookJob(1))->connection, 'default: QUEUE_CONNECTION');

        config(['product_sync.queue_connection' => 'redis']);

        $this->assertSame('redis', (new ProcessErpWebhookJob(1))->connection);
        $this->assertSame('redis', (new SyncProductJob(1, 'A', 1, 1))->connection);
    }

    public function test_an_unknown_driver_is_refused(): void
    {
        config(['product_sync.drivers.erp' => 'nope']);

        $this->expectException(InvalidSyncConfiguration::class);
        $this->expectExceptionMessage('drivers.erp: unknown driver "nope"');
        app(ErpProductSource::class);
    }

    public function test_a_driver_must_implement_the_contract(): void
    {
        config(['product_sync.available.store.mock' => stdClass::class]);

        $this->expectException(InvalidSyncConfiguration::class);
        $this->expectExceptionMessage('must implement '.StoreProductDestination::class);
        app(StoreProductDestination::class);
    }
}
