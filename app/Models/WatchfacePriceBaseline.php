<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WatchfacePriceBaseline extends Model
{
    protected $fillable = [
        'watchface_id',
        'price',
        'recorded_on',
        'changed_at',
    ];

    protected $casts = [
        'price' => 'integer',
        'recorded_on' => 'date',
        'changed_at' => 'datetime',
    ];

    public function watchface(): BelongsTo
    {
        return $this->belongsTo(Watchface::class);
    }

    /**
     * Фиксирует текущую обычную цену, если снимка ещё нет.
     * Повторный вызов цену не перезаписывает.
     */
    public static function capture(Watchface $watchface): void
    {
        static::query()->firstOrCreate(
            ['watchface_id' => $watchface->id],
            [
                'price' => (int) $watchface->price,
                'recorded_on' => now('Europe/Moscow')->toDateString(),
            ]
        );
    }

    /**
     * Обычная цена сейчас меняется. Момент нужен, чтобы сутки цена оставалась прежней.
     */
    public static function recordPriceChange(Watchface $watchface): void
    {
        $row = static::query()->firstOrCreate(
            ['watchface_id' => $watchface->id],
            [
                'price' => (int) $watchface->price,
                'recorded_on' => now('Europe/Moscow')->toDateString(),
            ]
        );

        $row->forceFill(['changed_at' => now()])->save();
    }
}
