<?php

namespace App\Enums;

/** Event types the ERP sends. Only a hint: the product is always re-read. */
enum WebhookEventType: string
{
    case ProductCreated = 'product.created';
    case ProductUpdated = 'product.updated';
    case ProductDeleted = 'product.deleted';
}
