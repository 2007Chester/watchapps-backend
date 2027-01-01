<?php

namespace App\Services;

use App\Models\Banner;
use App\Models\Watchface;
use App\Models\WatchfacePriceBaseline;

class BannerApplicationEligibility
{
    public function hasRules(Banner $banner): bool
    {
        return $banner->applications_min_discount_percent !== null
            || $banner->applications_min_discount_days !== null
            || $banner->applications_price_stable_hours !== null
            || $banner->applications_price_locked_since !== null;
    }

    /**
     * null — циферблат можно подать. Иначе текст, почему нельзя.
     */
    public function rejectionReason(Banner $banner, Watchface $watchface): ?string
    {
        $reasons = [];

        $minDiscount = $banner->applications_min_discount_percent;
        if ($minDiscount !== null) {
            $percent = (int) ($watchface->discount_percent ?? 0);
            if (! $watchface->hasActiveDiscount() || $percent < (int) $minDiscount) {
                $reasons[] = 'нужна действующая скидка не меньше '.$minDiscount.'%';
            }
        }

        $minDays = $banner->applications_min_discount_days;
        if ($minDays !== null && ! $this->discountLastsFromToday($watchface, (int) $minDays)) {
            $reasons[] = 'скидка должна длиться не меньше '.$minDays.' дней с сегодняшнего дня';
        }

        $stableHours = $banner->applications_price_stable_hours;
        if ($stableHours !== null && $this->priceChangedWithinHours($watchface, (int) $stableHours)) {
            $reasons[] = 'обычная цена менялась в последние '.$stableHours.' ч до добавления в подборку';
        }

        if ($banner->applications_price_locked_since) {
            $baseline = $this->baseline($watchface);
            if ($baseline && (int) $baseline->price !== (int) $watchface->price) {
                $date = $banner->applications_price_locked_since
                    ->timezone('Europe/Moscow')
                    ->format('d.m.Y');
                $reasons[] = 'обычная цена менялась после '.$date;
            }
        }

        if ($reasons === []) {
            return null;
        }

        return 'Циферблат не подходит под условия подборки: '.implode('; ', $reasons).'.';
    }

    private function discountLastsFromToday(Watchface $watchface, int $days): bool
    {
        if (! $watchface->hasActiveDiscount() || ! $watchface->discount_end_at) {
            return false;
        }

        $today = now('Europe/Moscow')->startOfDay();
        $endDay = $watchface->discount_end_at->copy()->timezone('Europe/Moscow')->startOfDay();

        return $endDay->greaterThanOrEqualTo($today->copy()->addDays($days));
    }

    private function priceChangedWithinHours(Watchface $watchface, int $hours): bool
    {
        $changedAt = $this->baseline($watchface)?->changed_at;
        if ($changedAt === null || $hours <= 0) {
            return false;
        }

        return $changedAt->greaterThan(now()->subHours($hours));
    }

    private function baseline(Watchface $watchface): ?WatchfacePriceBaseline
    {
        $baseline = WatchfacePriceBaseline::query()
            ->where('watchface_id', $watchface->id)
            ->first();
        if ($baseline) {
            return $baseline;
        }

        WatchfacePriceBaseline::capture($watchface);

        return WatchfacePriceBaseline::query()
            ->where('watchface_id', $watchface->id)
            ->first();
    }
}
