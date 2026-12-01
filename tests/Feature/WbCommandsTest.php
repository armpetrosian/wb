<?php

namespace Tests\Feature;

use App\Models\Income;
use App\Models\Order;
use App\Models\RawResponse;
use App\Models\Sale;
use App\Models\Stock;
use App\Models\Token;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WbCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_migrations_create_all_tables_with_account_id(): void
    {
        foreach (['sales', 'orders', 'stocks', 'incomes', 'raw_responses'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Нет таблицы {$table}");
            $this->assertTrue(Schema::hasColumn($table, 'account_id'), "Нет account_id в {$table}");
            $this->assertTrue(Schema::hasColumn($table, 'payload') || $table === 'raw_responses');
        }

        $this->assertTrue(Schema::hasColumn('raw_responses', 'processed'));
    }

    public function test_update_daily_is_scheduled_twice_a_day_in_moscow_time(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command, 'wb:update-daily'));

        $this->assertCount(1, $events);
        $this->assertSame('0 1,13 * * *', $events->first()->expression);
        $this->assertSame('Europe/Moscow', $events->first()->timezone);
    }

    public function test_update_daily_syncs_all_data_types(): void
    {
        $account = $this->createAccount();
        $this->fakeWbApi([
            $this->wbPage([$this->saleItem()]),
            $this->wbPage([$this->orderItem()]),
            $this->wbPage([$this->stockItem()]),
            $this->wbPage([$this->incomeItem()]),
        ]);

        $this->artisan('wb:update-daily', ['--account_id' => $account->id])
            ->assertSuccessful();

        $this->assertSame(1, Sale::count());
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Stock::count());
        $this->assertSame(1, Income::count());
    }

    public function test_sync_all_types_for_account(): void
    {
        $account = $this->createAccount();
        $this->fakeWbApi([
            $this->wbPage([$this->saleItem()]),
            $this->wbPage([$this->orderItem()]),
            $this->wbPage([$this->stockItem()]),
            $this->wbPage([$this->incomeItem()]),
        ]);

        $this->artisan('wb:sync-all', [
            'type' => 'all',
            '--account_id' => $account->id,
            '--dateFrom' => '2025-09-24',
            '--dateTo' => '2025-09-24',
        ])->assertSuccessful();

        $this->assertSame(1, Stock::count());
        $this->assertSame(4, RawResponse::where('processed', true)->count());
    }

    public function test_sync_fails_with_non_zero_exit_code_on_api_error(): void
    {
        config(['services.wildberries.max_attempts' => 1]);
        $account = $this->createAccount();
        $this->fakeWbApi([new Response(500)]);

        $this->artisan('wb:sync', ['type' => 'sales', '--account_id' => $account->id])
            ->assertFailed();
    }

    public function test_sync_rejects_invalid_input(): void
    {
        $account = $this->createAccount();

        $this->artisan('wb:sync', ['type' => 'foo'])->assertFailed();
        $this->artisan('wb:sync', ['type' => 'sales', '--account_id' => 999])->assertFailed();
        $this->artisan('wb:sync', [
            'type' => 'sales',
            '--account_id' => $account->id,
            '--dateFrom' => '2025-09-25',
            '--dateTo' => '2025-09-24',
        ])->assertFailed();
    }

    public function test_sync_fails_for_account_without_token(): void
    {
        $account = $this->createAccount(withToken: false);

        $this->artisan('wb:sync', ['type' => 'sales', '--account_id' => $account->id])
            ->expectsOutputToContain('не имеет активного токена')
            ->assertFailed();
    }

    public function test_fetch_sales_runs_incrementally_from_last_sale_date(): void
    {
        $account = $this->createAccount();
        $this->fakeWbApi([$this->wbPage([$this->saleItem()])]);
        $this->artisan('wb:fetch-sales', ['--account_id' => $account->id])->assertSuccessful();

        // Повторный запуск без --dateFrom: раньше падал с "Call to a member function format() on string"
        $this->fakeWbApi([$this->wbPage([$this->saleItem()])]);
        $this->artisan('wb:fetch-sales', ['--account_id' => $account->id])
            ->expectsOutputToContain('за период с 2025-09-24')
            ->assertSuccessful();

        $this->assertSame(1, Sale::count());
    }

    public function test_fetch_all_then_process_raw(): void
    {
        $account = $this->createAccount();
        $this->fakeWbApi([
            $this->wbPage([$this->saleItem()]),
            $this->wbPage([$this->orderItem()]),
            $this->wbPage([$this->stockItem()]),
            $this->wbPage([$this->incomeItem()]),
        ]);

        $this->artisan('wb:fetch-all', ['--account_id' => $account->id])->assertSuccessful();
        $this->assertSame(4, RawResponse::where('processed', false)->count());
        $this->assertSame(0, Sale::count());

        $this->artisan('wb:process-raw', ['--account_id' => $account->id, '--fresh' => true])->assertSuccessful();
        // Повторная обработка не должна создавать дубли
        $this->artisan('wb:process-raw', ['--account_id' => $account->id])->assertSuccessful();

        $this->assertSame(1, Sale::count());
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Stock::count());
        $this->assertSame(1, Income::count());
        $this->assertSame(4, RawResponse::where('processed', true)->count());
    }

    public function test_process_raw_supports_single_item_rows_and_includes_date_to_day(): void
    {
        $account = $this->createAccount();
        RawResponse::create([
            'account_id' => $account->id,
            'endpoint' => 'sales',
            'response_body' => json_encode($this->saleItem()),
            'fetched_at' => now()->setTime(18, 0),
        ]);

        $this->artisan('wb:process-raw', [
            '--account_id' => $account->id,
            '--dateFrom' => now()->toDateString(),
            '--dateTo' => now()->toDateString(),
        ])->assertSuccessful();

        $this->assertSame(1, Sale::count());
    }

    public function test_token_create_keeps_single_active_token(): void
    {
        $account = $this->createAccount();

        $this->artisan('token:create', [
            'account_id' => $account->id,
            'name' => 'Новый',
            'token_value' => 'new-token',
            '--active' => true,
        ])->assertSuccessful();

        $this->assertSame(1, Token::where('account_id', $account->id)->where('is_active', true)->count());
        $this->assertSame('new-token', $account->fresh()->activeToken->token_value);
    }
}
