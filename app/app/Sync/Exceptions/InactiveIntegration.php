<?php

namespace App\Sync\Exceptions;

use App\Models\IntegrationConfig;
use InvalidArgumentException;

final class InactiveIntegration extends InvalidArgumentException
{
    public function __construct(IntegrationConfig $config)
    {
        parent::__construct("Integration {$config->slug} is not active.");
    }
}
