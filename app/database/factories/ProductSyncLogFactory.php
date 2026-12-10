<?php

namespace Database\Factories;

use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Models\ProductSyncLog;
use App\Models\SyncRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductSyncLog>
 */
class ProductSyncLogFactory extends Factory
{
    public function definition(): array
    {
        return [
            'sync_run_id' => SyncRun::factory(),
            'sku' => 'ERP-'.fake()->unique()->numerify('T#####'),
            'action' => SyncAction::Create,
            'status' => SyncLogStatus::Success,
            'attempt' => 1,
            'http_status' => 201,
        ];
    }

    public function failed(int $httpStatus = 503): static
    {
        return $this->state(fn () => [
            'status' => SyncLogStatus::Failed,
            'http_status' => $httpStatus,
            'message' => 'Destination API error',
        ]);
    }
}
