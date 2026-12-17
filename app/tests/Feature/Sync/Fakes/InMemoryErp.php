<?php

namespace Tests\Feature\Sync\Fakes;

use App\Models\IntegrationConfig;
use App\Sync\Contracts\ErpProductSource;
use App\Sync\Erp\ErpChangePage;
use App\Sync\Erp\ErpCursor;
use App\Sync\Erp\ErpPage;
use App\Sync\Erp\ErpProductRules;
use App\Sync\SyncSettings;

/** An ERP with one product and no HTTP API. */
final class InMemoryErp implements ErpProductSource
{
    public const PRODUCT = [
        'id' => 1, 'sku' => 'MEM-1', 'name' => 'In memory', 'price' => '5.00', 'stock_quantity' => 3,
        'status' => 'active', 'updated_at' => '2026-12-01T00:00:00+00:00', 'deleted_at' => null,
    ];

    public function fetchPage(IntegrationConfig $config, int $page, SyncSettings $settings): ErpPage
    {
        return ErpPage::fromResponse($page, $settings->pageSize, [
            'data' => [self::PRODUCT],
            'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $settings->pageSize, 'total' => 1],
        ], new ErpProductRules);
    }

    public function fetchChanges(IntegrationConfig $config, ?ErpCursor $after, int $page, SyncSettings $settings): ErpChangePage
    {
        return ErpChangePage::fromResponse($page, $after, ['data' => [], 'meta' => ['has_more' => false]], new ErpProductRules);
    }

    public function fetchProduct(IntegrationConfig $config, string $sku, SyncSettings $settings): ?array
    {
        return $sku === self::PRODUCT['sku'] ? self::PRODUCT : null;
    }
}
