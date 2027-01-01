<?php

namespace App\Services;

use App\Models\Watchface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class WeeklyBestWatchfaceService
{
    /**
     * Лучший циферблат за последние 7 суток (для еженедельной рассылки).
     * Окно ровно 7 дней — намеренно, не путать с score-ранжированием каталога.
     */
    public function findForLastSevenDays(?Carbon $asOf = null): ?Watchface
    {
        $tz = config('app.timezone', 'Europe/Moscow');
        $asOf = ($asOf ?? now())->timezone($tz);
        $weekStart = $asOf->copy()->subDays(7);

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
                'sales as weekly_sales_amount' => function ($q) use ($weekStart) {
                    $q->where('created_at', '>=', $weekStart)
                        ->whereNull('refunded_at');
                },
            ], 'price')
            ->withCount([
                'statsDownloads as downloads_count',
                'views as views_count',
            ])
            ->withAvg('ratings as rating_avg', 'rating')
            ->orderByDesc(DB::raw('COALESCE(weekly_sales_amount, 0)'))
            ->orderByDesc('downloads_count')
            ->orderByDesc(DB::raw('COALESCE(rating_avg, 0)'))
            ->orderByDesc('views_count')
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * Подпись периода для письма и логов (7 суток до момента рассылки).
     */
    public function periodLabel(?Carbon $asOf = null): string
    {
        $tz = config('app.timezone', 'Europe/Moscow');
        $asOf = ($asOf ?? now())->timezone($tz);
        $periodEnd = $asOf->copy()->subDay()->endOfDay();
        $periodStart = $asOf->copy()->subDays(7)->startOfDay();

        return $periodStart->format('d.m').' — '.$periodEnd->format('d.m.Y');
    }

    public function cacheKeyForWeek(?Carbon $asOf = null): string
    {
        $tz = config('app.timezone', 'Europe/Moscow');
        $asOf = ($asOf ?? now())->timezone($tz);

        return 'weekly_best_watchface_sent:'.$asOf->format('o-\WW');
    }
}
