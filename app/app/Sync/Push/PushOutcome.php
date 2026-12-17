<?php

namespace App\Sync\Push;

use Throwable;

/** What the queued job must do after a push attempt. */
final readonly class PushOutcome
{
    private function __construct(
        public ?int $retryAfterSeconds = null,
        public ?Throwable $failure = null,
    ) {}

    public static function done(): self
    {
        return new self;
    }

    public static function retryAfter(int $seconds): self
    {
        return new self(retryAfterSeconds: $seconds);
    }

    public static function failed(Throwable $failure): self
    {
        return new self(failure: $failure);
    }
}
