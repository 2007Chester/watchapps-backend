<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeveloperRevenuePayout extends Model
{
    protected $fillable = [
        'developer_id',
        'month_key',
        'paid_at',
        'paid_by_admin_id',
    ];

    protected $casts = [
        'paid_at' => 'datetime',
    ];
}
