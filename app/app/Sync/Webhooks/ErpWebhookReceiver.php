<?php

namespace App\Sync\Webhooks;

use App\Enums\WebhookEventStatus;
use App\Enums\WebhookEventType;
use App\Jobs\ProcessErpWebhookJob;
use App\Models\IntegrationConfig;
use App\Models\WebhookEvent;
use App\Sync\Contracts\SyncQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Receives one ERP webhook delivery.
 *
 * In this order: finds the active integration, verifies the HMAC signature and
 * timestamp, validates the event, stores it once per (integration, id) and
 * queues ProcessErpWebhookJob. The signature is checked before the event is
 * validated, so an unsigned caller learns nothing about the event format.
 */
final class ErpWebhookReceiver
{
    public function __construct(private readonly SyncQueue $queue) {}

    /**
     * @param  string  $body  the raw request body, exactly as it was signed
     */
    public function receive(string $integrationSlug, ?string $timestamp, ?string $signature, string $body): WebhookReceipt
    {
        $config = IntegrationConfig::where('slug', $integrationSlug)->where('is_active', true)->first();
        // Same answer for unknown, inactive and unconfigured integrations.
        if ($config === null || blank($config->webhook_secret)) {
            return new WebhookReceipt(WebhookReceiptStatus::UnknownIntegration);
        }

        $rejected = WebhookSignature::check(
            $config->webhook_secret,
            $timestamp,
            $signature,
            $body,
            (int) config('product_sync.webhooks.tolerance_seconds'),
        );
        if ($rejected !== null) {
            Log::warning("ERP webhook rejected for {$config->slug}: {$rejected}");

            return new WebhookReceipt(WebhookReceiptStatus::InvalidSignature);
        }

        $payload = (array) json_decode($body, true);
        $validator = Validator::make($payload, [
            'id' => ['required', 'string', 'max:100'],
            'type' => ['required', 'string', Rule::enum(WebhookEventType::class)],
            'occurred_at' => ['nullable', 'date'],
            'data' => ['required', 'array'],
            'data.sku' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{1,64}$/'],
        ]);
        if ($validator->fails()) {
            return new WebhookReceipt(WebhookReceiptStatus::InvalidEvent, errors: $validator->errors()->toArray());
        }
        $event = $validator->validated();

        $inserted = WebhookEvent::insertOrIgnore([
            'integration_config_id' => $config->id,
            'event_id' => $event['id'],
            'type' => $event['type'],
            'sku' => $event['data']['sku'],
            'occurred_at' => isset($event['occurred_at']) ? Carbon::parse($event['occurred_at'])->utc() : null,
            'payload' => json_encode($payload),
            'status' => WebhookEventStatus::Received->value,
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($inserted === 0) {
            return new WebhookReceipt(WebhookReceiptStatus::Duplicate, $event['id']);
        }

        $stored = WebhookEvent::where('integration_config_id', $config->id)->where('event_id', $event['id'])->sole();
        $this->queue->pushWebhookEvent($stored->id);

        return new WebhookReceipt(WebhookReceiptStatus::Accepted, $event['id']);
    }
}
