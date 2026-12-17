<?php

namespace App\Services\DummyJson;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\RequestException;
use Throwable;

/** Reads collections from dummyjson.com. Settings come from config('services.dummyjson'). */
final class DummyJsonApi
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly string $baseUrl,
        private readonly int $pageSize,
    ) {}

    /**
     * Every item of a collection, read page by page.
     *
     * @param  string  $resource  collection name; also the key of the item list in each page
     * @return iterable<int, array<string, mixed>>
     *
     * @throws RequestException when dummyjson answers with an error status
     * @throws ConnectionException when dummyjson cannot be reached
     * @throws DummyJsonExportException when a page has no item list
     */
    public function items(string $resource): iterable
    {
        $skip = 0;

        do {
            $page = $this->page($resource, $skip);

            $items = $page[$resource] ?? null;
            if (! is_array($items)) {
                throw DummyJsonExportException::missingList($resource);
            }

            yield from $items;

            $skip += count($items);
        } while ($items !== [] && $skip < (int) ($page['total'] ?? 0));
    }

    private function page(string $resource, int $skip): mixed
    {
        return $this->http->baseUrl($this->baseUrl)
            ->acceptJson()
            ->timeout(15)
            ->retry(3, 500, fn (Throwable $e) => ! $e instanceof RequestException || $e->response->serverError(), throw: false)
            ->get($resource, ['limit' => $this->pageSize, 'skip' => $skip])
            ->throw()
            ->json();
    }
}
