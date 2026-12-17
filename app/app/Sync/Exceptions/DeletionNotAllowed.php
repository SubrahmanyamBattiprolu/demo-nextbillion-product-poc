<?php

namespace App\Sync\Exceptions;

use App\Models\SyncRun;
use RuntimeException;

/** The run may not be used to delete products. */
final class DeletionNotAllowed extends RuntimeException
{
    public static function notExplicit(SyncRun $run): self
    {
        return new self("Run {$run->uuid} cannot drive explicit deletions.");
    }

    public static function notInReview(SyncRun $run): self
    {
        return new self("Run {$run->uuid} is not in deletion_review.");
    }

    public static function ineligible(SyncRun $run, string $reason): self
    {
        return new self("Run {$run->uuid} cannot drive deletions: {$reason}.");
    }
}
