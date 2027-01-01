<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TelegramChat extends Model
{
    use HasFactory;

    protected $fillable = [
        'chat_id',
        'bot_type',
        'type',
        'title',
        'username',
        'is_active',
        'developer_id',
        'developer_confirmed_at',
        'sales_reports_enabled',
        'meta',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sales_reports_enabled' => 'boolean',
        'developer_confirmed_at' => 'datetime',
        'meta' => 'array',
    ];
}
