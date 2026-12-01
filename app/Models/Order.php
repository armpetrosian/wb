<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $fillable = [
        'account_id',
        'order_id',
        'g_number',
        'odid',
        'date',
        'last_change_date',
        'nm_id',
        'barcode',
        'warehouse_name',
        'total',
        'is_cancel',
        'payload',
    ];

    protected $casts = [
        'date' => 'date',
        'last_change_date' => 'date',
        'total' => 'decimal:2',
        'is_cancel' => 'boolean',
        'payload' => 'array',
    ];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function scopeForAccount(Builder $query, $accountId)
    {
        return $query->where('account_id', $accountId);
    }

    public function scopeFresh(Builder $query, $days = 7)
    {
        return $query->where('date', '>=', now()->subDays($days)->toDateString());
    }

    public function scopeForPeriod(Builder $query, $startDate, $endDate = null)
    {
        $query->where('date', '>=', $startDate);
        if ($endDate) {
            $query->where('date', '<=', $endDate);
        }

        return $query;
    }
}
