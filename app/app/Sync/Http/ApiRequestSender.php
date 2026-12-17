<?php

namespace App\Sync\Http;

use App\Sync\SyncSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Sends API requests with the sync's timeouts. Error statuses are returned as
 * responses, for the caller to interpret.
 */
final class ApiRequestSender
{
    public function __construct(private readonly Factory $http) {}

    /**
     * Make one attempt.
     *
     * @throws ConnectionException
     */
    public function send(ApiRequest $request, SyncSettings $settings): Response
    {
        return $this->dispatch($this->pending($request, $settings), $request);
    }

    /**
     * Retry timeouts, connection errors, 429 and 5xx (SyncSettings::pageAttempts)
     * with exponential backoff. Only for requests that are safe to repeat.
     *
     * @throws ConnectionException when the last attempt could not connect
     */
    public function sendWithRetries(ApiRequest $request, SyncSettings $settings): Response
    {
        $pending = $this->pending($request, $settings)->retry(
            $settings->pageAttempts,
            fn (int $attempt) => $settings->pageRetryBaseMs * (2 ** ($attempt - 1)),
            fn (Throwable $e) => $e instanceof ConnectionException
                || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)),
            throw: false,
        );

        return $this->dispatch($pending, $request);
    }

    private function pending(ApiRequest $request, SyncSettings $settings): PendingRequest
    {
        return $this->http->baseUrl(rtrim($request->baseUrl, '/'))
            ->acceptJson()
            ->asJson()
            ->timeout($settings->httpTimeoutSeconds)
            ->connectTimeout($settings->connectTimeoutSeconds);
    }

    private function dispatch(PendingRequest $pending, ApiRequest $request): Response
    {
        return $pending->{$request->method}($request->path, $request->data);
    }
}
