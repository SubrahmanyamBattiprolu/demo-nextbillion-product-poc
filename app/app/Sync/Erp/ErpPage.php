<?php

namespace App\Sync\Erp;

use App\Sync\Exceptions\ErpScanException;

/**
 * One validated page of the list of an ERP resource. Construction fails with
 * ErpScanException unless the page is complete and well-formed.
 */
final class ErpPage
{
    /** @param  list<array<string, mixed>>  $records */
    private function __construct(
        public readonly int $page,
        public readonly int $lastPage,
        public readonly int $total,
        public readonly array $records,
    ) {}

    public static function fromResponse(int $page, int $perPage, mixed $json, ErpRecordRules $rules): self
    {
        $fail = fn (string $reason) => throw ErpScanException::page($page, $reason);

        if (! is_array($json) || ! isset($json['data'], $json['meta']) || ! is_array($json['meta'])) {
            $fail('response has no data/meta');
        }
        if (! is_array($json['data']) || ! array_is_list($json['data'])) {
            $fail('data is not a list');
        }

        $meta = $json['meta'];
        foreach (['current_page', 'last_page', 'per_page', 'total'] as $key) {
            if (! is_int($meta[$key] ?? null) || $meta[$key] < 0) {
                $fail("meta.{$key} is missing or not a non-negative integer");
            }
        }
        if ($meta['current_page'] !== $page) {
            $fail("meta.current_page is {$meta['current_page']}, expected {$page}");
        }
        if ($meta['per_page'] !== $perPage) {
            $fail("meta.per_page is {$meta['per_page']}, expected {$perPage}");
        }
        if ($meta['last_page'] < 1 || $page > $meta['last_page']) {
            $fail("page is beyond meta.last_page {$meta['last_page']}");
        }

        $expectedCount = $page < $meta['last_page']
            ? $perPage
            : $meta['total'] - ($page - 1) * $perPage;
        if ($expectedCount < 0 || count($json['data']) !== $expectedCount) {
            $fail('contains '.count($json['data'])." {$rules->name()}s, expected {$expectedCount}");
        }

        $seen = [];
        $keyField = $rules->keyField();
        foreach ($json['data'] as $i => $record) {
            $error = $rules->error($record);
            if ($error !== null) {
                $fail("{$rules->name()} {$i}: {$error}");
            }
            if (isset($seen[$record[$keyField]])) {
                $fail(strtoupper($keyField)." {$record[$keyField]} appears twice");
            }
            $seen[$record[$keyField]] = true;
        }

        return new self($page, $meta['last_page'], $meta['total'], $json['data']);
    }
}
