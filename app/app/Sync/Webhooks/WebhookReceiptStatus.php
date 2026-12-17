<?php

namespace App\Sync\Webhooks;

/** What ErpWebhookReceiver did with a delivery. */
enum WebhookReceiptStatus: string
{
    case Accepted = 'accepted';
    case Duplicate = 'duplicate';
    case InvalidSignature = 'invalid_signature';
    case UnknownIntegration = 'unknown_integration';
    case InvalidEvent = 'invalid_event';
}
