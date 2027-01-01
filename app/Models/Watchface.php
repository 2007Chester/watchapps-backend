<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class Watchface extends Model
{
    protected $hidden = ['animated_icon'];

    protected $appends = ['animated_icon_url'];

    public function getAnimatedIconUrlAttribute(): ?string
    {
        return \App\Services\AnimatedIcon::url($this->animated_icon);
    }

    protected $fillable = [
        'animated_icon',
        'developer_id',
        'title',
        'slug',
        'description',
        'price',
        'price_currency',
        'price_input',
        'price_usd',
        'price_eur',
        'discount_price',
        'discount_percent',
        'discount_start_at',
        'discount_end_at',
        'last_discount_end_at',
        'discount_notified_at',
        'discount_notify_groups',
        'discount_notify_subscribers',
        'banned_at',
        'banned_reason',
        'is_free',
        'version',
        'min_sdk',
        'target_sdk',
        'max_sdk',
        'wear_os_version',
        'package_name',
        'type',
        'status',
        'is_constructor_work',
        'restored_at',
        'first_published_at',
        'update_notified_at',
        'pending_update_uploaded_at',
    ];

    protected $casts = [
        'is_free' => 'boolean',
        'is_constructor_work' => 'boolean',
        'price_input' => 'float',
        'price_usd' => 'float',
        'price_eur' => 'float',
        'discount_start_at' => 'datetime',
        'discount_end_at' => 'datetime',
        'last_discount_end_at' => 'datetime',
        'discount_notified_at' => 'datetime',
        'discount_notify_groups' => 'boolean',
        'discount_notify_subscribers' => 'boolean',
        'banned_at' => 'datetime',
        'restored_at' => 'datetime',
        'first_published_at' => 'datetime',
        'update_notified_at' => 'datetime',
        'pending_update_uploaded_at' => 'datetime',
    ];

    public function files()
    {
        // Сначала sort_order для скриншотов, затем новые файлы первыми
        return $this->hasMany(WatchfaceFile::class)
            ->orderBy('sort_order')
            ->orderByDesc('id');
    }

    public function translations()
    {
        return $this->hasMany(WatchfaceTranslation::class);
    }

    public function countries()
    {
        return $this->hasMany(WatchfaceCountry::class);
    }

    public function prices()
    {
        return $this->hasMany(WatchfacePrice::class);
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class, 'watchface_category');
    }

    public function sales()
    {
        return $this->hasMany(WatchfaceSale::class);
    }

    public function showcases()
    {
        return $this->hasMany(Showcase::class);
    }

    public function views()
    {
        return $this->hasMany(WatchfaceView::class);
    }

    public function downloads()
    {
        return $this->hasMany(WatchfaceDownload::class);
    }

    /** Скачивания для статистики (без блогеров). */
    public function statsDownloads()
    {
        return $this->hasMany(WatchfaceDownload::class)->excludingBloggers();
    }

    public function installations()
    {
        return $this->hasMany(WatchfaceInstallation::class);
    }

    /** Установки для статистики (без блогеров). */
    public function statsInstallations()
    {
        return $this->hasMany(WatchfaceInstallation::class)
            ->where('status', 'installed')
            ->excludingBloggers();
    }

    public function developer()
    {
        return $this->belongsTo(User::class, 'developer_id');
    }

    public function ratings()
    {
        return $this->hasMany(WatchfaceRating::class);
    }

    public function likes()
    {
        return $this->hasMany(WatchfaceLike::class);
    }

    /**
     * Последний момент действия скидки по Москве: конец календарного дня discount_end_at
     * (дата из формы без времени — включительно до 23:59:59 этого дня в МСК).
     */
    public function discountEndsAtMoscow(): ?Carbon
    {
        if (! $this->discount_end_at) {
            return null;
        }

        return $this->discount_end_at
            ->copy()
            ->setTimezone('Europe/Moscow')
            ->endOfDay();
    }

    /**
     * Проверяет, активна ли скидка на текущий момент.
     * Начало — с 00:00 МСК дня discount_start_at, окончание — до конца дня МСК discount_end_at.
     */
    public function hasActiveDiscount(): bool
    {
        if (empty($this->discount_price) || $this->discount_price <= 0) {
            return false;
        }

        if (! $this->discount_end_at) {
            return false;
        }

        $nowMoscow = now('Europe/Moscow');

        if ($this->discount_start_at) {
            $startBoundary = $this->discount_start_at
                ->copy()
                ->setTimezone('Europe/Moscow')
                ->startOfDay();
            if ($nowMoscow->lessThan($startBoundary)) {
                return false;
            }
        }

        $endBoundary = $this->discountEndsAtMoscow();
        if (! $endBoundary) {
            return false;
        }

        return $nowMoscow->lessThanOrEqualTo($endBoundary);
    }

    /**
     * Есть ли в настройках скидка, период которой ещё не закончился (активная или запланированная).
     * После календарного конца дня окончания по МСК — false (как у истёкшей скидки).
     */
    public function hasUpcomingOrActiveDiscount(): bool
    {
        if (empty($this->discount_price) || (int) $this->discount_price <= 0) {
            return false;
        }

        if (! $this->discount_end_at) {
            return false;
        }

        $endBoundary = $this->discountEndsAtMoscow();
        if (! $endBoundary) {
            return false;
        }

        return now('Europe/Moscow')->lessThanOrEqualTo($endBoundary);
    }

    /**
     * Если период скидки уже закончился (но поля в БД ещё заполнены), очищает их
     * и выставляет last_discount_end_at — как при ручной отмене в Dev Console.
     * Будущие скидки (ещё не начались) не трогает.
     */
    public function clearStoredDiscountIfExpired(): bool
    {
        if (empty($this->discount_price) || (int) $this->discount_price <= 0) {
            return false;
        }

        $nowMoscow = now('Europe/Moscow');

        // Ещё не началась — не трогаем
        if ($this->discount_start_at) {
            $startBoundary = $this->discount_start_at->copy()->setTimezone('Europe/Moscow')->startOfDay();
            if ($nowMoscow->lessThan($startBoundary)) {
                return false;
            }
        }

        // Нет даты окончания при ненулевой скидке — сбрасываем неконсистентные данные
        if (! $this->discount_end_at) {
            $this->forceFill([
                'last_discount_end_at' => $this->last_discount_end_at,
                'discount_price' => null,
                'discount_percent' => null,
                'discount_start_at' => null,
                'discount_notified_at' => null,
            ])->save();

            return true;
        }

        $endBoundary = $this->discountEndsAtMoscow();
        if (! $endBoundary || $nowMoscow->lessThanOrEqualTo($endBoundary)) {
            return false;
        }

        $endedAt = $this->discount_end_at->copy();

        $this->forceFill([
            'last_discount_end_at' => $endedAt,
            'discount_price' => null,
            'discount_percent' => null,
            'discount_start_at' => null,
            'discount_end_at' => null,
            'discount_notified_at' => null,
        ])->save();

        return true;
    }
}
