<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Stock extends Model
{
    protected $fillable = [
        'account_id',
        'date',
        'barcode',
        'warehouse_name',
        'nm_id',
        'supplier_article',
        'quantity',
        'quantity_full',
        'in_way_to_client',
        'in_way_from_client',
        'payload',
    ];

    protected $casts = [
        'date' => 'date',
        'quantity' => 'integer',
        'quantity_full' => 'integer',
        'in_way_to_client' => 'integer',
        'in_way_from_client' => 'integer',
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

    public function scopeForWarehouse(Builder $query, string $warehouseName)
    {
        return $query->where('warehouse_name', $warehouseName);
    }

    public function scopeLowQuantity(Builder $query, $threshold = 5)
    {
        return $query->where('quantity', '<=', $threshold);
    }
}
