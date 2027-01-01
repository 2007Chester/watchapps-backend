<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewComplaintModerationMessage extends Model
{
    protected $fillable = [
        'complaint_id',
        'channel',
        'chat_id',
        'message_id',
    ];

    public function complaint(): BelongsTo
    {
        return $this->belongsTo(WatchfaceRatingComplaint::class, 'complaint_id');
    }
}
