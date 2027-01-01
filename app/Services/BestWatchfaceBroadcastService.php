<?php

namespace App\Services;

use App\Models\Watchface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class BestWatchfaceBroadcastService
{
    public function __construct(
        private WeeklyBestWatchfaceService $weeklyBestService,
        private MonthlyBestWatchfaceService $monthlyBestService,
        private NotificationService $notificationService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function sendWeekly(bool $force = false): array
    {
        $now = Carbon::now(config('app.timezone', 'Europe/Moscow'));
        $cacheKey = $this->weeklyBestService->cacheKeyForWeek($now);

        if (! $force && Cache::has($cacheKey)) {
            return [
                'success' => false,
                'already_sent' => true,
                'message' => 'Рассылка за эту неделю уже выполнена. Включите «Повторить», чтобы отправить снова.',
                'cache_key' => $cacheKey,
            ];
        }

        $watchface = $this->weeklyBestService->findForLastSevenDays($now);
        if (! $watchface || ! $watchface->developer) {
            return [
                'success' => false,
                'message' => 'Не найден опубликованный циферблат для рассылки.',
            ];
        }

        $periodLabel = $this->weeklyBestService->periodLabel($now);
        $stats = $this->notificationService->notifyWeeklyBestWatchface($watchface, $periodLabel);

        if ($stats['skipped_no_image'] ?? false) {
            return [
                'success' => false,
                'message' => 'У циферблата нет push-картинки или иконки — рассылка не отправлена.',
                'period_label' => $periodLabel,
                'watchface' => $this->formatWatchface($watchface),
                'stats' => $stats,
            ];
        }

        Cache::put($cacheKey, [
            'watchface_id' => $watchface->id,
            'sent_at' => $now->toIso8601String(),
            'stats' => $stats,
            'source' => $force ? 'manual_force' : 'scheduled',
        ], $now->copy()->addDays(8));

        Log::info('Weekly best watchface broadcast completed', [
            'watchface_id' => $watchface->id,
            'period' => $periodLabel,
            'force' => $force,
            'stats' => $stats,
        ]);

        return [
            'success' => true,
            'period_label' => $periodLabel,
            'watchface' => $this->formatWatchface($watchface),
            'stats' => $stats,
            'forced' => $force,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function sendMonthly(bool $force = false): array
    {
        $now = Carbon::now(config('app.timezone', 'Europe/Moscow'));
        $cacheKey = $this->monthlyBestService->cacheKeyForMonth($now);

        if (! $force && Cache::has($cacheKey)) {
            return [
                'success' => false,
                'already_sent' => true,
                'message' => 'Рассылка за этот месяц уже выполнена. Включите «Повторить», чтобы отправить снова.',
                'cache_key' => $cacheKey,
            ];
        }

        $watchface = $this->monthlyBestService->findForPreviousMonth($now);
        if (! $watchface || ! $watchface->developer) {
            return [
                'success' => false,
                'message' => 'Не найден опубликованный циферблат для рассылки.',
            ];
        }

        $periodLabel = $this->monthlyBestService->periodLabel($now);
        $stats = $this->notificationService->notifyMonthlyBestWatchface($watchface, $periodLabel);

        if ($stats['skipped_no_image'] ?? false) {
            return [
                'success' => false,
                'message' => 'У циферблата нет push-картинки или иконки — рассылка не отправлена.',
                'period_label' => $periodLabel,
                'watchface' => $this->formatWatchface($watchface),
                'stats' => $stats,
            ];
        }

        Cache::put($cacheKey, [
            'watchface_id' => $watchface->id,
            'sent_at' => $now->toIso8601String(),
            'stats' => $stats,
            'source' => $force ? 'manual_force' : 'scheduled',
        ], $now->copy()->addDays(40));

        Log::info('Monthly best watchface broadcast completed', [
            'watchface_id' => $watchface->id,
            'period' => $periodLabel,
            'force' => $force,
            'stats' => $stats,
        ]);

        return [
            'success' => true,
            'period_label' => $periodLabel,
            'watchface' => $this->formatWatchface($watchface),
            'stats' => $stats,
            'forced' => $force,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatWatchface(Watchface $watchface): array
    {
        $watchface->loadMissing(['files.upload', 'developer', 'translations']);

        return [
            'id' => $watchface->id,
            'title' => \App\Support\WatchfaceLocale::localizedTitle($watchface),
            'slug' => $watchface->slug,
            'developer_name' => $watchface->developer?->brand_name
                ?? $watchface->developer?->name,
        ];
    }
}
