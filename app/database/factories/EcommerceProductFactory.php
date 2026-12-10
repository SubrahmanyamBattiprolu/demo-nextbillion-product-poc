<?php

namespace Database\Factories;

use App\Enums\EcommerceProductStatus;
use App\Models\EcommerceProduct;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EcommerceProduct>
 */
class EcommerceProductFactory extends Factory
{
    public function definition(): array
    {
        return [
            'sku' => 'ERP-'.fake()->unique()->numerify('T#####'),
            'title' => ucwords(fake()->words(3, true)),
            'description' => fake()->sentence(12),
            'price' => fake()->randomFloat(2, 5, 500),
            'currency' => 'USD',
            'inventory_quantity' => fake()->numberBetween(0, 200),
            'status' => EcommerceProductStatus::Active,
            'source_payload' => null,
            'published_at' => now(),
        ];
    }
}
