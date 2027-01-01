<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Watchface;
use App\Support\WatchfaceLocale;
use App\Support\WatchfacePricing;

trait FormatsWatchfaces
{
    protected function formatWatchface(Watchface $watchface): array
    {
        $watchface = $this->maskInactiveDiscount($watchface);
        $pricing = WatchfacePricing::resolve($watchface);

        $iconUrl = $this->getLatestFileUrl($watchface, 'icon');
        $bannerUrl = $this->getLatestFileUrl($watchface, 'banner');
        [$averageRating, $ratingCount] = $this->getRatingSummary($watchface);

        $downloadsCount = (int) ($watchface->downloads_count ?? 0);
        $purchasesCount = (int) ($watchface->purchases_users_count ?? $watchface->sales_count ?? 0);

        return [
            'id' => $watchface->id,
            'title' => WatchfaceLocale::localizedTitle($watchface),
            'slug' => $watchface->slug,
            'description' => WatchfaceLocale::localizedDescription($watchface),
            'price' => WatchfacePricing::apiPrice($pricing['price'], $pricing['currency']),
            'discount_price' => $pricing['discount_price'] === null
                ? null
                : WatchfacePricing::apiPrice($pricing['discount_price'], $pricing['currency']),
            'currency' => $pricing['currency'],
            'is_free' => $watchface->is_free,
            'type' => $watchface->type,
            'icon' => $iconUrl,
            'animated_icon_url' => $watchface->animated_icon_url,
            'banner' => $bannerUrl,
            'average_rating' => $averageRating,
            'rating_count' => (int) ($ratingCount ?? 0),
            'downloads_count' => $purchasesCount > 0 ? $purchasesCount : $downloadsCount,
            'likes_count' => (int) ($watchface->likes_count ?? 0),
            'categories' => $watchface->categories->map(function ($category) {
                return [
                    'id' => $category->id,
                    'name' => $category->name,
                    'slug' => $category->slug,
                ];
            })->values(),
        ];
    }

    protected function formatWatchfaceDetail(Watchface $watchface): array
    {
        $base = $this->formatWatchface($watchface);

        $base['status'] = $watchface->status;
        $base['version'] = $watchface->version;
        $base['min_sdk'] = $watchface->min_sdk;
        $base['target_sdk'] = $watchface->target_sdk;
        $base['max_sdk'] = $watchface->max_sdk;
        $base['wear_os_version'] = $watchface->wear_os_version;
        $base['package_name'] = $watchface->package_name;

        $base['files'] = WatchfaceLocale::filesForLocale($watchface->files)
            ->sortBy(function ($file) {
                return [$file->sort_order ?? 0, $file->id];
            })
            ->values()
            ->map(function ($file) {
                return [
                    'id' => $file->id,
                    'type' => $file->type,
                    'locale' => $file->locale,
                    'sort_order' => $file->sort_order,
                    'url' => $file->url,
                    'thumbnail_url' => $file->thumbnail_url,
                    'version' => $file->version,
                    'version_code' => $file->version_code,
                    'min_sdk' => $file->min_sdk,
                    'target_sdk' => $file->target_sdk,
                    'max_sdk' => $file->max_sdk,
                    'wear_os_version' => $file->wear_os_version,
                    'upload' => $file->upload ? [
                        'id' => $file->upload->id,
                        'original_name' => $file->upload->original_name,
                        'mime' => $file->upload->mime,
                        'size' => $file->upload->size,
                        'url' => $file->url,
                    ] : null,
                ];
            })->values();

        return $base;
    }

    protected function getLatestFileUrl(Watchface $watchface, string $type): ?string
    {
        $file = $watchface->files
            ->where('type', $type)
            ->sortByDesc('id')
            ->first();

        return $file ? $file->url : null;
    }

    protected function maskInactiveDiscount($watchface)
    {
        if (! $watchface) {
            return $watchface;
        }

        if (method_exists($watchface, 'hasActiveDiscount') && ! $watchface->hasActiveDiscount()) {
            $watchface->discount_price = null;
            $watchface->discount_percent = null;
        }

        return $watchface;
    }

    protected function getRatingSummary($watchface): array
    {
        $average = $watchface->rating_avg
            ?? $watchface->average_rating
            ?? $watchface->ratings_avg_rating
            ?? null;

        if ($average !== null) {
            $average = round((float) $average, 2);
        }

        $count = $watchface->rating_count
            ?? $watchface->ratings_count
            ?? null;

        return [
            $average,
            $count,
        ];
    }
}
