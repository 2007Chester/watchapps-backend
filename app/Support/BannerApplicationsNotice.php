<?php

namespace App\Support;

use App\Models\Banner;
use Illuminate\Support\Carbon;

/**
 * Текст и срок набора заявок разработчиков в подборку.
 */
class BannerApplicationsNotice
{
    public const APPLY_URL = 'https://dev.watchapps.ru/dev/banner-applications';

    public static function isOpen(Banner $banner, ?Carbon $now = null): bool
    {
        if (! $banner->accepts_applications) {
            return false;
        }

        $until = $banner->applications_until;
        if ($until === null) {
            return true;
        }

        $now = $now ?? now();

        return $until->copy()->endOfDay()->gte($now);
    }

    public static function title(Banner $banner): string
    {
        $name = $banner->title ?: 'подборку';

        return 'Набор заявок в подборку «'.$name.'»';
    }

    public static function body(Banner $banner): string
    {
        $url = self::APPLY_URL;
        $until = $banner->applications_until;

        if ($until) {
            $date = $until->timezone(config('app.timezone'))->format('d.m.Y');
            $text = 'Принимаем заявки до '.$date.'.';
        } else {
            $text = 'Подать заявку можно в любое время, пока висит баннер.';
        }

        $limit = $banner->applications_per_developer;
        if ($limit) {
            $text .= ' С одного аккаунта можно подать до '.(int) $limit.' (отклонённые заявки место не занимают).';
        }

        return $text.' Подать циферблат можно в кабинете разработчика, раздел «Заявки в подборки»: '.$url;
    }
}
