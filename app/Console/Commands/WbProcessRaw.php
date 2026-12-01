<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\RawResponse;
use App\Services\WbRecordMapper;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Разбор сохранённых raw_responses в нормализованные таблицы.
 * Обработка идемпотентна: повторный запуск обновляет записи, а не создаёт дубли.
 */
class WbProcessRaw extends Command
{
    protected $signature = 'wb:process-raw
                            {--account_id= : ID аккаунта для обработки}
                            {--chunk=100 : Размер батча (кол-во raw_responses за раз)}
                            {--dateFrom= : Начальная дата выгрузки (YYYY-MM-DD или кол-во дней назад)}
                            {--dateTo= : Конечная дата выгрузки (YYYY-MM-DD, по умолчанию сегодня)}
                            {--fresh : Только выгрузки за последние 7 дней}';

    protected $description = 'Process raw_responses and fill normalized tables for specific account';

    public function handle(WbRecordMapper $mapper): int
    {
        $accountId = $this->option('account_id');
        $chunkSize = (int) $this->option('chunk');

        if (!$accountId) {
            $this->error('Не указан account_id. Используйте --account_id=ID');
            return self::FAILURE;
        }

        if ($chunkSize < 1) {
            $this->error('--chunk должен быть положительным числом');
            return self::FAILURE;
        }

        $account = Account::find($accountId);
        if (!$account) {
            $this->error("Аккаунт с ID {$accountId} не найден");
            return self::FAILURE;
        }

        try {
            $dateFrom = $this->getDateFrom();
            $dateTo = $this->getDateTo();
        } catch (\Throwable) {
            $this->error('Неверный формат даты. Используйте YYYY-MM-DD или число дней');
            return self::FAILURE;
        }

        $this->info("Обработка аккаунта ID: {$account->id}");
        $this->info("Период выгрузки: с {$dateFrom->toDateString()} по {$dateTo->toDateString()}");

        foreach (WbRecordMapper::TYPES as $type) {
            $this->processType($mapper, $type, $account->id, $chunkSize, $dateFrom, $dateTo);
        }

        $this->info('Все данные успешно обработаны.');
        return self::SUCCESS;
    }

    private function processType(WbRecordMapper $mapper, string $type, int $accountId, int $chunkSize, Carbon $dateFrom, Carbon $dateTo): void
    {
        $query = RawResponse::query()
            ->where('account_id', $accountId)
            ->where('endpoint', $type)
            ->whereBetween('fetched_at', [$dateFrom, $dateTo]);

        $total = $query->count();
        if ($total === 0) {
            $this->line("{$type}: нет выгрузок за указанный период");
            return;
        }

        $saved = 0;
        $query->chunkById($chunkSize, function ($records) use ($mapper, $type, $accountId, &$saved) {
            foreach ($records as $raw) {
                $decoded = json_decode((string) $raw->response_body, true);
                if (!is_array($decoded)) {
                    continue;
                }

                // Поддерживаются оба формата: список записей и одна запись (старые выгрузки)
                $items = array_is_list($decoded) ? $decoded : [$decoded];
                $saved += $mapper->save($type, $items, $accountId);

                $raw->update(['processed' => true]);
            }
        });

        $this->line("{$type}: обработано выгрузок {$total}, сохранено записей {$saved}");
    }

    private function getDateFrom(): Carbon
    {
        $dateFrom = $this->option('dateFrom');

        if ($this->option('fresh') || !$dateFrom) {
            return now()->subDays(7)->startOfDay();
        }

        return is_numeric($dateFrom)
            ? now()->subDays((int) $dateFrom)->startOfDay()
            : Carbon::parse($dateFrom)->startOfDay();
    }

    private function getDateTo(): Carbon
    {
        $dateTo = $this->option('dateTo');

        // endOfDay: иначе выгрузки за последний день периода не попадают в выборку
        return $dateTo ? Carbon::parse($dateTo)->endOfDay() : now()->endOfDay();
    }
}
