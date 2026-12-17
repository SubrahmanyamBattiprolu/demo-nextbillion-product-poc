<?php

namespace App\Sync\Store;

use App\Enums\EcommerceProductStatus;
use App\Enums\ErpProductStatus;

/**
 * ERP product (as returned by the mock ERP API) → mock store payload.
 * ERP status active/inactive/discontinued → store active/draft/archived.
 */
final class EcommerceProductMapper
{
    /**
     * @param  array<string, mixed>  $erp
     * @return array<string, mixed>
     */
    public function fromErp(array $erp): array
    {
        return [
            'title' => $erp['name'],
            'description' => $erp['description'] ?? null,
            'price' => (string) $erp['price'],
            'currency' => $erp['currency'] ?? 'USD',
            'inventory_quantity' => $erp['stock_quantity'],
            'status' => (match (ErpProductStatus::tryFrom((string) ($erp['status'] ?? ''))) {
                ErpProductStatus::Active => EcommerceProductStatus::Active,
                ErpProductStatus::Discontinued => EcommerceProductStatus::Archived,
                default => EcommerceProductStatus::Draft,
            })->value,
        ];
    }
}
