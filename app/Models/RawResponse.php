<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RawResponse extends Model
{
    protected $fillable = [
        'account_id',
        'endpoint',
        'request_payload',
        'response_body',
        'http_status',
        'processed',
        'fetched_at',
    ];

    protected $casts = [
        'processed' => 'boolean',
        'fetched_at' => 'datetime',
    ];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}
