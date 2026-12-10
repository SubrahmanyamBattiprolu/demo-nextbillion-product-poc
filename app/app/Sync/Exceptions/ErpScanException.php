<?php

namespace App\Sync\Exceptions;

use RuntimeException;

/** A page of the ERP scan could not be fetched or failed validation. The scan is failed. */
final class ErpScanException extends RuntimeException
{
    public static function page(int $page, string $reason): self
    {
        return new self("ERP page {$page}: {$reason}");
    }

    public static function scan(string $reason): self
    {
        return new self("ERP scan: {$reason}");
    }
}
