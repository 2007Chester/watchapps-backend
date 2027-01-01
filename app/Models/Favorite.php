<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Favorite extends Model
{
    protected $fillable = [
        'user_id',
        'watchface_id',
    ];

    /**
     * Пользователь, который добавил в избранное
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Циферблат в избранном
     */
    public function watchface(): BelongsTo
    {
        return $this->belongsTo(Watchface::class);
    }
}
