<?php

namespace Tests\Feature\MockApis;

use App\Models\EcommerceProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EcommerceProductApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/mock/ecommerce/products';

    private function payload(array $overrides = []): array
    {
        return [
            'sku' => 'ERP-0001',
            'title' => 'Wireless Headphones',
            'description' => 'Sonora Wireless Headphones.',
            'price' => 129.99,
            'currency' => 'USD',
            'inventory_quantity' => 45,
            'status' => 'active',
            ...$overrides,
        ];
    }

    public function test_store_starts_empty(): void
    {
        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
    }

    public function test_pagination(): void
    {
        EcommerceProduct::factory()->count(23)->create();

        $this->getJson(self::URL)->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('meta.last_page', 3);
        $this->getJson(self::URL.'?page=3')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson(self::URL.'?per_page=100')->assertOk()->assertJsonCount(23, 'data')->assertJsonPath('meta.last_page', 1);
        $this->getJson(self::URL.'?per_page=500')->assertUnprocessable();

        $ids = array_column($this->getJson(self::URL.'?per_page=100')->json('data'), 'id');
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);
    }

    public function test_create_product_and_keep_the_source_payload(): void
    {
        $this->postJson(self::URL, $this->payload(['extra_field' => 'kept']))
            ->assertCreated()
            ->assertJsonPath('data.sku', 'ERP-0001')
            ->assertJsonPath('data.title', 'Wireless Headphones')
            ->assertJsonPath('data.price', '129.99')
            ->assertJsonPath('data.inventory_quantity', 45);

        $product = EcommerceProduct::where('sku', 'ERP-0001')->sole();
        $this->assertSame('kept', $product->source_payload['extra_field']);
    }

    public function test_create_rejects_duplicates_and_invalid_input(): void
    {
        $this->postJson(self::URL, $this->payload())->assertCreated();

        $this->postJson(self::URL, $this->payload())->assertUnprocessable()->assertJsonValidationErrors('sku');
        $this->postJson(self::URL, ['sku' => 'X'])->assertUnprocessable()->assertJsonValidationErrors(['title', 'price']);
        $this->postJson(self::URL, $this->payload(['sku' => 'ERP-0002', 'status' => 'live']))
            ->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_show_and_update(): void
    {
        $this->postJson(self::URL, $this->payload())->assertCreated();

        $this->getJson(self::URL.'/ERP-0001')->assertOk()->assertJsonPath('data.title', 'Wireless Headphones');
        $this->putJson(self::URL.'/ERP-0001', ['price' => 119, 'inventory_quantity' => 40])
            ->assertOk()
            ->assertJsonPath('data.price', '119.00')
            ->assertJsonPath('data.inventory_quantity', 40)
            ->assertJsonPath('data.title', 'Wireless Headphones');

        $this->assertSame(['price' => 119, 'inventory_quantity' => 40], EcommerceProduct::sole()->source_payload);
        $this->patchJson(self::URL.'/ERP-0001', ['sku' => 'NEW'])->assertUnprocessable();
        $this->putJson(self::URL.'/MISSING', ['price' => 1])->assertNotFound();
    }

    public function test_remove_product_deletes_it(): void
    {
        $this->postJson(self::URL, $this->payload())->assertCreated();

        $this->deleteJson(self::URL.'/ERP-0001')->assertNoContent();

        $this->assertDatabaseMissing('ecommerce_products', ['sku' => 'ERP-0001']);
        $this->getJson(self::URL.'/ERP-0001')->assertNotFound();
        $this->deleteJson(self::URL.'/ERP-0001')->assertNotFound();
        // The SKU can be created again after removal.
        $this->postJson(self::URL, $this->payload())->assertCreated();
    }
}
