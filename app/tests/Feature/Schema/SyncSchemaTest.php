<?php

namespace Tests\Feature\Schema;

use App\Enums\ErpProductStatus;
use App\Enums\SyncLogStatus;
use App\Enums\SyncRunStatus;
use App\Models\EcommerceProduct;
use App\Models\ErpProduct;
use App\Models\IntegrationConfig;
use App\Models\ProductSyncLog;
use App\Models\SyncRun;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SyncSchemaTest extends TestCase
{
    use RefreshDatabase;

    public static function tableColumns(): array
    {
        return [
            'integration_configs' => ['integration_configs', [
                'id', 'name', 'slug', 'erp_base_url', 'ecommerce_base_url', 'filters',
                'settings', 'is_active', 'last_successful_sync_at', 'created_at', 'updated_at',
            ]],
            'erp_products' => ['erp_products', [
                'id', 'sku', 'name', 'description', 'category', 'brand', 'price', 'currency',
                'stock_quantity', 'status', 'source_payload', 'created_at', 'updated_at', 'deleted_at',
            ]],
            'ecommerce_products' => ['ecommerce_products', [
                'id', 'sku', 'title', 'description', 'price', 'currency', 'inventory_quantity',
                'status', 'source_payload', 'published_at', 'created_at', 'updated_at',
            ]],
            'sync_runs' => ['sync_runs', [
                'id', 'uuid', 'integration_config_id', 'type', 'status', 'filters', 'started_at',
                'finished_at', 'total_fetched', 'created_count', 'updated_count', 'deleted_count',
                'skipped_count', 'failed_count', 'error_message', 'created_at', 'updated_at',
            ]],
            'product_sync_logs' => ['product_sync_logs', [
                'id', 'sync_run_id', 'erp_product_id', 'ecommerce_product_id', 'sku', 'action',
                'status', 'attempt', 'http_status', 'message', 'request_payload',
                'response_payload', 'created_at', 'updated_at',
            ]],
            'product_sync_states' => ['product_sync_states', [
                'id', 'integration_config_id', 'sku', 'source_hash', 'source_hash_changed_at',
                'synced_hash', 'synced_at', 'is_pending', 'last_decision', 'last_decision_reason',
                'last_decided_at', 'failed_attempts', 'last_error', 'last_sync_run_id',
                'created_at', 'updated_at',
            ]],
        ];
    }

    #[DataProvider('tableColumns')]
    public function test_table_has_expected_columns(string $table, array $columns): void
    {
        $this->assertTrue(Schema::hasTable($table), "Missing table {$table}");
        $this->assertTrue(Schema::hasColumns($table, $columns), "Missing columns on {$table}");
    }

    public function test_json_columns_use_the_json_type_on_mysql(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('JSON column type is only checked on MySQL.');
        }

        $this->assertSame('json', Schema::getColumnType('integration_configs', 'filters'));
        $this->assertSame('json', Schema::getColumnType('erp_products', 'source_payload'));
        $this->assertSame('json', Schema::getColumnType('ecommerce_products', 'source_payload'));
        $this->assertSame('json', Schema::getColumnType('sync_runs', 'filters'));
        $this->assertSame('json', Schema::getColumnType('product_sync_logs', 'request_payload'));
    }

    public function test_expected_indexes_exist(): void
    {
        $this->assertTrue(Schema::hasIndex('integration_configs', ['slug'], 'unique'));
        $this->assertTrue(Schema::hasIndex('erp_products', ['sku'], 'unique'));
        $this->assertTrue(Schema::hasIndex('erp_products', ['updated_at', 'id']));
        $this->assertTrue(Schema::hasIndex('erp_products', ['status']));
        $this->assertTrue(Schema::hasIndex('ecommerce_products', ['sku'], 'unique'));
        $this->assertTrue(Schema::hasIndex('sync_runs', ['uuid'], 'unique'));
        $this->assertTrue(Schema::hasIndex('sync_runs', ['integration_config_id', 'status']));
        $this->assertTrue(Schema::hasIndex('product_sync_logs', ['sync_run_id', 'sku', 'attempt'], 'unique'));
        $this->assertTrue(Schema::hasIndex('product_sync_logs', ['sku', 'created_at']));
        $this->assertTrue(Schema::hasIndex('product_sync_states', ['integration_config_id', 'sku'], 'unique'));
        $this->assertTrue(Schema::hasIndex('product_sync_states', ['integration_config_id', 'is_pending']));
    }

    public function test_erp_sku_is_unique_including_soft_deleted_rows(): void
    {
        ErpProduct::factory()->create(['sku' => 'ERP-DUP'])->delete();

        $this->expectException(UniqueConstraintViolationException::class);
        ErpProduct::factory()->create(['sku' => 'ERP-DUP']);
    }

    public function test_ecommerce_sku_is_unique(): void
    {
        EcommerceProduct::factory()->create(['sku' => 'ERP-DUP']);

        $this->expectException(UniqueConstraintViolationException::class);
        EcommerceProduct::factory()->create(['sku' => 'ERP-DUP']);
    }

    public function test_integration_config_slug_is_unique(): void
    {
        IntegrationConfig::factory()->create(['slug' => 'same']);

        $this->expectException(UniqueConstraintViolationException::class);
        IntegrationConfig::factory()->create(['slug' => 'same']);
    }

    public function test_sync_log_is_unique_per_run_sku_and_attempt(): void
    {
        $run = SyncRun::factory()->create();
        ProductSyncLog::factory()->for($run)->create(['sku' => 'ERP-0001', 'attempt' => 1]);
        ProductSyncLog::factory()->for($run)->create(['sku' => 'ERP-0001', 'attempt' => 2]);

        $this->expectException(UniqueConstraintViolationException::class);
        ProductSyncLog::factory()->for($run)->create(['sku' => 'ERP-0001', 'attempt' => 1]);
    }

    public function test_sync_run_requires_an_existing_integration_config(): void
    {
        $this->expectException(QueryException::class);
        SyncRun::factory()->create(['integration_config_id' => 999999]);
    }

    public function test_json_columns_round_trip_as_arrays(): void
    {
        $config = IntegrationConfig::factory()->create([
            'filters' => ['statuses' => ['active'], 'categories' => ['audio', 'home'], 'min_stock' => 5],
        ]);
        $product = ErpProduct::factory()->create([
            'source_payload' => ['erp_item_no' => 42, 'dims' => ['w' => 1.5, 'h' => 2]],
        ]);

        $this->assertSame(['audio', 'home'], $config->fresh()->filters['categories']);
        // MySQL's JSON type normalizes object key order, so compare without order.
        $this->assertEquals(['w' => 1.5, 'h' => 2], $product->fresh()->source_payload['dims']);
    }

    public function test_casts_return_enums_and_decimals(): void
    {
        $product = ErpProduct::factory()->create(['price' => 10.5])->fresh();
        $run = SyncRun::factory()->create()->fresh();

        $this->assertSame(ErpProductStatus::Active, $product->status);
        $this->assertSame('10.50', $product->price);
        $this->assertSame(SyncRunStatus::Pending, $run->status);
        $this->assertNotEmpty($run->uuid);
        $this->assertIsInt($run->id);
    }

    public function test_relationships(): void
    {
        $config = IntegrationConfig::factory()->create();
        $older = SyncRun::factory()->for($config)->create(['created_at' => now()->subHour()]);
        $run = SyncRun::factory()->for($config)->create();
        $erp = ErpProduct::factory()->create(['sku' => 'ERP-REL']);
        $shop = EcommerceProduct::factory()->create(['sku' => 'ERP-REL']);
        $ok = ProductSyncLog::factory()->for($run)->create([
            'sku' => 'ERP-REL', 'erp_product_id' => $erp->id, 'ecommerce_product_id' => $shop->id,
        ]);
        ProductSyncLog::factory()->for($run)->failed()->create(['sku' => 'ERP-OTHER']);

        $this->assertCount(2, $config->syncRuns);
        $this->assertTrue($config->latestSyncRun->is($run));
        $this->assertTrue($run->integrationConfig->is($config));
        $this->assertCount(2, $run->logs);
        $this->assertCount(1, $run->failedLogs);
        $this->assertSame(SyncLogStatus::Failed, $run->failedLogs->first()->status);
        $this->assertTrue($ok->syncRun->is($run));
        $this->assertTrue($ok->erpProduct->is($erp));
        $this->assertTrue($ok->ecommerceProduct->is($shop));
        $this->assertTrue($erp->ecommerceProduct->is($shop));
        $this->assertTrue($shop->erpProduct->is($erp));
        $this->assertTrue($erp->syncLogs->first()->is($ok));
        $this->assertTrue($shop->syncLogs->first()->is($ok));
        $this->assertNotNull($older->fresh());
    }

    public function test_soft_deleted_erp_product_is_still_reachable_from_relations(): void
    {
        $erp = ErpProduct::factory()->create(['sku' => 'ERP-GONE']);
        $shop = EcommerceProduct::factory()->create(['sku' => 'ERP-GONE']);
        $log = ProductSyncLog::factory()->create(['sku' => 'ERP-GONE', 'erp_product_id' => $erp->id]);
        $erp->delete();

        $this->assertSoftDeleted($erp);
        $this->assertTrue($log->fresh()->erpProduct->is($erp));
        $this->assertTrue($shop->fresh()->erpProduct->is($erp));
    }

    public function test_deleting_a_config_cascades_to_runs_and_logs(): void
    {
        $config = IntegrationConfig::factory()->create();
        $run = SyncRun::factory()->for($config)->create();
        $log = ProductSyncLog::factory()->for($run)->create();

        $config->delete();

        $this->assertModelMissing($run);
        $this->assertModelMissing($log);
    }

    public function test_removing_products_keeps_logs_and_nulls_the_reference(): void
    {
        $erp = ErpProduct::factory()->create();
        $shop = EcommerceProduct::factory()->create(['sku' => $erp->sku]);
        $log = ProductSyncLog::factory()->create([
            'sku' => $erp->sku, 'erp_product_id' => $erp->id, 'ecommerce_product_id' => $shop->id,
        ]);

        $shop->delete();
        $erp->forceDelete();

        $log->refresh();
        $this->assertNull($log->erp_product_id);
        $this->assertNull($log->ecommerce_product_id);
        $this->assertSame($erp->sku, $log->sku);
    }
}
