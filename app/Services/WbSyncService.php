<?php

namespace App\Services;

use App\Models\Account;
use App\Models\RawResponse;
use Illuminate\Support\Facades\Log;

class WbSyncService
{
    protected WbApiClient $client;
    protected Account $account;
    protected WbRecordMapper $mapper;

    public function __construct(WbApiClient $client, ?WbRecordMapper $mapper = null)
    {
        $account = $client->getAccount();
        if (!$account) {
            throw new \InvalidArgumentException('WbSyncService требует клиент, привязанный к аккаунту');
        }

        $this->client = $client;
        $this->account = $account;
        $this->mapper = $mapper ?? new WbRecordMapper();
    }

    /**
     * Выгружает данные одного типа, сохраняет сырой ответ и нормализованные записи.
     *
     * @param  array{dateFrom?: string, dateTo?: string}  $params
     * @return array{success: bool, processed: int, message: string}
     */
    public function sync(string $type, array $params = []): array
    {
        if (!in_array($type, WbRecordMapper::TYPES, true)) {
            throw new \InvalidArgumentException("Invalid sync type: {$type}");
        }

        $dateFrom = $params['dateFrom'] ?? now()->subDay()->toDateString();
        $dateTo = $params['dateTo'] ?? now()->toDateString();

        try {
            $items = match ($type) {
                'sales' => $this->client->getSales($dateFrom, $dateTo),
                'orders' => $this->client->getOrders($dateFrom, $dateTo),
                'stocks' => $this->client->getStocks(),
                'incomes' => $this->client->getIncomes($dateFrom, $dateTo),
            };

            $raw = RawResponse::create([
                'account_id' => $this->account->id,
                'endpoint' => $type,
                'request_payload' => json_encode(compact('dateFrom', 'dateTo')),
                'response_body' => json_encode($items, JSON_UNESCAPED_UNICODE),
                'http_status' => 200,
                'processed' => false,
                'fetched_at' => now(),
            ]);

            $processed = $this->mapper->save($type, $items, $this->account->id);

            $raw->update(['processed' => true]);
            $this->account->updateLastUpdateDate($type);

            $skipped = count($items) - $processed;

            return [
                'success' => true,
                'processed' => $processed,
                'message' => "Успешно синхронизировано {$processed} записей"
                    . ($skipped > 0 ? " (пропущено без идентификатора или дублей: {$skipped})" : ''),
            ];
        } catch (\Throwable $e) {
            Log::error("WB Sync failed for {$type}", [
                'account_id' => $this->account->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'processed' => 0,
                'message' => 'Ошибка синхронизации: ' . $e->getMessage(),
            ];
        }
    }
}
