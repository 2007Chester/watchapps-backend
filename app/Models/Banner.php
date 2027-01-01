<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Banner extends Model
{
    protected $casts = [
        'is_active' => 'boolean',
        'shuffle_daily' => 'boolean',
        'accepts_applications' => 'boolean',
        'applications_until' => 'date',
        'applications_per_developer' => 'integer',
        'applications_min_discount_percent' => 'integer',
        'applications_min_discount_days' => 'integer',
        'applications_price_stable_hours' => 'integer',
        'applications_price_locked_since' => 'date',
        'notify_developers_on_applications' => 'boolean',
        'active_from' => 'datetime',
        'active_until' => 'datetime',
        'notify_push_on_activate' => 'boolean',
        'notify_email_on_activate' => 'boolean',
        'notify_telegram_on_activate' => 'boolean',
        'notify_max_on_activate' => 'boolean',
        'last_activation_notification_result' => 'array',
    ];

    protected $fillable = [
        'title',
        'slug',
        'slot',
        'image_url',
        'is_active',
        'shuffle_daily',
        'accepts_applications',
        'applications_until',
        'applications_per_developer',
        'application_terms',
        'applications_min_discount_percent',
        'applications_min_discount_days',
        'applications_price_stable_hours',
        'applications_price_locked_since',
        'notify_developers_on_applications',
        'active_from',
        'active_until',
        'sort_order',
        'notify_push_on_activate',
        'notify_email_on_activate',
        'notify_telegram_on_activate',
        'notify_max_on_activate',
        'last_activation_notification_result',
    ];

    public const SLOT_AFTER_TOP = 'after_top';

    public const SLOT_AFTER_NEW = 'after_new';

    public const SLOTS = [
        self::SLOT_AFTER_TOP,
        self::SLOT_AFTER_NEW,
    ];

    public function watchfaces()
    {
        return $this->belongsToMany(Watchface::class, 'banner_watchface')
            ->withPivot('position')
            ->orderBy('banner_watchface.position');
    }

    public function applications()
    {
        return $this->hasMany(BannerWatchfaceApplication::class);
    }
}
