<?php

namespace Tests\Unit;

use App\Services\WbRecordMapper;
use Tests\TestCase;

class WbRecordMapperTest extends TestCase
{
    private WbRecordMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = new WbRecordMapper();
    }

    public function test_it_supports_camel_case_fields(): void
    {
        $row = $this->mapper->map('sales', [
            'saleID' => 'S1',
            'date' => '2025-09-24T12:30:00',
            'totalPrice' => 100.555,
            'nmId' => '42',
        ], 1);

        $this->assertSame('S1', $row['sale_id']);
        $this->assertSame('2025-09-24', $row['date']);
        $this->assertSame(100.56, $row['amount']);
        $this->assertSame(42, $row['nm_id']);
    }

    public function test_empty_wb_dates_become_null(): void
    {
        $row = $this->mapper->map('incomes', [
            'income_id' => 1,
            'date' => '2025-09-20',
            'date_close' => '0001-01-01',
        ], 1);

        $this->assertNull($row['date_close']);
    }

    public function test_order_id_is_built_from_g_number_and_odid(): void
    {
        $this->assertSame('G1-5', $this->mapper->map('orders', ['g_number' => 'G1', 'odid' => 5], 1)['order_id']);
        $this->assertSame('G1', $this->mapper->map('orders', ['g_number' => 'G1'], 1)['order_id']);
        $this->assertNull($this->mapper->map('orders', ['date' => '2025-09-24'], 1));
    }

    public function test_records_without_identifier_are_skipped(): void
    {
        $this->assertNull($this->mapper->map('sales', ['date' => '2025-09-24'], 1));
        $this->assertNull($this->mapper->map('incomes', ['date' => '2025-09-24'], 1));
        $this->assertNull($this->mapper->map('stocks', ['quantity' => 1], 1));
    }

    public function test_unknown_type_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->mapper->map('foo', [], 1);
    }
}
