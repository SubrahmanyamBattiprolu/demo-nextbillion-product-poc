<?php

namespace Tests\Feature\Sync;

use App\Models\IntegrationConfig;
use App\Sync\Decisions\SyncDecision;
use App\Sync\Filtering\ProductFilterService;
use App\Sync\Hashing\ProductHashService;
use Database\Seeders\MockApiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The seeded example configuration (MockApiSeeder::EXAMPLE_*) applied to the
 * 20 seeded products, read through the mock ERP API exactly as a sync would.
 */
class ExampleConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private IntegrationConfig $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MockApiSeeder::class);
        $this->config = IntegrationConfig::where('slug', 'mock-erp-to-mock-store')->sole();
    }

    /** @return array<string, array> keyed by SKU */
    private function erpProducts(): array
    {
        $data = $this->getJson('/api/mock/erp/products?per_page=100')->assertOk()->json('data');

        return array_column($data, null, 'sku');
    }

    private function decide(array $product, ?string $syncedHash = null): array
    {
        $hash = (new ProductHashService)->hash($product, $this->config->hashConfig());
        $decision = (new ProductFilterService)->decide($product, $hash, $syncedHash, $this->config->filterConfig());

        return [$decision->decision, $decision->reason, $hash];
    }

    public function test_first_run_creates_active_in_stock_products_only(): void
    {
        $decisions = array_map(fn ($p) => $this->decide($p)[0]->value, $this->erpProducts());

        $skipped = array_keys(array_filter($decisions, fn ($d) => $d === 'skip_create'));
        sort($skipped);

        // ERP-0004: active, stock 0. ERP-0015: discontinued. ERP-0019/0020: inactive.
        $this->assertSame(['ERP-0004', 'ERP-0015', 'ERP-0019', 'ERP-0020'], $skipped);
        $this->assertSame(16, count(array_filter($decisions, fn ($d) => $d === 'create')));
    }

    public function test_update_scenarios(): void
    {
        $products = $this->erpProducts();
        $lamp = $products['ERP-0001'];
        [, , $synced] = $this->decide($lamp);

        $scenario = function (array $changes) use ($lamp, $synced) {
            [$decision, $reason] = $this->decide(array_replace_recursive($lamp, $changes), $synced);

            return [$decision, $reason];
        };

        $this->assertSame([SyncDecision::SkipUnchanged, 'unchanged'], $scenario([]));
        $this->assertSame([SyncDecision::SkipUnchanged, 'unchanged'], $scenario(['source_payload' => ['warehouse' => 'WH-EAST']]), 'warehouse is ignored');
        $this->assertSame([SyncDecision::SkipUnchanged, 'unchanged'], $scenario(['updated_at' => '2030-01-01T00:00:00+00:00']), 'not an included field');
        $this->assertSame([SyncDecision::Update, 'update_filter_passed'], $scenario(['stock_quantity' => 3]));
        $this->assertSame([SyncDecision::Update, 'update_filter_passed'], $scenario(['status' => 'inactive']));
        $this->assertSame([SyncDecision::DeferUpdate, 'update_filter_rejected'], $scenario(['status' => 'discontinued']));
        $this->assertSame([SyncDecision::DeferUpdate, 'update_filter_rejected'], $scenario(['price' => '0.00']));
        $this->assertSame([SyncDecision::Update, 'bypass_filter_matched'], $scenario(['price' => '0.00', 'source_payload' => ['force_sync' => true]]));
    }
}
