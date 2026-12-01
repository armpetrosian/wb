<?php

namespace App\Services;

use App\Models\Income;
use App\Models\Order;
use App\Models\Sale;
use App\Models\Stock;
use Illuminate\Support\Carbon;

/**
 * Единая точка преобразования записей WB API в строки таблиц и их сохранения.
 *
 * Сохранение идемпотентно (upsert по уникальному ключу), поэтому повторная
 * синхронизация или повторная обработка raw_responses не создаёт дублей.
 */
class WbRecordMapper
{
    public const TYPES = ['sales', 'orders', 'stocks', 'incomes'];

    protected const MODELS = [
        'sales' => Sale::class,
        'orders' => Order::class,
        'stocks' => Stock::class,
        'incomes' => Income::class,
    ];

    protected const UNIQUE_BY = [
        'sales' => ['account_id', 'sale_id'],
        'orders' => ['account_id', 'order_id'],
        'stocks' => ['account_id', 'date', 'barcode', 'warehouse_name'],
        'incomes' => ['account_id', 'income_id', 'barcode', 'warehouse_name'],
    ];

    protected const UPSERT_CHUNK = 500;

    /**
     * Сохраняет записи указанного типа. Возвращает количество валидных записей.
     */
    public function save(string $type, array $items, int $accountId): int
    {
        $this->assertType($type);

        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $row = $this->map($type, $item, $accountId);
            if ($row === null) {
                continue;
            }

            // Убираем дубли внутри одной пачки: последняя версия записи побеждает
            $key = implode('|', array_map(fn ($col) => (string) $row[$col], self::UNIQUE_BY[$type]));
            $rows[$key] = $row;
        }

        $model = self::MODELS[$type];
        foreach (array_chunk(array_values($rows), self::UPSERT_CHUNK) as $chunk) {
            $model::query()->upsert($chunk, self::UNIQUE_BY[$type]);
        }

        return count($rows);
    }

    /**
     * Преобразует запись API в атрибуты таблицы. Возвращает null, если у записи нет идентификатора.
     */
    public function map(string $type, array $item, int $accountId): ?array
    {
        $this->assertType($type);

        return match ($type) {
            'sales' => $this->mapSale($item, $accountId),
            'orders' => $this->mapOrder($item, $accountId),
            'stocks' => $this->mapStock($item, $accountId),
            'incomes' => $this->mapIncome($item, $accountId),
        };
    }

    protected function mapSale(array $item, int $accountId): ?array
    {
        $saleId = $this->str($item, 'sale_id', 'saleID', 'saleId');
        if ($saleId === null) {
            return null;
        }

        return [
            'account_id' => $accountId,
            'sale_id' => $saleId,
            'g_number' => $this->str($item, 'g_number', 'gNumber'),
            'date' => $this->date($item, 'date') ?? now()->toDateString(),
            'last_change_date' => $this->date($item, 'last_change_date', 'lastChangeDate'),
            'nm_id' => $this->int($item, 'nm_id', 'nmId'),
            'barcode' => $this->str($item, 'barcode'),
            'warehouse_name' => $this->str($item, 'warehouse_name', 'warehouseName'),
            'amount' => $this->decimal($item, 'total_price', 'totalPrice'),
            'payload' => $this->json($item),
        ];
    }

    protected function mapOrder(array $item, int $accountId): ?array
    {
        $gNumber = $this->str($item, 'g_number', 'gNumber');
        $odid = $this->str($item, 'odid', 'srid');

        // g_number — номер заказа (может включать несколько позиций), odid — позиция заказа
        $orderId = match (true) {
            $gNumber !== null && $odid !== null => "{$gNumber}-{$odid}",
            default => $odid ?? $gNumber,
        };
        if ($orderId === null) {
            return null;
        }

        return [
            'account_id' => $accountId,
            'order_id' => $orderId,
            'g_number' => $gNumber,
            'odid' => $odid,
            'date' => $this->date($item, 'date') ?? now()->toDateString(),
            'last_change_date' => $this->date($item, 'last_change_date', 'lastChangeDate'),
            'nm_id' => $this->int($item, 'nm_id', 'nmId'),
            'barcode' => $this->str($item, 'barcode'),
            'warehouse_name' => $this->str($item, 'warehouse_name', 'warehouseName'),
            'total' => $this->decimal($item, 'total_price', 'totalPrice'),
            'is_cancel' => (bool) ($item['is_cancel'] ?? $item['isCancel'] ?? false),
            'payload' => $this->json($item),
        ];
    }

    protected function mapStock(array $item, int $accountId): ?array
    {
        $barcode = $this->str($item, 'barcode') ?? '';
        $warehouse = $this->str($item, 'warehouse_name', 'warehouseName') ?? '';
        $nmId = $this->int($item, 'nm_id', 'nmId');

        if ($barcode === '' && $nmId === null) {
            return null;
        }

        return [
            'account_id' => $accountId,
            'date' => $this->date($item, 'date') ?? now()->toDateString(),
            'barcode' => $barcode !== '' ? $barcode : (string) $nmId,
            'warehouse_name' => $warehouse,
            'nm_id' => $nmId,
            'supplier_article' => $this->str($item, 'supplier_article', 'supplierArticle'),
            'quantity' => $this->int($item, 'quantity') ?? 0,
            'quantity_full' => $this->int($item, 'quantity_full', 'quantityFull'),
            'in_way_to_client' => $this->int($item, 'in_way_to_client', 'inWayToClient'),
            'in_way_from_client' => $this->int($item, 'in_way_from_client', 'inWayFromClient'),
            'payload' => $this->json($item),
        ];
    }

    protected function mapIncome(array $item, int $accountId): ?array
    {
        $incomeId = $this->str($item, 'income_id', 'incomeId');
        if ($incomeId === null) {
            return null;
        }

        return [
            'account_id' => $accountId,
            'income_id' => $incomeId,
            'barcode' => $this->str($item, 'barcode') ?? '',
            'warehouse_name' => $this->str($item, 'warehouse_name', 'warehouseName') ?? '',
            'number' => $this->str($item, 'number'),
            'date' => $this->date($item, 'date') ?? now()->toDateString(),
            'last_change_date' => $this->date($item, 'last_change_date', 'lastChangeDate'),
            'date_close' => $this->date($item, 'date_close', 'dateClose'),
            'nm_id' => $this->int($item, 'nm_id', 'nmId'),
            'supplier_article' => $this->str($item, 'supplier_article', 'supplierArticle'),
            'quantity' => $this->int($item, 'quantity') ?? 0,
            'amount' => $this->decimal($item, 'total_price', 'totalPrice'),
            'payload' => $this->json($item),
        ];
    }

    protected function assertType(string $type): void
    {
        if (!isset(self::MODELS[$type])) {
            throw new \InvalidArgumentException("Неизвестный тип данных: {$type}");
        }
    }

    protected function first(array $item, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (isset($item[$key]) && $item[$key] !== '') {
                return $item[$key];
            }
        }

        return null;
    }

    protected function str(array $item, string ...$keys): ?string
    {
        $value = $this->first($item, ...$keys);

        return $value === null || is_array($value) ? null : (string) $value;
    }

    protected function int(array $item, string ...$keys): ?int
    {
        $value = $this->first($item, ...$keys);

        return is_numeric($value) ? (int) $value : null;
    }

    protected function decimal(array $item, string ...$keys): ?float
    {
        $value = $this->first($item, ...$keys);

        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    protected function date(array $item, string ...$keys): ?string
    {
        $value = $this->str($item, ...$keys);
        if ($value === null) {
            return null;
        }

        try {
            $date = Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }

        // В API встречается "0001-01-01" как «нет даты»
        return $date->year < 1970 ? null : $date->toDateString();
    }

    protected function json(array $item): string
    {
        return json_encode($item, JSON_UNESCAPED_UNICODE);
    }
}
