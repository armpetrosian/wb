<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Синоним wb:sync: без --account_id синхронизирует все активные аккаунты.
 */
class WbSyncAll extends Command
{
    protected $signature = 'wb:sync-all
                        {type : Тип данных для синхронизации (sales, orders, stocks, incomes, all)}
                        {--account_id= : ID конкретного аккаунта (по умолчанию все активные)}
                        {--dateFrom= : Начальная дата в формате YYYY-MM-DD}
                        {--dateTo= : Конечная дата в формате YYYY-MM-DD (по умолчанию сегодня)}';

    protected $description = 'Синхронизация аккаунтов с API Wildberries (по умолчанию — всех активных)';

    public function handle(): int
    {
        return $this->call('wb:sync', array_filter([
            'type' => $this->argument('type'),
            '--account_id' => $this->option('account_id'),
            '--dateFrom' => $this->option('dateFrom'),
            '--dateTo' => $this->option('dateTo'),
        ], fn ($value) => $value !== null));
    }
}
