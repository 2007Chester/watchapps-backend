<?php

namespace App\Services;

use App\Models\Watchface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MonthlyBestWatchfaceService
{
    /**
     * @return array{start: Carbon, end: Carbon}
     */
    public function previousMonthPeriod(?Carbon $asOf = null): array
    {
        $tz = config('app.timezone', 'Europe/Moscow');
        $asOf = ($asOf ?? now())->timezone($tz);
        $periodStart = $asOf->copy()->subMonthNoOverflow()->startOfMonth()->startOfDay();
        $periodEnd = $periodStart->copy()->endOfMonth()->endOfDay();

        return ['start' => $periodStart, 'end' => $periodEnd];
    }

    /**
     * Лучший циферблат за прошлый календарный месяц (подтверждённые продажи → скачивания → рейтинг → просмотры).
     */
    public function findForPreviousMonth(?Carbon $asOf = null): ?Watchface
    {
        ['start' => $periodStart, 'end' => $periodEnd] = $this->previousMonthPeriod($asOf);

        $platformFee = (float) config('watchapps.platform_fee', 0.30);
        $platformFee = max(0.0, min(1.0, $platformFee));
        $netFactor = 1 - $platformFee;

        return Watchface::query()
            ->where('status', 'published')
            ->whereNull('banned_at')
            ->where('type', 'watchface')
            ->whereHas('developer', function ($query) {
                $query->whereNull('developer_banned_at');
            })
            ->whereHas('files', function ($query) {
                $query->where('type', 'wff')
                    ->where('validation_status', 'valid')
                    ->whereNotNull('validation_token');
            })
            ->with(['files.upload', 'developer'])
            ->withSum([
                'sales as monthly_revenue' => function ($q) use ($periodStart, $periodEnd) {
                    $q->withoutAdminGrants()
                        ->whereNotNull('confirmed_at')
                        ->whereNull('refunded_at')
                        ->whereBetween('confirmed_at', [$periodStart, $periodEnd]);
                },
            ], DB::raw('COALESCE(developer_revenue, price * '.$netFactor.')'))
            ->withCount([
                'statsDownloads as downloads_count',
                'views as views_count',
            ])
            ->withAvg('ratings as rating_avg', 'rating')
            ->orderByDesc(DB::raw('COALESCE(monthly_revenue, 0)'))
            ->orderByDesc('downloads_count')
            ->orderByDesc(DB::raw('COALESCE(rating_avg, 0)'))
            ->orderByDesc('views_count')
            ->orderByDesc('created_at')
            ->first();
    }

    public function periodLabel(?Carbon $asOf = null): string
    {
        ['start' => $periodStart] = $this->previousMonthPeriod($asOf);

        return $periodStart->locale('ru')->translatedFormat('F Y');
    }

    public function cacheKeyForMonth(?Carbon $asOf = null): string
    {
        ['start' => $periodStart] = $this->previousMonthPeriod($asOf);

        return 'monthly_best_watchface_sent:'.$periodStart->format('Y-m');
    }
}
