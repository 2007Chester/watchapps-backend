<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WatchfacePrice extends Model
{
    protected $fillable = [
        'watchface_id',
        'country_code',
        'currency',
        'price',
    ];

    protected $casts = [
        'price' => 'decimal:2',
    ];

    public function watchface()
    {
        return $this->belongsTo(Watchface::class);
    }
}
