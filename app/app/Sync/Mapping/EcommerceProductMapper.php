<?php

namespace App\Sync\Mapping;

/**
 * ERP product (as returned by the mock ERP API) → mock store payload.
 * ERP status active/inactive/discontinued → store active/draft/archived.
 */
final class EcommerceProductMapper
{
    public static function fromErp(array $erp): array
    {
        return [
            'title' => $erp['name'],
            'description' => $erp['description'] ?? null,
            'price' => (string) $erp['price'],
            'currency' => $erp['currency'] ?? 'USD',
            'inventory_quantity' => $erp['stock_quantity'],
            'status' => match ($erp['status'] ?? null) {
                'active' => 'active',
                'discontinued' => 'archived',
                default => 'draft',
            },
        ];
    }
}
