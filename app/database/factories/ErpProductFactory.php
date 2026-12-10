<?php

namespace Database\Factories;

use App\Enums\ErpProductStatus;
use App\Models\ErpProduct;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ErpProduct>
 */
class ErpProductFactory extends Factory
{
    public function definition(): array
    {
        return [
            'sku' => 'ERP-'.fake()->unique()->numerify('T#####'),
            'name' => ucwords(fake()->words(3, true)),
            'description' => fake()->sentence(12),
            'category' => fake()->randomElement(['audio', 'computing', 'home', 'outdoor']),
            'brand' => fake()->company(),
            'price' => fake()->randomFloat(2, 5, 500),
            'currency' => 'USD',
            'stock_quantity' => fake()->numberBetween(0, 200),
            'status' => ErpProductStatus::Active,
            'source_payload' => [
                'weight_kg' => fake()->randomFloat(2, 0.1, 20),
                'warehouse' => fake()->randomElement(['WH-EAST', 'WH-WEST']),
            ],
        ];
    }

    public function status(ErpProductStatus $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }
}
