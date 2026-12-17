<?php

namespace App\Sync\Erp;

use App\Sync\Exceptions\ErpScanException;
use App\Sync\Support\ErpTimestamp;
use Illuminate\Support\Carbon;

/**
 * One validated page of the ERP change feed (/{resource}/changes). Fails with
 * ErpScanException unless every record is well-formed, carries updated_at,
 * and the page is strictly ordered by (updated_at, id) after the cursor it was
 * requested with, ending at meta.next_cursor.
 */
final class ErpChangePage
{
    /**
     * @param  list<array<string, mixed>>  $present  records that exist in the ERP
     * @param  array<string, Carbon>  $deleted  key => deleted_at
     */
    private function __construct(
        public readonly int $page,
        public readonly array $present,
        public readonly array $deleted,
        public readonly bool $hasMore,
        public readonly ?ErpCursor $next,
    ) {}

    public static function fromResponse(int $page, ?ErpCursor $after, mixed $json, ErpRecordRules $rules): self
    {
        $fail = fn (string $reason) => throw ErpScanException::page($page, $reason);

        if (! is_array($json) || ! isset($json['data'], $json['meta']) || ! is_array($json['data'])
            || ! array_is_list($json['data']) || ! is_array($json['meta'])) {
            $fail('response has no data list/meta');
        }
        if (! is_bool($json['meta']['has_more'] ?? null)) {
            $fail('meta.has_more is missing');
        }
        if ($json['meta']['has_more'] && $json['data'] === []) {
            $fail('meta.has_more is true on an empty page');
        }

        $name = $rules->name();
        $present = [];
        $deleted = [];
        $previous = $after;
        foreach ($json['data'] as $i => $record) {
            if (($error = $rules->error($record, allowDeleted: true)) !== null) {
                $fail("{$name} {$i}: {$error}");
            }
            $key = $record[$rules->keyField()];
            $updatedAt = ErpTimestamp::parse($record['updated_at'] ?? null);
            if ($updatedAt === null) {
                $fail("{$name} {$key}: updated_at is missing");
            }
            $position = new ErpCursor($updatedAt, $record['id']);
            if ($previous !== null && ! $position->after($previous)) {
                $fail("{$name} {$key} is out of (updated_at, id) order");
            }
            $previous = $position;

            if (($record['deleted_at'] ?? null) !== null) {
                $deletedAt = ErpTimestamp::parse($record['deleted_at']) ?? $fail("{$name} {$key}: deleted_at is invalid");
                unset($present[$key]);
                $deleted[$key] = $deletedAt;
            } else {
                unset($deleted[$key]);
                $present[$key] = $record;
            }
        }

        $next = null;
        if ($json['data'] !== []) {
            $nc = $json['meta']['next_cursor'] ?? null;
            $next = is_array($nc) ? ErpCursor::fromArray($nc) : null;
            if ($next === null || ! $next->equals($previous)) {
                $fail("meta.next_cursor does not match the last {$name}");
            }
        }

        return new self($page, array_values($present), $deleted, $json['meta']['has_more'], $next);
    }
}
