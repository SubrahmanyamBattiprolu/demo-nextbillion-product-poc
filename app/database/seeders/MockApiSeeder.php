<?php

namespace Database\Seeders;

use App\Enums\ErpProductStatus;
use App\Models\ErpProduct;
use App\Models\IntegrationConfig;
use Illuminate\Database\Seeder;

/**
 * Seeds the mock ERP with 20 fixed products (ERP-0001 .. ERP-0020) and one
 * integration config. Safe to run more than once: rows are matched on SKU/slug.
 * The mock eCommerce store is left empty, as it would be before a first sync.
 */
class MockApiSeeder extends Seeder
{
    /**
     * Example sync settings. Only these fields of an ERP product (as returned by
     * the mock ERP API) affect source_hash; the warehouse inside source_payload
     * does not, so moving stock between warehouses is not a product change.
     */
    public const EXAMPLE_SETTINGS = [
        'page_size' => 10,
        'timeout_seconds' => 10,
        'max_attempts' => 3,
        'hash' => [
            'include_fields' => [
                'name', 'description', 'category', 'brand', 'price',
                'currency', 'stock_quantity', 'status', 'source_payload',
            ],
            'ignore_fields' => ['source_payload.warehouse'],
        ],
    ];

    /**
     * Example filters:
     *  - create only active products that are in stock;
     *  - update only active or inactive products with a price of at least 1
     *    (discontinued products and zero prices are held back);
     *  - source_payload.force_sync = true bypasses the update filter.
     */
    public const EXAMPLE_FILTERS = [
        'create_policy' => [
            'match' => 'all',
            'rules' => [
                ['field' => 'status', 'operator' => 'equals', 'value' => 'active'],
                ['field' => 'stock_quantity', 'operator' => '>', 'value' => 0],
            ],
        ],
        'update_filter' => [
            'match' => 'all',
            'rules' => [
                ['field' => 'status', 'operator' => 'in', 'value' => ['active', 'inactive']],
                ['field' => 'price', 'operator' => '>=', 'value' => 1],
            ],
        ],
        'bypass_filter' => [
            'match' => 'any',
            'rules' => [
                ['field' => 'source_payload.force_sync', 'operator' => 'equals', 'value' => true],
            ],
        ],
    ];

    /** @var list<array{0: string, 1: string, 2: string, 3: string, 4: int}> name, category, brand, price, stock */
    private const PRODUCTS = [
        ['Wireless Headphones', 'audio', 'Sonora', '129.99', 45],
        ['Bluetooth Speaker', 'audio', 'Sonora', '59.90', 120],
        ['Studio Monitor Pair', 'audio', 'Acoustix', '349.00', 12],
        ['USB Microphone', 'audio', 'Acoustix', '89.50', 0],
        ['Mechanical Keyboard', 'computing', 'Keyforge', '109.00', 60],
        ['Wireless Mouse', 'computing', 'Keyforge', '29.99', 200],
        ['27-inch Monitor', 'computing', 'Viewline', '279.00', 18],
        ['USB-C Docking Station', 'computing', 'Portwise', '149.00', 33],
        ['Laptop Stand', 'computing', 'Portwise', '39.95', 75],
        ['1TB Portable SSD', 'computing', 'Datacore', '99.99', 90],
        ['Espresso Machine', 'home', 'Brewhaus', '449.00', 8],
        ['Electric Kettle', 'home', 'Brewhaus', '49.00', 64],
        ['Air Purifier', 'home', 'Purely', '199.00', 21],
        ['Smart LED Bulb 4-Pack', 'home', 'Lumo', '34.99', 150],
        ['Robot Vacuum', 'home', 'Purely', '299.00', 5],
        ['Camping Tent 2P', 'outdoor', 'Trailmark', '179.00', 14],
        ['Trekking Poles', 'outdoor', 'Trailmark', '45.00', 40],
        ['Insulated Water Bottle', 'outdoor', 'Hydra', '24.95', 300],
        ['Headlamp 400lm', 'outdoor', 'Trailmark', '27.50', 85],
        ['Sleeping Bag -5C', 'outdoor', 'Trailmark', '129.00', 0],
    ];

    public function run(): void
    {
        foreach (self::PRODUCTS as $i => [$name, $category, $brand, $price, $stock]) {
            $n = $i + 1;
            $sku = sprintf('ERP-%04d', $n);

            ErpProduct::withTrashed()->updateOrCreate(['sku' => $sku], [
                'name' => $name,
                'description' => "{$brand} {$name}.",
                'category' => $category,
                'brand' => $brand,
                'price' => $price,
                'currency' => 'USD',
                'stock_quantity' => $stock,
                // Two inactive and one discontinued product to exercise filters.
                'status' => match ($n) {
                    19, 20 => ErpProductStatus::Inactive,
                    15 => ErpProductStatus::Discontinued,
                    default => ErpProductStatus::Active,
                },
                'source_payload' => [
                    'erp_item_no' => 100000 + $n,
                    'weight_kg' => round(0.25 * $n, 2),
                    'warehouse' => $n % 2 === 0 ? 'WH-EAST' : 'WH-WEST',
                    'tax_class' => 'standard',
                ],
            ])->restore();
        }

        $base = rtrim((string) config('mock_apis.base_url'), '/');

        IntegrationConfig::updateOrCreate(['slug' => 'mock-erp-to-mock-store'], [
            'name' => 'Mock ERP to mock store',
            'erp_base_url' => "{$base}/api/mock/erp",
            'ecommerce_base_url' => "{$base}/api/mock/ecommerce",
            'filters' => self::EXAMPLE_FILTERS,
            'settings' => self::EXAMPLE_SETTINGS,
            'is_active' => true,
            // Shared with the mock ERP (config/mock_apis.php erp_webhooks.secret).
            'webhook_secret' => (string) config('mock_apis.erp_webhooks.secret'),
        ]);
    }
}
