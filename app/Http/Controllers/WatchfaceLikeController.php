<?php

namespace App\Http\Controllers;

use App\Models\Watchface;
use App\Models\WatchfaceLike;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WatchfaceLikeController extends Controller
{
    /**
     * Поставить лайк циферблату.
     * POST /api/watchfaces/{id}/like
     */
    public function store(Request $request, $id)
    {
        $user = $request->user();
        $watchface = Watchface::findOrFail($id);

        $existing = WatchfaceLike::where('user_id', $user->id)
            ->where('watchface_id', $watchface->id)
            ->first();

        if ($existing) {
            return response()->json([
                'message' => 'Лайк уже поставлен',
                'liked' => true,
                'likes_count' => $this->likesCount($watchface->id),
            ], 200);
        }

        WatchfaceLike::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
        ]);

        return response()->json([
            'message' => 'Лайк поставлен',
            'liked' => true,
            'likes_count' => $this->likesCount($watchface->id),
        ], 201);
    }

    /**
     * Снять лайк с циферблата.
     * DELETE /api/watchfaces/{id}/like
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $watchface = Watchface::findOrFail($id);

        $like = WatchfaceLike::where('user_id', $user->id)
            ->where('watchface_id', $watchface->id)
            ->first();

        if (! $like) {
            return response()->json([
                'message' => 'Лайк не найден',
                'liked' => false,
                'likes_count' => $this->likesCount($watchface->id),
            ], 404);
        }

        $like->delete();

        return response()->json([
            'message' => 'Лайк снят',
            'liked' => false,
            'likes_count' => $this->likesCount($watchface->id),
        ], 200);
    }

    /**
     * Переключить лайк (поставить/снять).
     * POST /api/watchfaces/{id}/like/toggle
     */
    public function toggle(Request $request, $id)
    {
        $user = $request->user();
        $watchface = Watchface::findOrFail($id);

        $like = WatchfaceLike::where('user_id', $user->id)
            ->where('watchface_id', $watchface->id)
            ->first();

        if ($like) {
            $like->delete();

            return response()->json([
                'message' => 'Лайк снят',
                'liked' => false,
                'likes_count' => $this->likesCount($watchface->id),
            ], 200);
        }

        WatchfaceLike::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
        ]);

        return response()->json([
            'message' => 'Лайк поставлен',
            'liked' => true,
            'likes_count' => $this->likesCount($watchface->id),
        ], 201);
    }

    /**
     * Статус лайка текущего пользователя + счётчик.
     * GET /api/watchfaces/{id}/like (auth)
     */
    public function check(Request $request, $id)
    {
        $user = $request->user();
        $watchface = Watchface::findOrFail($id);

        $liked = WatchfaceLike::where('user_id', $user->id)
            ->where('watchface_id', $watchface->id)
            ->exists();

        return response()->json([
            'liked' => $liked,
            'likes_count' => $this->likesCount($watchface->id),
        ]);
    }

    /**
     * Публичный счётчик лайков (и liked, если есть Sanctum-токен).
     * GET /api/watchfaces/{id}/likes
     */
    public function count(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);
        $user = $request->user() ?? Auth::guard('sanctum')->user();

        $payload = [
            'likes_count' => $this->likesCount($watchface->id),
        ];

        if ($user) {
            $payload['liked'] = WatchfaceLike::where('user_id', $user->id)
                ->where('watchface_id', $watchface->id)
                ->exists();
        }

        return response()->json($payload);
    }

    private function likesCount(int $watchfaceId): int
    {
        return (int) WatchfaceLike::where('watchface_id', $watchfaceId)->count();
    }
}
