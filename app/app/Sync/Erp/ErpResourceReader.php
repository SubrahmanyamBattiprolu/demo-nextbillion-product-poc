<?php

namespace App\Sync\Erp;

use App\Models\IntegrationConfig;
use App\Sync\Exceptions\ErpScanException;
use App\Sync\SyncSettings;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Reads any ERP resource and turns the responses into validated records. Every
 * failure is an ErpScanException.
 */
final class ErpResourceReader
{
    public function __construct(private readonly ErpApi $api) {}

    /** @throws ErpScanException */
    public function page(IntegrationConfig $config, ErpResource $resource, ErpRecordRules $rules, int $page, SyncSettings $settings): ErpPage
    {
        $response = $this->read($page, fn () => $this->api->list($config, $resource, $page, $settings));

        return ErpPage::fromResponse($page, $settings->pageSize, $response->json(), $rules);
    }

    /** @throws ErpScanException */
    public function changes(IntegrationConfig $config, ErpResource $resource, ErpRecordRules $rules, ?ErpCursor $after, int $page, SyncSettings $settings): ErpChangePage
    {
        $response = $this->read($page, fn () => $this->api->changes($config, $resource, $after, $settings));

        return ErpChangePage::fromResponse($page, $after, $response->json(), $rules);
    }

    /**
     * One record, deleted ones included. Null when the ERP does not know the key.
     *
     * @return ?array<string, mixed>
     *
     * @throws ErpScanException
     */
    public function find(IntegrationConfig $config, ErpResource $resource, ErpRecordRules $rules, string $key, SyncSettings $settings): ?array
    {
        $response = $this->read(1, fn () => $this->api->find($config, $resource, $key, $settings, ['include_deleted' => 1]), allow404: true);
        if ($response->status() === 404) {
            return null;
        }

        $record = $response->json('data');
        $error = $rules->error($record, allowDeleted: true);
        if ($error === null && $record[$rules->keyField()] !== $key) {
            $error = 'response is for another '.strtoupper($rules->keyField());
        }
        if ($error !== null) {
            throw ErpScanException::scan("{$rules->name()} {$key}: {$error}");
        }

        return $record;
    }

    /**
     * @param  Closure(): Response  $request
     *
     * @throws ErpScanException when the request failed
     */
    private function read(int $page, Closure $request, bool $allow404 = false): Response
    {
        try {
            $response = $request();
        } catch (ConnectionException $e) {
            throw ErpScanException::page($page, 'request failed: '.$e->getMessage());
        }

        if (! $response->successful() && ! ($allow404 && $response->status() === 404)) {
            throw ErpScanException::page($page, "HTTP {$response->status()}");
        }

        return $response;
    }
}
