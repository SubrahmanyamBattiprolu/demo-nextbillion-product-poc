<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\WebhookEventStatus;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessErpWebhookJob;
use App\Models\IntegrationConfig;
use App\Models\WebhookEvent;
use App\Sync\Webhooks\WebhookSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * POST /api/webhooks/erp/{integration slug}
 *
 * Body: {"id": "evt_…", "type": "product.created|product.updated|product.deleted",
 *        "occurred_at": "ISO-8601", "data": {"sku": "…"}}
 *
 * Verifies the HMAC signature and timestamp, stores the event once per
 * (integration, id) and answers 202 at once. Processing is queued
 * (ProcessErpWebhookJob) and treats the event as a hint: the product is
 * re-fetched from the ERP, so order, duplicates and payload contents do not
 * matter. A repeated delivery answers 200 "duplicate" and does nothing.
 */
class ErpWebhookController extends Controller
{
    public const TYPES = ['product.created', 'product.updated', 'product.deleted'];

    public function __invoke(Request $request, string $integration): JsonResponse
    {
        $config = IntegrationConfig::where('slug', $integration)->where('is_active', true)->first();
        // Same answer for unknown, inactive and unconfigured integrations.
        if ($config === null || blank($config->webhook_secret)) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $rejected = WebhookSignature::check(
            $config->webhook_secret,
            $request->header(WebhookSignature::TIMESTAMP_HEADER),
            $request->header(WebhookSignature::SIGNATURE_HEADER),
            $request->getContent(),
            (int) config('product_sync.webhooks.tolerance_seconds'),
        );
        if ($rejected !== null) {
            Log::warning("ERP webhook rejected for {$config->slug}: {$rejected}");

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $validator = Validator::make($request->json()->all(), [
            'id' => ['required', 'string', 'max:100'],
            'type' => ['required', 'string', 'in:'.implode(',', self::TYPES)],
            'occurred_at' => ['nullable', 'date'],
            'data' => ['required', 'array'],
            'data.sku' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{1,64}$/'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Invalid event.', 'errors' => $validator->errors()], 422);
        }
        $event = $validator->validated();

        $inserted = WebhookEvent::insertOrIgnore([
            'integration_config_id' => $config->id,
            'event_id' => $event['id'],
            'type' => $event['type'],
            'sku' => $event['data']['sku'],
            'occurred_at' => isset($event['occurred_at']) ? Carbon::parse($event['occurred_at'])->utc() : null,
            'payload' => json_encode($request->json()->all()),
            'status' => WebhookEventStatus::Received->value,
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted === 0) {
            return response()->json(['status' => 'duplicate'], 200);
        }

        $stored = WebhookEvent::where('integration_config_id', $config->id)->where('event_id', $event['id'])->sole();
        ProcessErpWebhookJob::dispatch($stored->id);

        return response()->json(['status' => 'accepted', 'event' => $event['id']], 202);
    }
}
