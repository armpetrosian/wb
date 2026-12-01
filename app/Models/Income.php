<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Income extends Model
{
    protected $fillable = [
        'account_id',
        'income_id',
        'barcode',
        'warehouse_name',
        'number',
        'date',
        'last_change_date',
        'date_close',
        'nm_id',
        'supplier_article',
        'quantity',
        'amount',
        'payload',
    ];

    protected $casts = [
        'date' => 'date',
        'last_change_date' => 'date',
        'date_close' => 'date',
        'quantity' => 'integer',
        'amount' => 'decimal:2',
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

    public function scopeBySupplierArticle(Builder $query, $supplierArticle)
    {
        return $query->where('supplier_article', $supplierArticle);
    }

    public function scopeByNmId(Builder $query, $nmId)
    {
        return $query->where('nm_id', $nmId);
    }
}
