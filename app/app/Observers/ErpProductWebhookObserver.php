<?php

namespace App\Observers;

use App\Enums\WebhookEventType;
use App\Jobs\SendMockErpWebhookJob;
use App\Models\ErpProduct;
use Illuminate\Support\Str;

/**
 * Development only: makes the mock ERP send product.created / updated /
 * deleted webhooks. Off unless mock_apis.erp_webhooks.enabled is true.
 * Jobs are queued after the ERP transaction commits.
 */
class ErpProductWebhookObserver
{
    public function created(ErpProduct $product): void
    {
        $this->send(WebhookEventType::ProductCreated, $product);
    }

    public function updated(ErpProduct $product): void
    {
        // A soft delete also fires "updated" (deleted_at changes); "deleted" covers it.
        if (! $product->wasChanged('deleted_at')) {
            $this->send(WebhookEventType::ProductUpdated, $product);
        }
    }

    public function deleted(ErpProduct $product): void
    {
        $this->send(WebhookEventType::ProductDeleted, $product);
    }

    public function restored(ErpProduct $product): void
    {
        $this->send(WebhookEventType::ProductCreated, $product);
    }

    private function send(WebhookEventType $type, ErpProduct $product): void
    {
        if (! config('mock_apis.enabled') || ! config('mock_apis.erp_webhooks.enabled')) {
            return;
        }

        SendMockErpWebhookJob::dispatch([
            'id' => 'evt_'.Str::ulid(),
            'type' => $type->value,
            'occurred_at' => now()->toIso8601String(),
            'data' => ['sku' => $product->sku],
        ])->afterCommit();
    }
}
