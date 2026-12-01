<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Services\WbApiClientFactory;
use App\Services\WbRecordMapper;
use App\Services\WbSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Регулярное обновление (запускается планировщиком дважды в день, см. routes/console.php).
 */
class WbUpdateDaily extends Command
{
    protected $signature = 'wb:update-daily
                        {--account_id= : ID конкретного аккаунта для обновления}
                        {--all-accounts : Обновить все активные аккаунты (поведение по умолчанию)}';

    protected $description = 'Ежедневное обновление данных из API Wildberries для аккаунтов';

    /** Глубина обновления в днях для каждого типа данных */
    protected const PERIOD_DAYS = [
        'sales' => 7,
        'orders' => 7,
        'stocks' => 0, // остатки — только на сегодня
        'incomes' => 30,
    ];

    public function handle(WbApiClientFactory $factory, WbRecordMapper $mapper): int
    {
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
                $this->error('Нет активных аккаунтов для обновления');
                return self::FAILURE;
            }
        }

        $this->info('Начало обновления аккаунтов: ' . $accounts->count());

        $hasErrors = false;
        foreach ($accounts as $account) {
            if (!$this->processAccount($account, $factory, $mapper)) {
                $hasErrors = true;
            }
        }

        if ($hasErrors) {
            $this->warn('Обновление завершено с ошибками');
            return self::FAILURE;
        }

        $this->info('Обновление завершено успешно');
        return self::SUCCESS;
    }

    private function processAccount(Account $account, WbApiClientFactory $factory, WbRecordMapper $mapper): bool
    {
        $this->newLine();
        $this->info("Аккаунт: {$account->name} (ID: {$account->id})");

        if (!$account->activeToken) {
            $this->error("Аккаунт {$account->name} не имеет активного токена");
            return false;
        }

        $service = new WbSyncService($factory->make($account), $mapper);
        $ok = true;

        foreach (self::PERIOD_DAYS as $type => $days) {
            $result = $service->sync($type, [
                'dateFrom' => now()->subDays($days)->toDateString(),
                'dateTo' => now()->toDateString(),
            ]);

            if ($result['success']) {
                $this->line("  {$type}: {$result['message']}");
            } else {
                $ok = false;
                $this->error("  {$type}: {$result['message']}");
                Log::error('wb:update-daily: ошибка обновления', [
                    'account_id' => $account->id,
                    'type' => $type,
                    'message' => $result['message'],
                ]);
            }
        }

        return $ok;
    }
}
