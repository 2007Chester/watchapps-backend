<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InAppMessageDismissal extends Model
{
    protected $fillable = [
        'user_id',
        'in_app_message_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(InAppMessage::class, 'in_app_message_id');
    }
}
