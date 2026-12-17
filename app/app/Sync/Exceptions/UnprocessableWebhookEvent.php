<?php

namespace App\Sync\Exceptions;

use RuntimeException;

/** The product of a webhook event cannot be recorded. Retrying will not help. */
final class UnprocessableWebhookEvent extends RuntimeException {}
