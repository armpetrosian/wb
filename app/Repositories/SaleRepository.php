<?php

namespace App\Repositories;

use App\Models\Sale;
use Illuminate\Support\Carbon;

class SaleRepository
{
    public function getFreshSales($accountId, $days = 7)
    {
        return Sale::query()
            ->forAccount($accountId)
            ->fresh($days)
            ->orderBy('date', 'desc')
            ->get();
    }

    public function getSalesByPeriod($accountId, $startDate, $endDate = null)
    {
        return Sale::query()
            ->forAccount($accountId)
            ->forPeriod($startDate, $endDate)
            ->orderBy('date')
            ->get();
    }

    /**
     * Дата самой свежей продажи аккаунта в БД (или null, если продаж нет).
     */
    public function getLastUpdateDate($accountId): ?Carbon
    {
        $max = Sale::query()->forAccount($accountId)->max('date');

        return $max ? Carbon::parse($max) : null;
    }
}
