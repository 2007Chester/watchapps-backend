<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceRating;
use App\Models\WatchfaceRatingReply;
use App\Models\WatchfaceSale;
use App\Services\NotificationService;
use App\Support\WatchfaceInstallAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class RatingController extends Controller
{
    public function __construct(private NotificationService $notificationService) {}

    /**
     * Проверяет, может ли пользователь оставить или изменить отзыв.
     * Новый отзыв — только при активной «покупке» (watchface_sales, как в «Мои покупки»)
     * или при факте скачивания пакета (watchface_downloads).
     * Уже оставленный отзыв можно редактировать, даже если правила доступа ужесточились.
     */
    private function canUserReview(?User $user, $watchface): bool
    {
        if ($user === null) {
            return false;
        }

        if (WatchfaceInstallAccess::isBlogger($user)) {
            return false;
        }

        $userId = $user->id;

        $hasExistingRating = WatchfaceRating::where('watchface_id', $watchface->id)
            ->where('user_id', $userId)
            ->exists();

        $hasPurchase = WatchfaceSale::active()
            ->where('watchface_id', $watchface->id)
            ->where('user_id', $userId)
            ->exists();

        $hasPurchaseBySlug = WatchfaceSale::active()
            ->where('user_id', $userId)
            ->whereHas('watchface', function ($q) use ($watchface) {
                $q->where('slug', $watchface->slug);
            })
            ->exists();

        $hasDownload = WatchfaceDownload::where('user_id', $userId)
            ->where('watchface_id', $watchface->id)
            ->exists();

        $hasDownloadBySlug = WatchfaceDownload::where('user_id', $userId)
            ->whereHas('watchface', function ($q) use ($watchface) {
                $q->where('slug', $watchface->slug);
            })
            ->exists();

        $eligible = $hasPurchase || $hasPurchaseBySlug || $hasDownload || $hasDownloadBySlug;

        return $eligible || $hasExistingRating;
    }

    /**
     * Получить отзывы для циферблата
     * GET /api/watchface/{id}/ratings
     */
    public function index(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);

        $ratings = WatchfaceRating::where('watchface_id', $watchface->id)
            ->with(['user:id,name,email', 'reply.developer:id,name'])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($rating) {
                return [
                    'id' => $rating->id,
                    'rating' => $rating->rating,
                    'comment' => $rating->comment,
                    'user' => $rating->user ? [
                        'id' => $rating->user->id,
                        'name' => $rating->user->name,
                    ] : null,
                    'created_at' => $rating->created_at->format('Y-m-d H:i:s'),
                    'reply' => $rating->reply ? [
                        'id' => $rating->reply->id,
                        'reply' => $rating->reply->reply,
                        'developer' => $rating->reply->developer ? [
                            'id' => $rating->reply->developer->id,
                            'name' => $rating->reply->developer->name,
                        ] : null,
                        'created_at' => $rating->reply->created_at->format('Y-m-d H:i:s'),
                    ] : null,
                ];
            });

        // Средний рейтинг
        $averageRating = WatchfaceRating::where('watchface_id', $watchface->id)
            ->avg('rating');

        $ratingCount = $ratings->count();

        // Проверяем, может ли текущий пользователь оставить отзыв (если авторизован)
        $canReview = false;
        $userRating = null;

        // Пытаемся получить пользователя из токена, даже если маршрут публичный
        $user = $request->user();
        if (! $user && $request->bearerToken()) {
            // Если токен передан, но user() не работает (публичный маршрут),
            // пытаемся получить пользователя через Sanctum
            try {
                $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken());
                if ($token) {
                    $user = $token->tokenable;
                }
            } catch (\Exception $e) {
                \Log::warning('RatingController::index - failed to get user from token', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        \Log::info('RatingController::index - checking access', [
            'watchface_id' => $watchface->id,
            'watchface_is_free' => $watchface->is_free,
            'watchface_price' => $watchface->price,
            'user_id' => $user ? $user->id : null,
            'user_authenticated' => $user !== null,
            'has_bearer_token' => $request->bearerToken() !== null,
        ]);

        if ($user) {
            $userId = $user->id;
            $canReview = $this->canUserReview($user, $watchface);

            \Log::info('RatingController::index - canUserReview result', [
                'watchface_id' => $watchface->id,
                'user_id' => $userId,
                'canReview' => $canReview,
            ]);

            $userRating = WatchfaceRating::where('watchface_id', $watchface->id)
                ->where('user_id', $userId)
                ->first();
        }

        return response()->json([
            'ratings' => $ratings,
            'average_rating' => $averageRating ? round($averageRating, 1) : null,
            'rating_count' => $ratingCount,
            'can_review' => $canReview,
            'user_rating' => $userRating ? [
                'id' => $userRating->id,
                'rating' => $userRating->rating,
                'comment' => $userRating->comment,
                'created_at' => $userRating->created_at->format('Y-m-d H:i:s'),
            ] : null,
        ]);
    }

    /**
     * Создать отзыв
     * POST /api/watchface/{id}/ratings
     */
    public function store(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);

        // Проверяем, что пользователь авторизован
        if (! $request->user()) {
            return response()->json([
                'error' => 'Unauthorized',
                'message' => 'Не авторизован',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'rating' => 'required|integer|min:1|max:5',
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $validator->after(function ($validator) use ($request) {
            $ratingValue = (int) $request->input('rating');
            if ($ratingValue >= 1 && $ratingValue < 5) {
                $trimmedComment = trim((string) ($request->input('comment') ?? ''));
                if (mb_strlen($trimmedComment) < 5) {
                    $validator->errors()->add(
                        'comment',
                        'Для оценки ниже 5 звёзд укажите комментарий не меньше 5 символов.'
                    );
                }
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'message' => $validator->errors()->first() ?: 'Ошибка валидации',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        if (WatchfaceInstallAccess::isBlogger($user)) {
            return response()->json([
                'error' => 'blogger_not_allowed',
                'message' => 'Блогеры не могут оставлять отзывы и оценки на циферблаты',
            ], 403);
        }

        $canReview = $this->canUserReview($user, $watchface);

        if (! $canReview) {
            return response()->json([
                'error' => 'not_purchased',
                'message' => 'Вы можете оставить отзыв только для циферблатов из раздела «Мои покупки»',
            ], 403);
        }

        $ratingValue = (int) $request->input('rating');
        $commentRaw = $request->input('comment');
        $comment = is_string($commentRaw) ? trim($commentRaw) : null;
        if ($comment === '') {
            $comment = null;
        }

        // Проверяем, не оставлял ли пользователь уже отзыв
        $existingRating = WatchfaceRating::where('watchface_id', $watchface->id)
            ->where('user_id', $request->user()->id)
            ->first();

        if ($existingRating) {
            // Обновляем существующий отзыв
            $existingRating->update([
                'rating' => $ratingValue,
                'comment' => $comment,
            ]);

            $this->notificationService->notifyDeveloperReview($existingRating->fresh(), true);

            return response()->json([
                'success' => true,
                'message' => 'Отзыв обновлен',
                'rating' => $existingRating->fresh()->load('user:id,name,email'),
            ]);
        }

        // Создаем новый отзыв
        $rating = WatchfaceRating::create([
            'watchface_id' => $watchface->id,
            'user_id' => $request->user()->id,
            'rating' => $ratingValue,
            'comment' => $comment,
            'ip' => $request->ip(),
        ]);

        $this->notificationService->notifyDeveloperReview($rating, false);

        return response()->json([
            'success' => true,
            'message' => 'Отзыв добавлен',
            'rating' => $rating->load('user:id,name,email'),
        ], 201);
    }

    /**
     * Удалить отзыв (только свой)
     * DELETE /api/watchface/{id}/ratings/{ratingId}
     */
    public function destroy(Request $request, $id, $ratingId)
    {
        $rating = WatchfaceRating::findOrFail($ratingId);

        // Проверяем, что это отзыв пользователя или администратор
        $watchface = Watchface::findOrFail($id);
        $user = $request->user();
        $isAdmin = $user && $user->primary_role === 'admin';

        if ($rating->user_id !== $user->id && ! $isAdmin) {
            return response()->json([
                'error' => 'Unauthorized',
                'message' => 'Не авторизован',
            ], 403);
        }

        $rating->delete();

        return response()->json([
            'success' => true,
            'message' => 'Отзыв удален',
        ]);
    }

    /**
     * Создать или обновить ответ разработчика на отзыв
     * POST /api/watchface/{id}/ratings/{ratingId}/reply
     */
    public function reply(Request $request, $id, $ratingId)
    {
        $watchface = Watchface::findOrFail($id);
        $rating = WatchfaceRating::findOrFail($ratingId);

        // Проверяем, что отзыв относится к этому циферблату
        if ($rating->watchface_id !== $watchface->id) {
            return response()->json([
                'error' => 'Rating not found for this watchface',
                'message' => 'Отзыв не найден для этого циферблата',
            ], 404);
        }

        // Проверяем, что пользователь - разработчик этого циферблата
        if ($watchface->developer_id !== $request->user()->id) {
            return response()->json([
                'error' => 'Unauthorized',
                'message' => 'Не авторизован',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'reply' => 'required|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'message' => 'Ошибка валидации',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Проверяем, есть ли уже ответ
        $existingReply = WatchfaceRatingReply::where('rating_id', $rating->id)
            ->where('developer_id', $request->user()->id)
            ->first();

        if ($existingReply) {
            // Обновляем существующий ответ
            $existingReply->update([
                'reply' => $request->reply,
            ]);

            $this->notificationService->notifyUserReviewReply($existingReply->fresh(), true);

            return response()->json([
                'success' => true,
                'message' => 'Ответ обновлен',
                'reply' => $existingReply->fresh()->load('developer:id,name'),
            ]);
        }

        // Создаем новый ответ
        $reply = WatchfaceRatingReply::create([
            'rating_id' => $rating->id,
            'developer_id' => $request->user()->id,
            'reply' => $request->reply,
        ]);

        $this->notificationService->notifyUserReviewReply($reply, false);

        return response()->json([
            'success' => true,
            'message' => 'Ответ добавлен',
            'reply' => $reply->load('developer:id,name'),
        ], 201);
    }

    /**
     * Удалить ответ на отзыв
     * DELETE /api/watchface/{id}/ratings/{ratingId}/reply
     */
    public function deleteReply(Request $request, $id, $ratingId)
    {
        $watchface = Watchface::findOrFail($id);
        $rating = WatchfaceRating::findOrFail($ratingId);

        // Проверяем, что пользователь - разработчик этого циферблата
        if ($watchface->developer_id !== $request->user()->id) {
            return response()->json([
                'error' => 'Unauthorized',
                'message' => 'Не авторизован',
            ], 403);
        }

        $reply = WatchfaceRatingReply::where('rating_id', $rating->id)
            ->where('developer_id', $request->user()->id)
            ->first();

        if (! $reply) {
            return response()->json([
                'error' => 'Reply not found',
                'message' => 'Ответ не найден',
            ], 404);
        }

        $reply->delete();

        return response()->json([
            'success' => true,
            'message' => 'Ответ удален',
        ]);
    }
}
