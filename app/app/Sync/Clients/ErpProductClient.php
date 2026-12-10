<?php

namespace App\Sync\Clients;

use App\Sync\Exceptions\ErpScanException;
use App\Sync\SyncSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

final class ErpProductClient
{
    /**
     * Fetch and validate one page. Timeouts, connection errors, 429 and 5xx are
     * retried (SyncSettings::pageAttempts) with exponential backoff; any
     * remaining failure throws ErpScanException.
     */
    public function fetchPage(string $baseUrl, int $page, SyncSettings $settings): ErpPage
    {
        try {
            $response = Http::baseUrl(rtrim($baseUrl, '/'))
                ->acceptJson()
                ->timeout($settings->httpTimeoutSeconds)
                ->connectTimeout($settings->connectTimeoutSeconds)
                ->retry(
                    $settings->pageAttempts,
                    fn (int $attempt) => $settings->pageRetryBaseMs * (2 ** ($attempt - 1)),
                    fn (Throwable $e) => $e instanceof ConnectionException
                        || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)),
                    throw: false,
                )
                ->get('products', ['page' => $page, 'per_page' => $settings->pageSize]);
        } catch (ConnectionException $e) {
            throw ErpScanException::page($page, 'request failed: '.$e->getMessage());
        }

        if (! $response->successful()) {
            throw ErpScanException::page($page, "HTTP {$response->status()}");
        }

        return ErpPage::fromResponse($page, $settings->pageSize, $response->json());
    }

    /** Fetch and validate one page of the change feed after $after (null = from the start). */
    public function fetchChanges(string $baseUrl, ?ErpCursor $after, int $page, SyncSettings $settings): ErpChangePage
    {
        $query = ['limit' => $settings->pageSize];
        if ($after !== null) {
            $query['updated_after'] = $after->updatedAt->toIso8601String();
            $query['after_id'] = $after->id;
        }
        $response = $this->get($baseUrl, 'products/changes', $query, $settings, $page);

        return ErpChangePage::fromResponse($page, $after, $response->json());
    }

    /**
     * Current state of one product, deleted ones included (deleted_at set).
     * Null when the ERP has never heard of it (404).
     *
     * @throws ErpScanException on transport errors or an invalid product
     */
    public function fetchProduct(string $baseUrl, string $sku, SyncSettings $settings): ?array
    {
        $response = $this->get($baseUrl, 'products/'.rawurlencode($sku), ['include_deleted' => 1], $settings, 1, allow404: true);
        if ($response->status() === 404) {
            return null;
        }

        $product = $response->json('data');
        if (($error = ErpPage::productError($product, allowDeleted: true)) !== null || $product['sku'] !== $sku) {
            throw ErpScanException::scan("product {$sku}: ".($error ?? 'response is for another SKU'));
        }

        return $product;
    }

    private function get(string $baseUrl, string $path, array $query, SyncSettings $settings, int $page, bool $allow404 = false): Response
    {
        try {
            $response = Http::baseUrl(rtrim($baseUrl, '/'))
                ->acceptJson()
                ->timeout($settings->httpTimeoutSeconds)
                ->connectTimeout($settings->connectTimeoutSeconds)
                ->retry(
                    $settings->pageAttempts,
                    fn (int $attempt) => $settings->pageRetryBaseMs * (2 ** ($attempt - 1)),
                    fn (Throwable $e) => $e instanceof ConnectionException
                        || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)),
                    throw: false,
                )
                ->get($path, $query);
        } catch (ConnectionException $e) {
            throw ErpScanException::page($page, 'request failed: '.$e->getMessage());
        }

        if (! $response->successful() && ! ($allow404 && $response->status() === 404)) {
            throw ErpScanException::page($page, "HTTP {$response->status()}");
        }

        return $response;
    }
}
