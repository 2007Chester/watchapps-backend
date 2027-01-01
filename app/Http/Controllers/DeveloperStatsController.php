<?php

namespace App\Http\Controllers;

use App\Models\Subscription;
use App\Models\Watchface;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceInstallation;
use App\Models\WatchfaceRating;
use App\Models\WatchfaceSale;
use App\Models\WatchfaceView;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DeveloperStatsController extends Controller
{
    /**
     * Общая статистика разработчика
     * GET /api/dev/statistics?month=2025-12
     */
    public function index(Request $request)
    {
        $developerId = $request->user()->id;
        $platformFee = config('watchapps.platform_fee', 0.30); // комиссия платформы
        $netFactor = 1 - $platformFee;

        // Параметры периода (по умолчанию текущий месяц)
        $month = $request->query('month');
        if ($month) {
            $startDate = Carbon::parse($month.'-01')->startOfMonth();
            $endDate = $startDate->copy()->endOfMonth();
        } else {
            $startDate = Carbon::now()->startOfMonth();
            $endDate = Carbon::now()->endOfMonth();
        }

        // Получаем все циферблаты разработчика
        $watchfaceIds = Watchface::where('developer_id', $developerId)->pluck('id');
        $paidWatchfaceIds = Watchface::where('developer_id', $developerId)
            ->where('is_free', false)
            ->pluck('id');
        $freeWatchfaceIds = Watchface::where('developer_id', $developerId)
            ->where('is_free', true)
            ->pluck('id');

        // Месячный доход (сумма всех подтвержденных продаж за период)
        $monthlyRevenue = (float) WatchfaceSale::active()->withoutAdminGrants()
            ->whereIn('watchface_id', $watchfaceIds)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as total', [$netFactor])
            ->value('total');

        // Общее количество платных продаж за месяц
        $monthlySales = WatchfaceSale::active()->withoutAdminGrants()
            ->whereIn('watchface_id', $paidWatchfaceIds)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->count();

        // Общее количество бесплатных установок за месяц (скачивания + установки на устройстве)
        $monthlyDownloads = WatchfaceDownload::excludingBloggers()
            ->whereIn('watchface_id', $freeWatchfaceIds)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->count()
            + WatchfaceInstallation::excludingBloggers()
                ->whereIn('watchface_id', $freeWatchfaceIds)
                ->where('status', 'installed')
                ->whereBetween('updated_at', [$startDate, $endDate])
                ->count();

        // Количество подписчиков (общее количество, не зависит от периода)
        $subscribersCount = Subscription::where('developer_id', $developerId)
            ->distinct('user_id')
            ->count('user_id');

        // Статистика по каждому циферблату
        $watchfacesStats = Watchface::where('developer_id', $developerId)
            ->with(['categories', 'files.upload'])
            ->get()
            ->map(function ($watchface) use ($startDate, $endDate, $netFactor) {
                $views = WatchfaceView::where('watchface_id', $watchface->id)
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->count();

                $sales = WatchfaceSale::active()->withoutAdminGrants()
                    ->where('watchface_id', $watchface->id)
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->count();

                $downloads = WatchfaceDownload::excludingBloggers()
                    ->where('watchface_id', $watchface->id)
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->count();

                $revenue = (float) WatchfaceSale::active()->withoutAdminGrants()
                    ->where('watchface_id', $watchface->id)
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as total', [$netFactor])
                    ->value('total');

                // Рейтинг - средний рейтинг всех отзывов
                $ratings = WatchfaceRating::where('watchface_id', $watchface->id)->get();
                $ratingCount = $ratings->count();
                $rating = $ratingCount > 0
                    ? round($ratings->avg('rating'), 1)
                    : null;

                // Получаем иконку циферблата
                $iconFile = $watchface->files()
                    ->where('type', 'icon')
                    ->orderByDesc('id')
                    ->first();

                $iconUrl = $iconFile ? $iconFile->url : null;

                return [
                    'id' => $watchface->id,
                    'title' => $watchface->title,
                    'slug' => $watchface->slug,
                    'price' => $watchface->price,
                    'is_free' => $watchface->is_free,
                    'status' => $watchface->status,
                    'icon' => $iconUrl,
                    'views' => $views,
                    'sales' => $sales,
                    'downloads' => $downloads,
                    'revenue' => $revenue,
                    'rating' => $rating,
                    'rating_count' => $ratingCount,
                ];
            })
            ->sortByDesc('revenue')
            ->values();

        // График по дням месяца
        $chart = [];
        $cursor = $startDate->copy();
        while ($cursor <= $endDate) {
            $day = $cursor->toDateString();

            $dayRevenue = WatchfaceSale::active()->withoutAdminGrants()
                ->whereIn('watchface_id', $watchfaceIds)
                ->whereDate('created_at', $day)
                ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as total', [$netFactor])
                ->value('total');

            $daySales = WatchfaceSale::active()->withoutAdminGrants()
                ->whereIn('watchface_id', $watchfaceIds)
                ->whereDate('created_at', $day)
                ->count();

            $dayDownloads = WatchfaceDownload::excludingBloggers()
                ->whereIn('watchface_id', $watchfaceIds)
                ->whereDate('created_at', $day)
                ->count();

            $dayPaidSales = WatchfaceSale::active()->withoutAdminGrants()
                ->whereIn('watchface_id', $paidWatchfaceIds)
                ->whereDate('created_at', $day)
                ->count();

            $dayFreeDownloads = WatchfaceDownload::excludingBloggers()
                ->whereIn('watchface_id', $freeWatchfaceIds)
                ->whereDate('created_at', $day)
                ->count()
                + WatchfaceInstallation::excludingBloggers()
                    ->whereIn('watchface_id', $freeWatchfaceIds)
                    ->where('status', 'installed')
                    ->whereDate('updated_at', $day)
                    ->count();

            $chart[$day] = [
                'revenue' => (float) ($dayRevenue ?? 0),
                'sales' => $daySales,
                'downloads' => $dayDownloads,
                'paid_sales' => $dayPaidSales,
                'free_downloads' => $dayFreeDownloads,
            ];

            $cursor->addDay();
        }

        return response()->json([
            'period' => [
                'start' => $startDate->toDateString(),
                'end' => $endDate->toDateString(),
                'month' => $startDate->format('Y-m'),
            ],
            'summary' => [
                'monthly_revenue' => (float) $monthlyRevenue,
                'monthly_sales' => $monthlySales,
                'monthly_downloads' => $monthlyDownloads,
                'subscribers_count' => $subscribersCount,
            ],
            'watchfaces' => $watchfacesStats,
            'chart' => $chart,
        ]);
    }
}
