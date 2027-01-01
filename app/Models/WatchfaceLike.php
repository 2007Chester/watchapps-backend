<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WatchfaceLike extends Model
{
    protected $fillable = [
        'user_id',
        'watchface_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function watchface(): BelongsTo
    {
        return $this->belongsTo(Watchface::class);
    }
}
