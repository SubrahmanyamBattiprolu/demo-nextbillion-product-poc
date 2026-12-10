<?php

namespace Tests\Feature\MockApis;

use App\Models\EcommerceProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SimulatedFailureTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/mock/ecommerce/products';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mock_apis.ecommerce.simulate_failures' => ['skus' => ['ERP-0003', 'ERP-0007'], 'status' => 503]]);
    }

    public function test_create_fails_for_selected_sku_and_writes_nothing(): void
    {
        $this->postJson(self::URL, ['sku' => 'ERP-0003', 'title' => 'Monitors', 'price' => 349])
            ->assertStatus(503)
            ->assertJson(['simulated' => true, 'sku' => 'ERP-0003']);

        $this->assertDatabaseMissing('ecommerce_products', ['sku' => 'ERP-0003']);
    }

    public function test_other_skus_are_unaffected(): void
    {
        $this->postJson(self::URL, ['sku' => 'ERP-0004', 'title' => 'Mic', 'price' => 89.5])->assertCreated();
        $this->getJson(self::URL)->assertOk();
    }

    public function test_show_update_and_delete_fail_for_selected_sku(): void
    {
        $product = EcommerceProduct::factory()->create(['sku' => 'ERP-0007', 'price' => 10]);

        $this->getJson(self::URL.'/ERP-0007')->assertStatus(503);
        $this->putJson(self::URL.'/ERP-0007', ['price' => 20])->assertStatus(503);
        $this->deleteJson(self::URL.'/ERP-0007')->assertStatus(503);

        $this->assertSame('10.00', $product->fresh()->price);
    }

    public function test_status_code_is_configurable(): void
    {
        config(['mock_apis.ecommerce.simulate_failures.status' => 429]);
        $this->postJson(self::URL, ['sku' => 'ERP-0003', 'title' => 'X', 'price' => 1])->assertStatus(429);

        config(['mock_apis.ecommerce.simulate_failures.status' => 200]);
        $this->postJson(self::URL, ['sku' => 'ERP-0003', 'title' => 'X', 'price' => 1])->assertStatus(503);
    }

    public function test_no_failures_when_no_skus_are_configured(): void
    {
        config(['mock_apis.ecommerce.simulate_failures.skus' => []]);

        $this->postJson(self::URL, ['sku' => 'ERP-0003', 'title' => 'X', 'price' => 1])->assertCreated();
    }

    public function test_never_applies_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->postJson(self::URL, ['sku' => 'ERP-0003', 'title' => 'X', 'price' => 1])->assertCreated();
    }

    public function test_the_erp_api_is_never_affected(): void
    {
        $this->postJson('/api/mock/erp/products', ['sku' => 'ERP-0003', 'name' => 'X', 'price' => 1])->assertCreated();
    }
}
