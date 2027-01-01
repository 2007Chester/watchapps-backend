<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WatchfaceCountry extends Model
{
    protected $fillable = [
        'watchface_id',
        'country_code',
    ];

    public function watchface()
    {
        return $this->belongsTo(Watchface::class);
    }
}
