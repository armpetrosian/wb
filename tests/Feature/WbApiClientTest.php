<?php

namespace Tests\Feature;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class WbApiClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_fetches_all_pages_using_meta_last_page(): void
    {
        $client = $this->makeWbClient($this->createAccount(), [
            $this->wbPage([['sale_id' => 'S1'], ['sale_id' => 'S2']], 1, 3),
            $this->wbPage([['sale_id' => 'S3']], 2, 3),
            $this->wbPage([['sale_id' => 'S4']], 3, 3),
        ]);

        $data = $client->getSales('2025-09-01', '2025-09-24');

        $this->assertSame(['S1', 'S2', 'S3', 'S4'], array_column($data, 'sale_id'));
        $this->assertCount(3, $this->requestHistory);
    }

    public function test_without_meta_it_stops_when_page_is_not_full(): void
    {
        $client = $this->makeWbClient($this->createAccount(), [
            new Response(200, [], json_encode(['data' => [['a' => 1], ['a' => 2]]])),
            new Response(200, [], json_encode(['data' => [['a' => 3]]])),
        ]);

        $data = $client->getPaginated('sales', [], 2);

        $this->assertCount(3, $data);
        $this->assertCount(2, $this->requestHistory);
    }

    public function test_it_sends_dates_token_and_paging_params(): void
    {
        $client = $this->makeWbClient($this->createAccount(token: 'secret-123'), [$this->wbPage([])]);

        $client->getOrders('2025-09-01', '2025-09-24');

        $request = $this->requestHistory[0]['request'];
        parse_str($request->getUri()->getQuery(), $query);

        $this->assertSame('/api/orders', $request->getUri()->getPath());
        $this->assertSame('2025-09-01', $query['dateFrom']);
        $this->assertSame('2025-09-24', $query['dateTo']);
        $this->assertSame('secret-123', $query['key']);
        $this->assertSame('1', $query['page']);
        $this->assertSame('500', $query['limit']);
    }

    public function test_stocks_are_always_requested_for_today_only(): void
    {
        $client = $this->makeWbClient($this->createAccount(), [$this->wbPage([])]);

        $client->getPaginated('stocks', ['dateFrom' => '2020-01-01', 'dateTo' => '2020-01-31']);

        parse_str($this->requestHistory[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame(now()->toDateString(), $query['dateFrom']);
        $this->assertArrayNotHasKey('dateTo', $query);
    }

    public function test_it_retries_on_429_and_5xx_then_succeeds(): void
    {
        $client = $this->makeWbClient($this->createAccount(), [
            new Response(429),
            new Response(503),
            $this->wbPage([['sale_id' => 'S1']]),
        ]);

        $data = $client->getSales('2025-09-01', '2025-09-24');

        $this->assertCount(1, $data);
        $this->assertCount(3, $this->requestHistory);
        $this->assertCount(2, $client->pauses);
        // Экспоненциальная задержка: 1-2 сек, затем 2-3 сек
        $this->assertGreaterThanOrEqual(1, $client->pauses[0]);
        $this->assertGreaterThan($client->pauses[0], $client->pauses[1]);
    }

    public function test_it_respects_retry_after_header(): void
    {
        $client = $this->makeWbClient($this->createAccount(), [
            new Response(429, ['Retry-After' => '7']),
            $this->wbPage([]),
        ]);

        $client->getSales('2025-09-01', '2025-09-24');

        $this->assertSame([7], $client->pauses);
    }

    public function test_it_retries_network_errors(): void
    {
        $client = $this->makeWbClient($this->createAccount(), [
            new ConnectException('Connection refused', new Request('GET', 'api/sales')),
            $this->wbPage([['sale_id' => 'S1']]),
        ]);

        $this->assertCount(1, $client->getSales('2025-09-01', '2025-09-24'));
        $this->assertCount(2, $this->requestHistory);
    }

    public function test_it_throws_after_all_attempts_instead_of_returning_partial_data(): void
    {
        config(['services.wildberries.max_attempts' => 3]);

        $client = $this->makeWbClient($this->createAccount(), [
            $this->wbPage([['sale_id' => 'S1']], 1, 2),
            new Response(429),
            new Response(429),
            new Response(429),
        ]);

        try {
            $client->getSales('2025-09-01', '2025-09-24');
            $this->fail('Ожидалось исключение');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('исчерпаны все попытки (3)', $e->getMessage());
        }

        $this->assertCount(4, $this->requestHistory);
    }

    public function test_it_does_not_retry_client_errors(): void
    {
        $client = $this->makeWbClient($this->createAccount(), [
            new Response(401, [], json_encode(['message' => 'Unauthorized'])),
            $this->wbPage([]),
        ]);

        try {
            $client->getSales('2025-09-01', '2025-09-24');
            $this->fail('Ожидалось исключение');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Ошибка API 401', $e->getMessage());
            $this->assertStringContainsString('Unauthorized', $e->getMessage());
        }

        $this->assertCount(1, $this->requestHistory);
        $this->assertSame([], $client->pauses);
    }

    public function test_token_is_not_written_to_logs(): void
    {
        Log::spy();

        $client = $this->makeWbClient($this->createAccount(token: 'super-secret-token'), [
            new ConnectException('Failed to connect: http://wb.test/api/sales?key=super-secret-token', new Request('GET', 'api/sales')),
            $this->wbPage([]),
        ]);

        $client->getSales('2025-09-01', '2025-09-24');

        Log::shouldHaveReceived('log')->withArgs(function ($level, $message, $context = []) {
            $this->assertStringNotContainsString('super-secret-token', $message . json_encode($context));

            return true;
        });
    }
}
