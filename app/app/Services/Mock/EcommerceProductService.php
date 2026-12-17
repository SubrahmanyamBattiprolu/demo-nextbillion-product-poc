<?php

namespace App\Services\Mock;

use App\Models\EcommerceProduct;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/**
 * Data access for the mock eCommerce product API. Products are addressed by
 * SKU and removal is a hard delete. The request body of the last write is kept
 * in source_payload.
 */
final class EcommerceProductService
{
    /** @param  array{status?: ?string, updated_since?: ?string}  $filters */
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        return EcommerceProduct::query()
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['updated_since'] ?? null, fn ($q, $since) => $q->where('updated_at', '>=', Carbon::parse($since)))
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function find(string $sku): EcommerceProduct
    {
        return EcommerceProduct::where('sku', $sku)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes  validated fields
     * @param  array<string, mixed>  $payload  the request body as it was sent
     */
    public function create(array $attributes, array $payload): EcommerceProduct
    {
        return EcommerceProduct::create([...$attributes, 'source_payload' => $payload])->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes  validated fields
     * @param  array<string, mixed>  $payload  the request body as it was sent
     */
    public function update(string $sku, array $attributes, array $payload): EcommerceProduct
    {
        $product = $this->find($sku);
        $product->update([...$attributes, 'source_payload' => $payload]);

        return $product;
    }

    public function delete(string $sku): void
    {
        $this->find($sku)->delete();
    }
}
