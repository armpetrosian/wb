<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Repositories\SaleRepository;
use App\Services\WbApiClientFactory;
use App\Services\WbRecordMapper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class WbFetchSales extends Command
{
    protected $signature = 'wb:fetch-sales
                            {--account_id= : ID аккаунта}
                            {--dateFrom= : Начальная дата (YYYY-MM-DD). По умолчанию — дата последней продажи в БД или 7 дней назад}
                            {--dateTo= : Конечная дата (YYYY-MM-DD)}';

    protected $description = 'Получение продаж с Wildberries API';

    public function handle(SaleRepository $saleRepository, WbApiClientFactory $factory, WbRecordMapper $mapper): int
    {
        $accountId = $this->option('account_id');
        if (!$accountId) {
            $this->error('Не указан account_id');
            return self::FAILURE;
        }

        $account = Account::find($accountId);
        if (!$account) {
            $this->error("Аккаунт с ID {$accountId} не найден");
            return self::FAILURE;
        }

        if (!$account->activeToken) {
            $this->error("Аккаунт {$account->name} не имеет активного токена");
            $this->line("Создайте токен: php artisan token:create {$account->id} \"Название\" ВАШ_ТОКЕН --token_type=wb_api_token --active");
            return self::FAILURE;
        }

        try {
            $lastUpdate = $saleRepository->getLastUpdateDate($account->id);
            $dateFrom = $this->option('dateFrom')
                ?: ($lastUpdate?->toDateString() ?? now()->subDays(7)->toDateString());
            $dateTo = $this->option('dateTo') ?: now()->toDateString();

            $this->info("Получение продаж для аккаунта {$account->name} за период с {$dateFrom} по {$dateTo}");

            $sales = $factory->make($account)->getSales($dateFrom, $dateTo);
            if (empty($sales)) {
                $this->info('Нет новых данных для загрузки');
                return self::SUCCESS;
            }

            $saved = $mapper->save('sales', $sales, $account->id);
            $account->updateLastUpdateDate('sales');

            $this->info('Получено ' . count($sales) . " записей, сохранено {$saved}");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('Ошибка при получении продаж', [
                'error' => $e->getMessage(),
                'account_id' => $account->id,
            ]);
            $this->error('Произошла ошибка: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
