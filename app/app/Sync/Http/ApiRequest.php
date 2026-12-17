<?php

namespace App\Sync\Http;

/** One JSON API request, not sent yet. */
final readonly class ApiRequest
{
    /** @param  array<string, mixed>  $data  query parameters of a GET, otherwise the JSON body */
    private function __construct(
        public string $method,
        public string $baseUrl,
        public string $path,
        public array $data,
    ) {}

    /** @param  array<string, mixed>  $query */
    public static function get(string $baseUrl, string $path, array $query = []): self
    {
        return new self('get', $baseUrl, $path, $query);
    }

    /** @param  array<string, mixed>  $body */
    public static function post(string $baseUrl, string $path, array $body): self
    {
        return new self('post', $baseUrl, $path, $body);
    }

    /** @param  array<string, mixed>  $body */
    public static function put(string $baseUrl, string $path, array $body): self
    {
        return new self('put', $baseUrl, $path, $body);
    }
}
