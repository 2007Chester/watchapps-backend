<?php

namespace App\Http\Controllers;

use App\Models\Favorite;
use App\Models\Watchface;
use App\Support\WatchfaceLocale;
use App\Support\WatchfacePricing;
use Illuminate\Http\Request;

class FavoriteController extends Controller
{
    /**
     * Получить все избранные циферблаты пользователя
     * GET /api/my/favorites
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $favorites = Favorite::where('user_id', $user->id)
            ->with(['watchface' => function ($query) {
                $query->where('status', 'published')
                    ->whereNull('banned_at')
                    ->whereHas('developer', function ($q) {
                        $q->whereNull('developer_banned_at');
                    })
                    ->with(['files.upload', 'categories', 'translations', 'prices'])
                    ->withAvg('ratings as rating_avg', 'rating')
                    ->withCount('ratings as rating_count');
            }])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($favorite) {
                if (! $favorite->watchface) {
                    return null;
                }

                return $this->formatWatchface($favorite->watchface);
            })
            ->filter(function ($watchface) {
                return $watchface !== null;
            })
            ->values();

        return response()->json($favorites);
    }

    /**
     * Добавить циферблат в избранное
     * POST /api/watchfaces/{id}/favorite
     */
    public function store(Request $request, $id)
    {
        $user = $request->user();
        $watchface = Watchface::findOrFail($id);

        // Проверяем, не добавлен ли уже в избранное
        $existing = Favorite::where('user_id', $user->id)
            ->where('watchface_id', $watchface->id)
            ->first();

        if ($existing) {
            return response()->json([
                'message' => 'Циферблат уже в избранном',
                'favorited' => true,
            ], 200);
        }

        Favorite::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
        ]);

        return response()->json([
            'message' => 'Циферблат добавлен в избранное',
            'favorited' => true,
        ], 201);
    }

    /**
     * Удалить циферблат из избранного
     * DELETE /api/watchfaces/{id}/favorite
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $watchface = Watchface::findOrFail($id);

        $favorite = Favorite::where('user_id', $user->id)
            ->where('watchface_id', $watchface->id)
            ->first();

        if (! $favorite) {
            return response()->json([
                'message' => 'Циферблат не найден в избранном',
                'favorited' => false,
            ], 404);
        }

        $favorite->delete();

        return response()->json([
            'message' => 'Циферблат удален из избранного',
            'favorited' => false,
        ], 200);
    }

    /**
     * Проверить, добавлен ли циферблат в избранное
     * GET /api/watchfaces/{id}/favorite
     */
    public function check(Request $request, $id)
    {
        $user = $request->user();
        $watchface = Watchface::findOrFail($id);

        $favorited = Favorite::where('user_id', $user->id)
            ->where('watchface_id', $watchface->id)
            ->exists();

        return response()->json([
            'favorited' => $favorited,
        ]);
    }

    /**
     * Форматирование циферблата для ответа (используем тот же формат, что и в PurchaseController)
     */
    private function formatWatchface($watchface)
    {
        if (! $watchface) {
            return null;
        }

        $watchface = $this->maskInactiveDiscount($watchface);
        $pricing = WatchfacePricing::resolve($watchface);

        // Получаем иконку
        $iconUrl = $this->getLatestFileUrl($watchface, 'icon');

        // Получаем баннер
        $bannerUrl = $this->getLatestFileUrl($watchface, 'banner');
        [$averageRating, $ratingCount] = $this->getRatingSummary($watchface);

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
            'rating_count' => $ratingCount,
            'status' => $watchface->status,
            'categories' => $watchface->categories->map(function ($category) {
                return [
                    'id' => $category->id,
                    'name' => $category->name,
                    'slug' => $category->slug,
                ];
            }),
        ];
    }

    /**
     * Возвращает последний загруженный файл указанного типа
     */
    private function getLatestFileUrl($watchface, string $type): ?string
    {
        $file = $watchface->files
            ->where('type', $type)
            ->sortByDesc('id')
            ->first();

        return $file ? $file->url : null;
    }

    /**
     * Скрываем будущие/истекшие скидки.
     */
    private function maskInactiveDiscount($watchface)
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

    private function getRatingSummary($watchface): array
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

        return [$average, $count !== null ? (int) $count : null];
    }
}
