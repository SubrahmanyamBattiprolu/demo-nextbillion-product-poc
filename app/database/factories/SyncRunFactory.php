<?php

namespace Database\Factories;

use App\Enums\SyncRunStatus;
use App\Enums\SyncRunType;
use App\Models\IntegrationConfig;
use App\Models\SyncRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SyncRun>
 */
class SyncRunFactory extends Factory
{
    public function definition(): array
    {
        return [
            'integration_config_id' => IntegrationConfig::factory(),
            'type' => SyncRunType::Full,
            'status' => SyncRunStatus::Pending,
            'filters' => ['statuses' => ['active']],
        ];
    }

    public function completed(): static
    {
        return $this->state(fn () => [
            'status' => SyncRunStatus::Completed,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);
    }
}
