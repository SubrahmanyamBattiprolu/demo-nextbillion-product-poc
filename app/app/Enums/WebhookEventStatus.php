<?php

namespace App\Enums;

enum WebhookEventStatus: string
{
    case Received = 'received';
    case Processing = 'processing';
    case Processed = 'processed';
    /** Nothing to do (e.g. an update for a product the ERP no longer has). */
    case Ignored = 'ignored';
    /** Retries exhausted. Replay with product-sync:replay-webhooks. */
    case Failed = 'failed';
}
