<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Версия данных каталога: при изменении цен/скидок инкрементируется,
 * чтобы ключи Cache::remember в CatalogController перестали попадать в старый кеш.
 */
class CatalogCache
{
    private const VERSION_KEY = 'catalog:data_version';

    public static function bump(): void
    {
        $v = (int) Cache::get(self::VERSION_KEY, 1);
        Cache::forever(self::VERSION_KEY, $v + 1);
    }

    public static function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 1);
    }
}
