<?php

namespace App\Services\Mock;

use App\Models\ErpProduct;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Data access for the mock ERP product API. Products are addressed by SKU and
 * removal is a soft delete.
 */
final class ErpProductService
{
    /** @param  array{status?: ?string, updated_since?: ?string}  $filters */
    public function paginate(array $filters, int $perPage, bool $includeDeleted = false): LengthAwarePaginator
    {
        return ErpProduct::query()
            ->when($includeDeleted, fn ($q) => $q->withTrashed())
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['updated_since'] ?? null, fn ($q, $since) => $q->where('updated_at', '>=', Carbon::parse($since)))
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * One page of the change feed: every product, including soft-deleted ones
     * (deleted_at set), with (updated_at, id) greater than the cursor, ordered
     * by updated_at then id. Paging by that pair never skips a product: a
     * product updated during the read moves to a later position.
     *
     * @return array{rows: Collection<int, ErpProduct>, has_more: bool, next_cursor: ?array{updated_at: string, id: int}}
     */
    public function changes(?string $updatedAfter, int $afterId, int $limit): array
    {
        $rows = ErpProduct::withTrashed()
            ->when($updatedAfter, function ($q, $after) use ($afterId) {
                $after = Carbon::parse($after);
                $q->where(fn ($q) => $q->where('updated_at', '>', $after)
                    ->orWhere(fn ($q) => $q->where('updated_at', '=', $after)->where('id', '>', $afterId)));
            })
            ->orderBy('updated_at')->orderBy('id')
            ->limit($limit + 1)
            ->get();

        $page = $rows->take($limit);
        $last = $page->last();

        return [
            'rows' => $page,
            'has_more' => $rows->count() > $limit,
            'next_cursor' => $last ? ['updated_at' => $last->updated_at->toIso8601String(), 'id' => $last->id] : null,
        ];
    }

    public function find(string $sku, bool $includeDeleted = false): ErpProduct
    {
        return ErpProduct::when($includeDeleted, fn ($q) => $q->withTrashed())
            ->where('sku', $sku)->firstOrFail();
    }

    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): ErpProduct
    {
        return ErpProduct::create($attributes)->refresh();
    }

    /** @param  array<string, mixed>  $attributes */
    public function update(string $sku, array $attributes): ErpProduct
    {
        $product = $this->find($sku);
        $product->update($attributes);

        return $product;
    }

    public function delete(string $sku): void
    {
        $this->find($sku)->delete();
    }
}
