<?php

namespace App\Http\Resources\Webhooks;

use App\Sync\Webhooks\WebhookReceipt;
use App\Sync\Webhooks\WebhookReceiptStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The HTTP answer to a webhook delivery.
 *
 * @property WebhookReceipt $resource
 */
class WebhookReceiptResource extends JsonResource
{
    /** The body is not wrapped in "data". */
    public static $wrap = null;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return match ($this->resource->status) {
            WebhookReceiptStatus::Accepted => ['status' => 'accepted', 'event' => $this->resource->eventId],
            WebhookReceiptStatus::Duplicate => ['status' => 'duplicate'],
            WebhookReceiptStatus::InvalidSignature => ['message' => 'Invalid signature.'],
            WebhookReceiptStatus::UnknownIntegration => ['message' => 'Not found.'],
            WebhookReceiptStatus::InvalidEvent => ['message' => 'Invalid event.', 'errors' => $this->resource->errors],
        };
    }

    public function withResponse(Request $request, JsonResponse $response): void
    {
        $response->setStatusCode(match ($this->resource->status) {
            WebhookReceiptStatus::Accepted => 202,
            WebhookReceiptStatus::Duplicate => 200,
            WebhookReceiptStatus::InvalidSignature => 401,
            WebhookReceiptStatus::UnknownIntegration => 404,
            WebhookReceiptStatus::InvalidEvent => 422,
        });
    }
}
