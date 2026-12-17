<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Http\Resources\Webhooks\WebhookReceiptResource;
use App\Sync\Webhooks\ErpWebhookReceiver;
use App\Sync\Webhooks\WebhookSignature;
use Illuminate\Http\Request;

/**
 * POST /api/webhooks/erp/{integration slug}
 *
 * Body: {"id": "evt_…", "type": "product.created|product.updated|product.deleted",
 *        "occurred_at": "ISO-8601", "data": {"sku": "…"}}
 *
 * ErpWebhookReceiver verifies the HMAC signature and timestamp, stores the
 * event once per (integration, id) and queues it; the answer is immediate:
 * 202 accepted, 200 duplicate, 401 bad signature, 404 unknown integration,
 * 422 invalid event. Processing (ProcessErpWebhookJob) treats the event as a
 * hint: the product is re-fetched from the ERP, so order, duplicates and
 * payload contents do not matter.
 */
class ErpWebhookController extends Controller
{
    public function __invoke(Request $request, string $integration, ErpWebhookReceiver $receiver): WebhookReceiptResource
    {
        return new WebhookReceiptResource($receiver->receive(
            $integration,
            $request->header(WebhookSignature::TIMESTAMP_HEADER),
            $request->header(WebhookSignature::SIGNATURE_HEADER),
            $request->getContent(),
        ));
    }
}
