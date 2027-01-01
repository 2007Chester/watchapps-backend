<?php

namespace App\Http\Controllers;

use App\Models\Favorite;
use App\Models\Watchface;
use App\Models\WatchfaceClick;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceInstallation;
use App\Models\WatchfaceRating;
use App\Models\WatchfaceSale;
use App\Models\WatchfaceView;
use App\Support\WatchfaceInstallAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class WatchfaceStatsController extends Controller
{
    /**
     * Логируем просмотр страницы циферблата.
     * Публичный эндпоинт, дергается с фронта при открытии страницы watchface.
     * Не логируем просмотры разработчика своего циферблата.
     */
    public function logView(Request $request, $id)
    {
        // Убедимся, что циферблат существует
        $watchface = Watchface::findOrFail($id);

        $user = $request->user() ?? $request->user('sanctum');
        if (WatchfaceInstallAccess::skipsPurchaseRequirement($user, $watchface)) {
            return response()->json(['ok' => true, 'skipped' => true]);
        }

        WatchfaceView::create([
            'watchface_id' => $watchface->id,
            'user_id' => $user?->id,
            'ip' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 2000),
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * Логируем клик по кнопке "Купить".
     * Не логируем клики разработчика своего циферблата.
     */
    public function logClick(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);

        $user = $request->user() ?? $request->user('sanctum');
        if (WatchfaceInstallAccess::skipsPurchaseRequirement($user, $watchface)) {
            return response()->json(['ok' => true, 'skipped' => true]);
        }

        WatchfaceClick::create([
            'watchface_id' => $watchface->id,
            'user_id' => $user?->id,
            'ip' => $request->ip(),
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * Статистика для Dev Console.
     * Только для разработчика, владельца циферблата (или админа, если так сделаем позже).
     *
     * GET /api/dev/watchfaces/{id}/stats?period=30d
     */
    public function stats(Request $request, $id)
    {
        $watchface = Watchface::with(['files.upload'])->findOrFail($id);

        // Проверяем, что текущий разработчик владеет этим watchface
        if ($watchface->developer_id !== $request->user()->id) {
            return response()->json([
                'error' => 'Unauthorized',
                'message' => 'Не авторизован',
            ], 403);
        }

        $period = $request->query('period', '30d');
        $platformFee = config('watchapps.platform_fee', 0.30);
        $netFactor = 1 - $platformFee;

        $days = match ($period) {
            '24h' => 1,
            '7d' => 7,
            '30d' => 30,
            '90d' => 90,
            'all' => 3650, // 10 лет — фактически "всё время"
            default => 30,
        };

        $from = Carbon::now()->subDays($days)->startOfDay();

        // Тотал
        $viewsCount = WatchfaceView::where('watchface_id', $watchface->id)
            ->where('created_at', '>=', $from)
            ->count();

        $clicksCount = WatchfaceClick::where('watchface_id', $watchface->id)
            ->where('created_at', '>=', $from)
            ->count();

        $salesCount = WatchfaceSale::active()->withoutAdminGrants()
            ->where('watchface_id', $watchface->id)
            ->where('created_at', '>=', $from)
            ->count();

        $downloadsCount = WatchfaceDownload::excludingBloggers()
            ->where('watchface_id', $watchface->id)
            ->where('created_at', '>=', $from)
            ->count()
            + WatchfaceInstallation::excludingBloggers()
                ->where('watchface_id', $watchface->id)
                ->where('status', 'installed')
                ->where('updated_at', '>=', $from)
                ->count();

        $revenue = WatchfaceSale::active()->withoutAdminGrants()
            ->where('watchface_id', $watchface->id)
            ->where('created_at', '>=', $from)
            ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as total', [$netFactor])
            ->value('total');

        $conversion = $clicksCount > 0
            ? $salesCount / $clicksCount
            : 0;

        // Рейтинг - средний рейтинг всех отзывов
        $ratings = WatchfaceRating::where('watchface_id', $watchface->id)->get();
        $ratingCount = $ratings->count();
        $rating = $ratingCount > 0
            ? round($ratings->avg('rating'), 1)
            : null;

        // Количество пользователей, у которых циферблат в избранном (общее количество, не зависит от периода)
        $favoritesCount = Favorite::where('watchface_id', $watchface->id)
            ->distinct('user_id')
            ->count('user_id');

        // Графики по дням
        $viewsByDay = WatchfaceView::where('watchface_id', $watchface->id)
            ->where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as cnt')
            ->groupBy('day')
            ->pluck('cnt', 'day');

        $clicksByDay = WatchfaceClick::where('watchface_id', $watchface->id)
            ->where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as cnt')
            ->groupBy('day')
            ->pluck('cnt', 'day');

        $salesByDay = WatchfaceSale::active()->withoutAdminGrants()
            ->where('watchface_id', $watchface->id)
            ->where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as cnt')
            ->groupBy('day')
            ->pluck('cnt', 'day');

        $downloadsByDay = WatchfaceDownload::excludingBloggers()
            ->where('watchface_id', $watchface->id)
            ->where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as cnt')
            ->groupBy('day')
            ->pluck('cnt', 'day');

        $installationsByDay = WatchfaceInstallation::excludingBloggers()
            ->where('watchface_id', $watchface->id)
            ->where('status', 'installed')
            ->where('updated_at', '>=', $from)
            ->selectRaw('DATE(updated_at) as day, COUNT(*) as cnt')
            ->groupBy('day')
            ->pluck('cnt', 'day');

        $revenueByDay = WatchfaceSale::active()->withoutAdminGrants()
            ->where('watchface_id', $watchface->id)
            ->where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as day, SUM(COALESCE(developer_revenue, price * '.number_format($netFactor, 4, '.', '').')) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        // Строим массив по каждому дню периода
        $chart = [];
        $cursor = $from->clone();
        $today = Carbon::now()->startOfDay();

        while ($cursor <= $today) {
            $day = $cursor->toDateString();

            $chart[$day] = [
                'views' => (int) ($viewsByDay[$day] ?? 0),
                'clicks' => (int) ($clicksByDay[$day] ?? 0),
                'sales' => (int) ($salesByDay[$day] ?? 0),
                'downloads' => (int) ($downloadsByDay[$day] ?? 0) + (int) ($installationsByDay[$day] ?? 0),
                'revenue' => (float) ($revenueByDay[$day] ?? 0),
            ];

            $cursor->addDay();
        }

        // Получаем иконку циферблата
        $iconFile = $watchface->files()
            ->where('type', 'icon')
            ->with('upload')
            ->orderByDesc('id')
            ->first();

        // Получаем URL иконки
        $iconUrl = null;
        if ($iconFile && $iconFile->upload) {
            // Используем метод getUrlAttribute из WatchfaceFile
            $iconUrl = $iconFile->url;
        }

        return response()->json([
            'watchface' => [
                'id' => $watchface->id,
                'title' => $watchface->title,
                'icon' => $iconUrl,
            ],
            'views' => $viewsCount,
            'clicks' => $clicksCount,
            'sales' => $salesCount,
            'downloads' => $downloadsCount,
            'revenue' => (float) ($revenue ?? 0),
            'conversion' => $conversion,
            'rating' => $rating,
            'rating_count' => $ratingCount,
            'favorites' => $favoritesCount,
            'chart' => $chart,
        ]);
    }
}
