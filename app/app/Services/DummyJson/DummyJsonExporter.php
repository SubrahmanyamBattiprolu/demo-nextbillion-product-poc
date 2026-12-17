<?php

namespace App\Services\DummyJson;

use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Http\Client\RequestException;

/**
 * Downloads a whole paged dummyjson.com collection (products, carts, …) and
 * saves it as one JSON array in "{resource}.json" on the configured disk.
 *
 * Settings come from config('services.dummyjson'); the instance is built in
 * AppServiceProvider. The file is replaced only after every page was read, so
 * a failed download leaves the previous export in place.
 */
final class DummyJsonExporter
{
    public function __construct(
        private readonly DummyJsonApi $api,
        private readonly FilesystemFactory $filesystem,
        private readonly string $disk,
    ) {}

    /**
     * @param  string  $resource  collection name; also the key of the item list in each page
     *
     * @throws RequestException when dummyjson answers with an error status
     * @throws DummyJsonExportException when a page has no item list, or the file cannot be written
     */
    public function export(string $resource): ExportResult
    {
        $path = "{$resource}.json";
        $buffer = fopen('php://temp', 'w+b');
        $count = 0;

        try {
            fwrite($buffer, '[');
            foreach ($this->api->items($resource) as $item) {
                fwrite($buffer, ($count++ === 0 ? '' : ',').json_encode($item, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            }
            fwrite($buffer, ']');
            rewind($buffer);

            if (! $this->filesystem->disk($this->disk)->writeStream($path, $buffer)) {
                throw DummyJsonExportException::notWritten($path, $this->disk);
            }
        } finally {
            if (is_resource($buffer)) {
                fclose($buffer);
            }
        }

        return new ExportResult($resource, $count, $this->disk, $path);
    }
}
