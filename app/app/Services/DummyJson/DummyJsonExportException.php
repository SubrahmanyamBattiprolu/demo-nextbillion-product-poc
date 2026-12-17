<?php

namespace App\Services\DummyJson;

use RuntimeException;

/** An export could not be read from dummyjson.com or written to the disk. */
final class DummyJsonExportException extends RuntimeException
{
    public static function notWritten(string $path, string $disk): self
    {
        return new self("Could not write {$path} to the {$disk} disk.");
    }

    public static function missingList(string $resource): self
    {
        return new self("dummyjson response for {$resource} has no \"{$resource}\" list.");
    }
}
