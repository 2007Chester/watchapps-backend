<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WatchfaceTranslation extends Model
{
    protected $fillable = [
        'watchface_id',
        'locale',
        'title',
        'description',
    ];

    public function watchface()
    {
        return $this->belongsTo(Watchface::class);
    }
}
