<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatalogTransitionEvent extends Model
{
    public const EVENT_CLICK = 'click';

    public const EVENT_OPEN = 'open';

    public const EVENTS = [
        self::EVENT_CLICK,
        self::EVENT_OPEN,
    ];

    public const TARGET_BANNER = 'banner';

    public const TARGET_CATEGORY = 'category';

    public const TARGET_WATCHFACE = 'watchface';

    public const TARGET_CATALOG_SECTION = 'catalog_section';

    public const TARGET_SHOWCASE = 'showcase';

    public const TARGET_DEVELOPER = 'developer';

    /** Клик по кнопке «Скачать в Google Play» на сайте (шапка/подвал). */
    public const TARGET_APP_STORE = 'app_store';

    public const TARGET_TYPES = [
        self::TARGET_BANNER,
        self::TARGET_CATEGORY,
        self::TARGET_WATCHFACE,
        self::TARGET_CATALOG_SECTION,
        self::TARGET_SHOWCASE,
        self::TARGET_DEVELOPER,
        self::TARGET_APP_STORE,
    ];

    public const APP_STORE_PLACEMENT_LABELS = [
        'header' => 'Шапка',
        'footer' => 'Подвал',
        'prompt' => 'Окно на странице циферблата',
    ];

    public const SOURCE_HOME = 'home';

    public const SOURCE_BANNER = 'banner';

    public const SOURCE_CATEGORY = 'category';

    public const SOURCE_CATALOG_SECTION = 'catalog_section';

    public const SOURCE_SEARCH = 'search';

    public const SOURCE_SHOWCASE = 'showcase';

    public const SOURCE_NOTIFICATION = 'notification';

    public const SOURCE_OTHER = 'other';

    public const SOURCE_TYPES = [
        self::SOURCE_HOME,
        self::SOURCE_BANNER,
        self::SOURCE_CATEGORY,
        self::SOURCE_CATALOG_SECTION,
        self::SOURCE_SEARCH,
        self::SOURCE_SHOWCASE,
        self::SOURCE_NOTIFICATION,
        self::SOURCE_OTHER,
    ];

    public const PLATFORM_WEB = 'web';

    public const PLATFORM_ANDROID = 'android';

    public const PLATFORMS = [
        self::PLATFORM_WEB,
        self::PLATFORM_ANDROID,
    ];

    public const SECTION_LABELS = [
        'top' => 'Популярные',
        'new' => 'Новинки',
        'discounts' => 'Скидки',
        'free' => 'Бесплатные',
        'developers' => 'Разработчики',
        'showcases' => 'Обзоры',
    ];

    protected $fillable = [
        'event',
        'target_type',
        'target_id',
        'target_key',
        'source_type',
        'source_id',
        'source_key',
        'platform',
        'user_id',
        'ip',
        'user_agent',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
