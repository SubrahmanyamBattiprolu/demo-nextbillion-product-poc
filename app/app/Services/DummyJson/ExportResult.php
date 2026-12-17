<?php

namespace App\Services\DummyJson;

/** Outcome of one export: what was written and where. */
final readonly class ExportResult
{
    public function __construct(
        public string $resource,
        public int $count,
        public string $disk,
        public string $path,
    ) {}

    /** @return array{resource: string, count: int, disk: string, path: string} */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
