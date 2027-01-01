<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShowcaseModerationMessage extends Model
{
    protected $fillable = [
        'showcase_id',
        'channel',
        'chat_id',
        'message_id',
    ];

    public function showcase(): BelongsTo
    {
        return $this->belongsTo(Showcase::class);
    }
}
