<?php

namespace Tests\Feature;

use App\Models\DataUpdate;
use App\Models\Income;
use App\Models\Order;
use App\Models\RawResponse;
use App\Models\Sale;
use App\Models\Stock;
use App\Services\WbSyncService;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WbSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_are_saved_with_mapped_columns(): void
    {
        $account = $this->createAccount();
        $service = new WbSyncService($this->makeWbClient($account, [
            $this->wbPage([$this->saleItem(), $this->saleItem(['sale_id' => 'S200', 'total_price' => 10])]),
        ]));

        $result = $service->sync('sales', ['dateFrom' => '2025-09-01', 'dateTo' => '2025-09-24']);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(2, $result['processed']);

        $sale = Sale::where('sale_id', 'S100')->firstOrFail();
        $this->assertSame($account->id, $sale->account_id);
        $this->assertSame('1500.50', $sale->amount);
        $this->assertSame('2025-09-24', $sale->date->toDateString());
        $this->assertSame(555, $sale->nm_id);
        $this->assertSame('Коледино', $sale->warehouse_name);
        $this->assertSame('ART-1', $sale->payload['supplier_article']);
    }

    public function test_resync_updates_records_instead_of_duplicating(): void
    {
        $account = $this->createAccount();

        (new WbSyncService($this->makeWbClient($account, [$this->wbPage([$this->saleItem()])])))
            ->sync('sales');
        (new WbSyncService($this->makeWbClient($account, [$this->wbPage([$this->saleItem(['total_price' => 2000])])])))
            ->sync('sales');

        $this->assertSame(1, Sale::count());
        $this->assertSame('2000.00', Sale::first()->amount);
    }

    public function test_orders_are_saved(): void
    {
        $account = $this->createAccount();
        $service = new WbSyncService($this->makeWbClient($account, [
            $this->wbPage([
                $this->orderItem(),
                $this->orderItem(['odid' => '9002', 'is_cancel' => true]),
            ]),
        ]));

        $result = $service->sync('orders');

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(2, Order::count());

        $order = Order::where('odid', '9002')->firstOrFail();
        $this->assertSame('1234567890-9002', $order->order_id);
        $this->assertTrue($order->is_cancel);
        $this->assertSame('999.00', $order->total);
        $this->assertSame('2025-09-24', $order->date->toDateString());
    }

    public function test_stocks_keep_separate_rows_per_warehouse_and_barcode(): void
    {
        $account = $this->createAccount();
        $service = new WbSyncService($this->makeWbClient($account, [
            $this->wbPage([
                $this->stockItem(),
                $this->stockItem(['warehouse_name' => 'Подольск', 'quantity' => 3]),
                $this->stockItem(['barcode' => '2000000000028', 'quantity' => 7]),
            ]),
        ]));

        $result = $service->sync('stocks');

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(3, Stock::count());
        $this->assertSame(20, (int) Stock::sum('quantity'));
        $this->assertSame(3, Stock::where('warehouse_name', 'Подольск')->value('quantity'));
    }

    public function test_incomes_keep_separate_rows_per_position(): void
    {
        $account = $this->createAccount();
        $service = new WbSyncService($this->makeWbClient($account, [
            $this->wbPage([
                $this->incomeItem(),
                $this->incomeItem(['barcode' => '2000000000028', 'quantity' => 5]),
            ]),
        ]));

        $result = $service->sync('incomes');

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(2, Income::where('income_id', '777')->count());
        $this->assertSame('2025-09-22', Income::first()->date_close->toDateString());
    }

    public function test_items_without_identifier_are_skipped(): void
    {
        $account = $this->createAccount();
        $service = new WbSyncService($this->makeWbClient($account, [
            $this->wbPage([$this->saleItem(), $this->saleItem(['sale_id' => null])]),
        ]));

        $result = $service->sync('sales');

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['processed']);
        $this->assertSame(1, Sale::count());
    }

    public function test_successful_sync_stores_raw_response_and_update_date(): void
    {
        $account = $this->createAccount();
        $service = new WbSyncService($this->makeWbClient($account, [$this->wbPage([$this->saleItem()])]));

        $service->sync('sales');

        $raw = RawResponse::firstOrFail();
        $this->assertSame('sales', $raw->endpoint);
        $this->assertTrue($raw->processed);
        $this->assertCount(1, json_decode($raw->response_body, true));

        $this->assertNotNull(DataUpdate::where('account_id', $account->id)->where('data_type', 'sales')->first());
    }

    public function test_api_failure_is_reported_and_nothing_is_saved(): void
    {
        config(['services.wildberries.max_attempts' => 2]);

        $account = $this->createAccount();
        $service = new WbSyncService($this->makeWbClient($account, [new Response(500), new Response(500)]));

        $result = $service->sync('sales');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('исчерпаны все попытки', $result['message']);
        $this->assertSame(0, Sale::count());
        $this->assertSame(0, RawResponse::count());
        $this->assertSame(0, DataUpdate::count());
    }

    public function test_unknown_type_is_rejected(): void
    {
        $service = new WbSyncService($this->makeWbClient($this->createAccount(), []));

        $this->expectException(\InvalidArgumentException::class);
        $service->sync('unknown');
    }

    public function test_data_of_different_accounts_does_not_collide(): void
    {
        $first = $this->createAccount();
        $second = $this->createAccount();

        (new WbSyncService($this->makeWbClient($first, [$this->wbPage([$this->saleItem()])])))->sync('sales');
        (new WbSyncService($this->makeWbClient($second, [$this->wbPage([$this->saleItem()])])))->sync('sales');

        $this->assertSame(1, Sale::where('account_id', $first->id)->count());
        $this->assertSame(1, Sale::where('account_id', $second->id)->count());
    }
}
