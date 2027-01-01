<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BannerApplicationModerationMessage extends Model
{
    protected $fillable = [
        'application_id',
        'channel',
        'chat_id',
        'message_id',
    ];

    public function application(): BelongsTo
    {
        return $this->belongsTo(BannerWatchfaceApplication::class, 'application_id');
    }
}
