<?php

namespace App\Sync\Exceptions;

use InvalidArgumentException;

/**
 * Thrown when hash or filter configuration is invalid. Every problem found is
 * listed, each prefixed with the path of the offending entry.
 */
final class InvalidSyncConfiguration extends InvalidArgumentException
{
    /** @param list<string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Invalid sync configuration: '.implode('; ', $errors));
    }
}
