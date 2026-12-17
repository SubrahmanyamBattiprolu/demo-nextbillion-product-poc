<?php

namespace App\Sync\Erp;

use App\Models\IntegrationConfig;
use App\Sync\Contracts\ErpProductSource;
use App\Sync\SyncSettings;

/** Reads products from the mock ERP API. */
final class ErpProductClient implements ErpProductSource
{
    public function __construct(
        private readonly ErpResourceReader $reader,
        private readonly ErpProductRules $rules,
    ) {}

    public function fetchPage(IntegrationConfig $config, int $page, SyncSettings $settings): ErpPage
    {
        return $this->reader->page($config, ErpResource::Products, $this->rules, $page, $settings);
    }

    public function fetchChanges(IntegrationConfig $config, ?ErpCursor $after, int $page, SyncSettings $settings): ErpChangePage
    {
        return $this->reader->changes($config, ErpResource::Products, $this->rules, $after, $page, $settings);
    }

    public function fetchProduct(IntegrationConfig $config, string $sku, SyncSettings $settings): ?array
    {
        return $this->reader->find($config, ErpResource::Products, $this->rules, $sku, $settings);
    }
}
