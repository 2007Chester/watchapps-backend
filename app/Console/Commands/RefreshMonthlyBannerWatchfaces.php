<?php

namespace App\Console\Commands;

use App\Models\Banner;
use App\Models\WatchfaceSale;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RefreshMonthlyBannerWatchfaces extends Command
{
    protected $signature = 'watchapps:refresh-monthly-banner';

    protected $description = 'Обновляет подборку "Лучшие циферблаты месяца" и отправляет уведомления';

    private const BANNER_SLUG = 'lucsie-ciferblaty-mesiaca';

    public function __construct(private NotificationService $notificationService)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $banner = Banner::where('slug', self::BANNER_SLUG)->first();

        if (! $banner) {
            $this->error('Banner not found: '.self::BANNER_SLUG);

            return self::SUCCESS;
        }

        $now = Carbon::now(config('app.timezone'));
        $periodStart = $now->copy()->subMonthNoOverflow()->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();

        $platformFee = (float) config('watchapps.platform_fee', 0.30);
        $platformFee = max(0.0, min(1.0, $platformFee));
        $netFactor = 1 - $platformFee;

        $rows = WatchfaceSale::query()
            ->withoutAdminGrants()
            ->whereNotNull('watchface_sales.confirmed_at')
            ->whereNull('watchface_sales.refunded_at')
            ->whereBetween('watchface_sales.confirmed_at', [$periodStart, $periodEnd])
            ->join('watchfaces', 'watchfaces.id', '=', 'watchface_sales.watchface_id')
            ->join('users', 'users.id', '=', 'watchfaces.developer_id')
            ->where('watchfaces.status', 'published')
            ->whereNull('watchfaces.banned_at')
            ->whereNull('users.developer_banned_at')
            ->selectRaw('watchfaces.id as watchface_id, watchfaces.developer_id as developer_id')
            ->selectRaw('SUM(COALESCE(watchface_sales.developer_revenue, watchface_sales.price * ?)) as revenue', [$netFactor])
            ->groupBy('watchfaces.id', 'watchfaces.developer_id')
            ->orderByDesc('revenue')
            ->get();

        $byDeveloper = [];
        foreach ($rows as $row) {
            $byDeveloper[$row->developer_id][] = $row;
        }

        $selected = [];
        foreach ($byDeveloper as $developerRows) {
            $top = array_slice($developerRows, 0, 2);
            foreach ($top as $item) {
                $selected[] = $item;
            }
        }

        $selectedIds = collect($selected)->pluck('watchface_id')->unique()->values();

        DB::transaction(function () use ($banner, $selectedIds, $now) {
            $banner->watchfaces()->detach();

            $position = 0;
            foreach ($selectedIds as $watchfaceId) {
                $banner->watchfaces()->attach($watchfaceId, ['position' => $position]);
                $position++;
            }

            $banner->forceFill([
                'is_active' => true,
                'active_from' => $now,
                'active_until' => $now->copy()->addWeek(),
            ])->save();
        });

        $this->clearBannerCache($banner);
        $banner->load(['watchfaces.files.upload', 'watchfaces.developer']);

        $stats = $this->notificationService->notifyMonthlyBanner($banner, $periodStart);

        Log::info('Monthly banner updated', [
            'banner_id' => $banner->id,
            'watchfaces_count' => $selectedIds->count(),
            'period' => $periodStart->format('Y-m'),
            'notification_stats' => $stats,
        ]);

        $this->info(sprintf(
            'Подборка обновлена (%d циферблатов). Push: %d, email: %d, Telegram: %s, MAX: %s',
            $selectedIds->count(),
            $stats['push_tokens'] ?? 0,
            $stats['email_sent'] ?? 0,
            ($stats['telegram_sent'] ?? false) ? 'ok' : ($stats['telegram_error'] ?? 'нет'),
            ($stats['max_sent'] ?? false) ? 'ok' : ($stats['max_error'] ?? 'нет')
        ));

        return self::SUCCESS;
    }

    private function clearBannerCache(Banner $banner): void
    {
        $hosts = ['watchapps.ru', 'dev.watchapps.ru'];
        foreach ($hosts as $host) {
            $bannerKey = $this->cacheKey('banner', $host, ['slug' => $banner->slug]);
            $bannersKey = $this->cacheKey('banners', $host);
            Cache::forget($bannerKey);
            Cache::forget($bannersKey);
        }
    }

    private function cacheKey(string $prefix, string $host, array $extra = []): string
    {
        $params = array_filter(array_merge([
            'host' => $host,
        ], $extra), static fn ($value) => $value !== null && $value !== '');

        ksort($params);

        return 'banner:'.$prefix.':'.sha1(json_encode($params));
    }
}
