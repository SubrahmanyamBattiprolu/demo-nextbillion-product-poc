<?php

namespace App\Sync\Webhooks;

/** Result of receiving one webhook delivery. */
final readonly class WebhookReceipt
{
    /** @param  array<string, list<string>>  $errors  validation errors, for InvalidEvent */
    public function __construct(
        public WebhookReceiptStatus $status,
        public ?string $eventId = null,
        public array $errors = [],
    ) {}
}
