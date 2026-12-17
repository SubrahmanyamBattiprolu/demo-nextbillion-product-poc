<?php

namespace Tests\Feature\Sync;

use App\Sync\Http\ApiRequest;
use App\Sync\Http\ApiRequestSender;
use App\Sync\SyncSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ApiRequestSenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        config(['product_sync.erp.page_attempts' => 3]);
    }

    public function test_it_sends_the_request_as_json(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        app(ApiRequestSender::class)->send(ApiRequest::put('http://api.test/v1/', 'products/A', ['price' => '5.00']), SyncSettings::for());

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
            && $r->url() === 'http://api.test/v1/products/A'
            && $r->isJson()
            && $r->data() === ['price' => '5.00']);
    }

    public function test_send_makes_one_attempt_and_returns_error_responses(): void
    {
        Http::fake(['*' => Http::response(status: 503)]);

        $response = app(ApiRequestSender::class)->send(ApiRequest::get('http://api.test', 'products'), SyncSettings::for());

        $this->assertSame(503, $response->status());
        Http::assertSentCount(1);
    }

    #[TestWith([503, 3])]
    #[TestWith([429, 3])]
    #[TestWith([404, 1])]
    public function test_only_temporary_errors_are_retried(int $status, int $attempts): void
    {
        Http::fake(['*' => Http::response(status: $status)]);

        $response = app(ApiRequestSender::class)->sendWithRetries(ApiRequest::get('http://api.test', 'products'), SyncSettings::for());

        $this->assertSame($status, $response->status());
        Http::assertSentCount($attempts);
    }

    public function test_a_lasting_connection_failure_is_thrown(): void
    {
        Http::fake(['*' => Http::failedConnection()]);

        $this->expectException(ConnectionException::class);
        app(ApiRequestSender::class)->sendWithRetries(ApiRequest::get('http://api.test', 'products'), SyncSettings::for());
    }
}
