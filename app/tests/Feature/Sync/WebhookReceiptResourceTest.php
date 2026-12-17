<?php

namespace Tests\Feature\Sync;

use App\Http\Resources\Webhooks\WebhookReceiptResource;
use App\Sync\Webhooks\WebhookReceipt;
use App\Sync\Webhooks\WebhookReceiptStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebhookReceiptResourceTest extends TestCase
{
    /** @return array<string, array{WebhookReceipt, int, array<string, mixed>}> */
    public static function receipts(): array
    {
        $errors = ['data.sku' => ['The data.sku field is required.']];

        return [
            'accepted' => [new WebhookReceipt(WebhookReceiptStatus::Accepted, 'evt_1'), 202, ['status' => 'accepted', 'event' => 'evt_1']],
            'duplicate' => [new WebhookReceipt(WebhookReceiptStatus::Duplicate, 'evt_1'), 200, ['status' => 'duplicate']],
            'invalid signature' => [new WebhookReceipt(WebhookReceiptStatus::InvalidSignature), 401, ['message' => 'Invalid signature.']],
            'unknown integration' => [new WebhookReceipt(WebhookReceiptStatus::UnknownIntegration), 404, ['message' => 'Not found.']],
            'invalid event' => [new WebhookReceipt(WebhookReceiptStatus::InvalidEvent, errors: $errors), 422, ['message' => 'Invalid event.', 'errors' => $errors]],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('receipts')]
    public function test_status_and_exact_body(WebhookReceipt $receipt, int $status, array $body): void
    {
        $response = (new WebhookReceiptResource($receipt))->response();

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame($body, $response->getData(true));
    }
}
