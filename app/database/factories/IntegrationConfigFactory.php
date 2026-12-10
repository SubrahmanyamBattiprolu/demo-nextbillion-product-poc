<?php

namespace Database\Factories;

use App\Models\IntegrationConfig;
use Database\Seeders\MockApiSeeder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<IntegrationConfig>
 */
class IntegrationConfigFactory extends Factory
{
    public function definition(): array
    {
        $name = 'Integration '.Str::upper(Str::random(6));

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'erp_base_url' => 'http://nginx/api/mock/erp',
            'ecommerce_base_url' => 'http://nginx/api/mock/ecommerce',
            'filters' => MockApiSeeder::EXAMPLE_FILTERS,
            'settings' => MockApiSeeder::EXAMPLE_SETTINGS,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
