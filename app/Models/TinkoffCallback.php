<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TinkoffCallback extends Model
{
    protected $fillable = [
        'order_id',
        'payment_id',
        'status',
        'success',
        'error_code',
        'message',
        'amount',
        'token',
        'token_valid',
        'payload',
        'headers',
        'ip',
    ];

    protected $casts = [
        'payload' => 'array',
        'headers' => 'array',
        'success' => 'boolean',
        'token_valid' => 'boolean',
        'amount' => 'integer',
    ];
}


