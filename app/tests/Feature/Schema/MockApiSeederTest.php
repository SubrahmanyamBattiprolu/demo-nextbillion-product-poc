<?php

namespace Tests\Feature\Schema;

use App\Models\EcommerceProduct;
use App\Models\ErpProduct;
use App\Models\IntegrationConfig;
use Database\Seeders\MockApiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MockApiSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_twenty_erp_products_and_one_config(): void
    {
        $this->seed(MockApiSeeder::class);

        $this->assertSame(20, ErpProduct::count());
        $this->assertSame(
            collect(range(1, 20))->map(fn ($n) => sprintf('ERP-%04d', $n))->all(),
            ErpProduct::orderBy('id')->pluck('sku')->all(),
        );
        $this->assertSame(0, EcommerceProduct::count());

        $config = IntegrationConfig::sole();
        $this->assertSame('mock-erp-to-mock-store', $config->slug);
        // MySQL JSON reorders object keys (list order is kept), so compare without key order.
        $this->assertEquals(MockApiSeeder::EXAMPLE_FILTERS, $config->filters);
        $this->assertSame(['source_payload.warehouse'], $config->hashConfig()->ignoreFields);
        $this->assertNotNull($config->filterConfig()->createPolicy);
        $this->assertStringEndsWith('/api/mock/erp', $config->erp_base_url);
    }

    public function test_it_is_idempotent_and_restores_removed_products(): void
    {
        $this->seed(MockApiSeeder::class);
        ErpProduct::where('sku', 'ERP-0005')->first()->delete();

        $this->seed(MockApiSeeder::class);

        $this->assertSame(20, ErpProduct::count());
        $this->assertSame(20, ErpProduct::withTrashed()->count());
        $this->assertSame(1, IntegrationConfig::count());
    }

    public function test_database_seeder_includes_mock_data(): void
    {
        $this->seed();

        $this->assertSame(20, ErpProduct::count());
    }
}
