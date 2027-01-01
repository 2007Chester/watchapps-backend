<?php

namespace App\Services;

use App\Http\Controllers\Concerns\FormatsWatchfaces;
use App\Models\Banner;
use App\Models\WatchfaceSale;
use App\Support\WatchfaceLocale;

class BannerFormatter
{
    use FormatsWatchfaces;

    public const PREVIEW_LIMIT = 8;

    /**
     * @param  bool  $previewOnly  укороченный список для главной
     * @param  int|null  $page  страница (с 1); null — все (обратная совместимость)
     * @param  int|null  $limit  размер страницы; null — все
     * @param  bool  $forPublic  на витрине учитывать галочку суточного перемешивания
     */
    public function format(
        Banner $banner,
        bool $previewOnly = false,
        ?int $page = null,
        ?int $limit = null,
        bool $forPublic = true,
    ): array {
        $query = $this->forBannerWatchfaces($banner);
        $count = (clone $query)->count();
        $watchfaces = $query->get();
        if ($forPublic && $banner->shuffle_daily) {
            $watchfaces = $this->shuffleWatchfacesDaily($banner, $watchfaces);
        }

        if ($previewOnly) {
            $watchfaces = $watchfaces->take(self::PREVIEW_LIMIT);
        } else {

            if ($limit !== null) {
                $page = max($page ?? 1, 1);
                $limit = max(1, min($limit, 200));
                $watchfaces = $watchfaces->slice(($page - 1) * $limit, $limit)->values();
            }
        }

        $formatted = $watchfaces->map(function ($watchface) {
            return $this->formatWatchface($watchface);
        })->values();

        return [
            'id' => $banner->id,
            'title' => $banner->title,
            'slug' => $banner->slug,
            'slot' => $banner->slot,
            'image_url' => $banner->image_url,
            'is_active' => (bool) $banner->is_active,
            'shuffle_daily' => (bool) ($banner->shuffle_daily ?? false),
            'accepts_applications' => (bool) ($banner->accepts_applications ?? false),
            'applications_until' => optional($banner->applications_until)?->toDateString(),
            'applications_per_developer' => $banner->applications_per_developer !== null
                ? (int) $banner->applications_per_developer
                : null,
            'application_terms' => $banner->application_terms,
            'applications_min_discount_percent' => $banner->applications_min_discount_percent !== null
                ? (int) $banner->applications_min_discount_percent
                : null,
            'applications_min_discount_days' => $banner->applications_min_discount_days !== null
                ? (int) $banner->applications_min_discount_days
                : null,
            'applications_price_stable_hours' => $banner->applications_price_stable_hours !== null
                ? (int) $banner->applications_price_stable_hours
                : null,
            'applications_price_locked_since' => optional($banner->applications_price_locked_since)?->toDateString(),
            'notify_developers_on_applications' => (bool) ($banner->notify_developers_on_applications ?? false),
            'active_from' => optional($banner->active_from)?->toIso8601String(),
            'active_until' => optional($banner->active_until)?->toIso8601String(),
            'notify_push_on_activate' => (bool) ($banner->notify_push_on_activate ?? true),
            'notify_email_on_activate' => (bool) ($banner->notify_email_on_activate ?? true),
            'notify_telegram_on_activate' => (bool) ($banner->notify_telegram_on_activate ?? true),
            'notify_max_on_activate' => (bool) ($banner->notify_max_on_activate ?? true),
            'last_activation_notification_result' => $banner->last_activation_notification_result,
            'watchfaces_count' => $count,
            'watchfaces' => $formatted,
        ];
    }

    /**
     * Суточное перемешивание всей подборки.
     * Порядок стабилен в течение календарного дня и меняется на следующие сутки.
     * Ручной порядок в админке не переписывается.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\Watchface>  $watchfaces
     * @return \Illuminate\Support\Collection<int, \App\Models\Watchface>
     */
    private function shuffleWatchfacesDaily(Banner $banner, $watchfaces)
    {
        $items = $watchfaces->values();
        if (! $banner->shuffle_daily || $items->count() <= 1) {
            return $items;
        }

        $day = now()->timezone(config('app.timezone'))->format('Y-m-d');
        $seed = $banner->id.'|'.$day;

        return $items
            ->sortBy(fn ($watchface) => sprintf('%08x', crc32($seed.'|'.$watchface->id)))
            ->values();
    }

    public function forBannerWatchfaces(Banner $banner)
    {
        $query = $banner->watchfaces()
            ->where('status', 'published')
            ->whereNull('banned_at')
            ->whereHas('developer', function ($query) {
                $query->whereNull('developer_banned_at');
            });

        $query = WatchfaceLocale::scopeVisibleInCountry($query);

        return $query
            ->with(['files', 'categories', 'translations', 'prices'])
            ->withAvg('ratings as rating_avg', 'rating')
            ->withCount([
                'ratings as rating_count',
                'statsDownloads as downloads_count',
                'likes as likes_count',
            ])
            ->addSelect([
                'purchases_users_count' => WatchfaceSale::selectRaw('COUNT(DISTINCT user_id)')
                    ->whereColumn('watchface_id', 'watchfaces.id')
                    ->whereNull('refunded_at')
                    ->whereNotNull('user_id')
                    ->where(function ($q) {
                        $q->whereNull('is_admin_grant')->orWhere('is_admin_grant', false);
                    }),
            ])
            ->orderBy('banner_watchface.position');
    }
}
