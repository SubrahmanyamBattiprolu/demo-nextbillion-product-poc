<?php

namespace App\Sync\Contracts;

use App\Models\IntegrationConfig;
use App\Sync\Erp\ErpChangePage;
use App\Sync\Erp\ErpCursor;
use App\Sync\Erp\ErpPage;
use App\Sync\Exceptions\ErpScanException;
use App\Sync\SyncSettings;

/**
 * Reads products from an ERP. Selected by config('product_sync.drivers.erp').
 *
 * Implementations translate the ERP's own format to the product array the sync
 * works with, whatever the ERP calls its fields:
 *   id (int, 1 or more), sku, name, price (decimal), stock_quantity (int),
 *   status (active|inactive|discontinued), updated_at and deleted_at (ISO-8601;
 *   deleted_at is null for a product that exists), and optionally description,
 *   currency, category, brand.
 * Build pages with ErpPage::fromResponse() and ErpChangePage::fromResponse(),
 * giving them ErpProductRules: they reject incomplete or malformed data.
 *
 * Every read failure, after any retries, is an ErpScanException.
 */
interface ErpProductSource
{
    /**
     * One page of the full catalog, without deleted products. Pages start at 1
     * and hold $settings->pageSize products.
     *
     * @throws ErpScanException
     */
    public function fetchPage(IntegrationConfig $config, int $page, SyncSettings $settings): ErpPage;

    /**
     * One page of changes after $after (null = from the start), deleted
     * products included, ordered by (updated_at, id).
     *
     * @param  int  $page  page number within this run, for error messages
     *
     * @throws ErpScanException
     */
    public function fetchChanges(IntegrationConfig $config, ?ErpCursor $after, int $page, SyncSettings $settings): ErpChangePage;

    /**
     * Current state of one product, deleted ones included. Null when the ERP
     * does not know the SKU.
     *
     * @return ?array<string, mixed>
     *
     * @throws ErpScanException
     */
    public function fetchProduct(IntegrationConfig $config, string $sku, SyncSettings $settings): ?array;
}
