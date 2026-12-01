<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Services\WbApiClientFactory;
use App\Services\WbRecordMapper;
use App\Services\WbSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class WbSync extends Command
{
    protected $signature = 'wb:sync
        {type : Тип данных для синхронизации (sales, orders, stocks, incomes, all)}
        {--account_id= : ID конкретного аккаунта (по умолчанию — все активные)}
        {--all-accounts : Синхронизировать все активные аккаунты}
        {--dateFrom= : Начальная дата в формате YYYY-MM-DD (по умолчанию вчера)}
        {--dateTo= : Конечная дата в формате YYYY-MM-DD (по умолчанию сегодня)}';

    protected $description = 'Синхронизация данных с API Wildberries для аккаунтов';

    public function handle(WbApiClientFactory $factory, WbRecordMapper $mapper): int
    {
        $type = $this->argument('type');
        $validTypes = [...WbRecordMapper::TYPES, 'all'];

        if (!in_array($type, $validTypes, true)) {
            $this->error('Неверный тип данных. Допустимые значения: ' . implode(', ', $validTypes));
            return self::FAILURE;
        }

        try {
            $dateFrom = $this->option('dateFrom') ? Carbon::parse($this->option('dateFrom')) : now()->subDay();
            $dateTo = $this->option('dateTo') ? Carbon::parse($this->option('dateTo')) : now();
        } catch (\Throwable) {
            $this->error('Неверный формат даты. Используйте YYYY-MM-DD');
            return self::FAILURE;
        }

        if ($dateFrom->gt($dateTo)) {
            $this->error('dateFrom не может быть позже dateTo');
            return self::FAILURE;
        }

        $accountId = $this->option('account_id');
        if ($accountId && !$this->option('all-accounts')) {
            $account = Account::find($accountId);
            if (!$account) {
                $this->error("Аккаунт с ID {$accountId} не найден");
                return self::FAILURE;
            }
            $accounts = collect([$account]);
        } else {
            $accounts = Account::active()->get();
            if ($accounts->isEmpty()) {
                $this->error('Нет активных аккаунтов для синхронизации');
                return self::FAILURE;
            }
        }

        $params = [
            'dateFrom' => $dateFrom->toDateString(),
            'dateTo' => $dateTo->toDateString(),
        ];
        $types = $type === 'all' ? WbRecordMapper::TYPES : [$type];

        $this->info("Синхронизация: {$type}, период {$params['dateFrom']} — {$params['dateTo']}, аккаунтов: {$accounts->count()}");

        $hasErrors = false;
        foreach ($accounts as $account) {
            $this->newLine();
            $this->info("Аккаунт: {$account->name} (ID: {$account->id})");

            if (!$account->activeToken) {
                $this->error("Аккаунт {$account->name} не имеет активного токена");
                $this->line("Создайте токен: php artisan token:create {$account->id} \"Название\" ВАШ_ТОКЕН --token_type=wb_api_token --active");
                $hasErrors = true;
                continue;
            }

            $service = new WbSyncService($factory->make($account), $mapper);

            foreach ($types as $t) {
                $start = microtime(true);
                $result = $service->sync($t, $params);
                $time = round(microtime(true) - $start, 2);

                if ($result['success']) {
                    $this->line("  {$t}: {$result['message']} за {$time} сек.");
                } else {
                    $this->error("  {$t}: {$result['message']}");
                    $hasErrors = true;
                }
            }
        }

        $this->newLine();
        if ($hasErrors) {
            $this->warn('Синхронизация завершена с ошибками');
            return self::FAILURE;
        }

        $this->info('Синхронизация завершена успешно');
        return self::SUCCESS;
    }
}
