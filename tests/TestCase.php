<?php

namespace Tests;

use App\Models\Account;
use App\Models\ApiService;
use App\Models\Company;
use App\Models\Token;
use App\Models\TokenType;
use App\Services\WbApiClient;
use App\Services\WbApiClientFactory;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** История запросов последнего клиента, созданного makeWbClient() */
    protected array $requestHistory = [];

    protected function createAccount(bool $withToken = true, string $token = 'test-token'): Account
    {
        $company = Company::create(['name' => 'Test Company']);
        $service = ApiService::create([
            'name' => 'WB',
            'slug' => 'wb-' . uniqid(),
            'base_url' => 'http://wb.test',
            'is_active' => true,
        ]);
        $account = Account::create([
            'company_id' => $company->id,
            'api_service_id' => $service->id,
            'name' => 'Test Account',
            'is_active' => true,
        ]);

        if ($withToken) {
            $type = TokenType::firstOrCreate(['slug' => 'wb_api_token'], ['name' => 'WB API Token']);
            Token::create([
                'account_id' => $account->id,
                'token_type_id' => $type->id,
                'name' => 'test',
                'token_value' => $token,
                'is_active' => true,
            ]);
        }

        return $account->fresh();
    }

    /**
     * Клиент WB API с подменённым HTTP-слоем. Задержки между повторами не выполняются,
     * а записываются в $client->pauses.
     *
     * @param  array<int, Response|\Throwable>  $responses
     */
    protected function makeWbClient(Account $account, array $responses): WbApiClient
    {
        $this->requestHistory = [];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requestHistory));

        $http = new Client(['handler' => $stack, 'base_uri' => 'http://wb.test/', 'http_errors' => false]);

        return new class($account, null, $http) extends WbApiClient {
            public array $pauses = [];

            protected function pause(int $seconds): void
            {
                $this->pauses[] = $seconds;
            }
        };
    }

    /** Подменяет фабрику клиентов, чтобы artisan-команды использовали мок вместо реального API */
    protected function fakeWbApi(array $responses): void
    {
        $make = fn (Account $account) => $this->makeWbClient($account, $responses);

        $this->app->instance(WbApiClientFactory::class, new class($make) extends WbApiClientFactory {
            public function __construct(private \Closure $make)
            {
            }

            public function make(Account $account): WbApiClient
            {
                return ($this->make)($account);
            }
        });
    }

    protected function wbPage(array $data, int $page = 1, int $lastPage = 1): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'data' => $data,
            'meta' => ['current_page' => $page, 'last_page' => $lastPage],
        ]));
    }

    protected function saleItem(array $overrides = []): array
    {
        return array_merge([
            'g_number' => '1234567890',
            'date' => '2025-09-24',
            'last_change_date' => '2025-09-25',
            'supplier_article' => 'ART-1',
            'tech_size' => '0',
            'barcode' => '2000000000011',
            'total_price' => '1500.50',
            'warehouse_name' => 'Коледино',
            'income_id' => 111,
            'sale_id' => 'S100',
            'odid' => '9001',
            'nm_id' => 555,
        ], $overrides);
    }

    protected function orderItem(array $overrides = []): array
    {
        return array_merge([
            'g_number' => '1234567890',
            'date' => '2025-09-24T10:15:00',
            'last_change_date' => '2025-09-24',
            'barcode' => '2000000000011',
            'total_price' => '999',
            'warehouse_name' => 'Коледино',
            'odid' => '9001',
            'nm_id' => 555,
            'is_cancel' => false,
        ], $overrides);
    }

    protected function stockItem(array $overrides = []): array
    {
        return array_merge([
            'date' => now()->toDateString(),
            'supplier_article' => 'ART-1',
            'barcode' => '2000000000011',
            'quantity' => 10,
            'quantity_full' => 12,
            'warehouse_name' => 'Коледино',
            'in_way_to_client' => 1,
            'in_way_from_client' => 1,
            'nm_id' => 555,
        ], $overrides);
    }

    protected function incomeItem(array $overrides = []): array
    {
        return array_merge([
            'income_id' => 777,
            'number' => '',
            'date' => '2025-09-20',
            'last_change_date' => '2025-09-21',
            'supplier_article' => 'ART-1',
            'barcode' => '2000000000011',
            'quantity' => 50,
            'total_price' => '0',
            'date_close' => '2025-09-22',
            'warehouse_name' => 'Коледино',
            'nm_id' => 555,
        ], $overrides);
    }
}
