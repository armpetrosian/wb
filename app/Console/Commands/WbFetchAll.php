<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\RawResponse;
use App\Services\WbApiClientFactory;
use App\Services\WbRecordMapper;
use Illuminate\Console\Command;

/**
 * Только выгрузка сырых данных в raw_responses (без нормализации).
 * Обработка — командой wb:process-raw.
 */
class WbFetchAll extends Command
{
    protected $signature = 'wb:fetch-all {--account_id=} {--dateFrom=} {--dateTo=}';

    protected $description = 'Fetch all WB API endpoints (sales, orders, stocks, incomes) into raw_responses';

    public function handle(WbApiClientFactory $factory): int
    {
        $accountId = $this->option('account_id');
        if (!$accountId) {
            $this->error('Не указан account_id. Используйте --account_id=ID');
            return self::FAILURE;
        }

        $account = Account::find($accountId);
        if (!$account) {
            $this->error("Аккаунт с ID {$accountId} не найден");
            return self::FAILURE;
        }

        if (!$account->activeToken) {
            $this->error("Аккаунт {$account->name} не имеет активного токена");
            return self::FAILURE;
        }

        $client = $factory->make($account);
        $dateFrom = $this->option('dateFrom') ?: now()->subMonth()->toDateString();
        $dateTo = $this->option('dateTo') ?: now()->toDateString();

        $hasErrors = false;
        foreach (WbRecordMapper::TYPES as $endpoint) {
            $this->info("Выгрузка {$endpoint}...");

            try {
                $params = $endpoint === 'stocks'
                    ? ['dateFrom' => now()->toDateString()]
                    : ['dateFrom' => $dateFrom, 'dateTo' => $dateTo];

                $items = $client->getPaginated($endpoint, $params);

                RawResponse::create([
                    'account_id' => $account->id,
                    'endpoint' => $endpoint,
                    'request_payload' => json_encode($params),
                    'response_body' => json_encode($items, JSON_UNESCAPED_UNICODE),
                    'http_status' => 200,
                    'processed' => false,
                    'fetched_at' => now(),
                ]);

                $this->line('  получено записей: ' . count($items));
            } catch (\Throwable $e) {
                $hasErrors = true;
                $this->error("Ошибка при выгрузке {$endpoint}: " . $e->getMessage());
            }
        }

        if ($hasErrors) {
            $this->warn('Выгрузка завершена с ошибками');
            return self::FAILURE;
        }

        $this->info('Все данные выгружены. Для обработки запустите: php artisan wb:process-raw --account_id=' . $account->id);
        return self::SUCCESS;
    }
}
