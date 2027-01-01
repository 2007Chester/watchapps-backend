<?php

namespace App\Http\Controllers;

use App\Models\Watchface;
use App\Models\WatchfaceRating;
use App\Models\WatchfaceRatingComplaint;
use App\Services\SalesMaxBot;
use App\Services\TelegramBotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class DeveloperReviewsController extends Controller
{
    /**
     * Получить все отзывы на приложения разработчика
     * GET /api/dev/reviews?watchface_id=1
     */
    public function index(Request $request)
    {
        $developerId = $request->user()->id;

        $watchfaceIds = Watchface::where('developer_id', $developerId)
            ->pluck('id');

        $query = WatchfaceRating::whereIn('watchface_id', $watchfaceIds)
            ->with(['watchface:id,title,slug', 'user:id,name,email', 'reply.developer:id,name', 'complaint'])
            ->orderBy('created_at', 'desc');

        if ($request->has('watchface_id')) {
            $watchfaceId = (int) $request->query('watchface_id');
            if ($watchfaceIds->contains($watchfaceId)) {
                $query->where('watchface_id', $watchfaceId);
            }
        }

        $ratings = $query->get()->map(fn ($rating) => $this->transformReview($rating));

        $resolvedComplaints = WatchfaceRatingComplaint::where('developer_id', $developerId)
            ->whereIn('status', [
                WatchfaceRatingComplaint::STATUS_APPROVED,
                WatchfaceRatingComplaint::STATUS_REJECTED,
            ])
            ->whereNull('rating_id')
            ->with(['watchface:id,title,slug'])
            ->orderByDesc('resolved_at')
            ->limit(50)
            ->get()
            ->map(fn ($complaint) => $this->transformResolvedComplaint($complaint));

        $totalReviews = $ratings->count();
        $averageRating = $ratings->count() > 0
            ? round($ratings->avg('rating'), 1)
            : null;

        $ratingDistribution = [];
        for ($i = 5; $i >= 1; $i--) {
            $ratingDistribution[$i] = $ratings->where('rating', $i)->count();
        }

        return response()->json([
            'reviews' => $ratings,
            'resolved_complaints' => $resolvedComplaints,
            'statistics' => [
                'total_reviews' => $totalReviews,
                'average_rating' => $averageRating,
                'rating_distribution' => $ratingDistribution,
            ],
        ]);
    }

    /**
     * Пожаловаться на отзыв
     * POST /api/dev/reviews/{ratingId}/complaint
     */
    public function storeComplaint(Request $request, int $ratingId)
    {
        $developerId = $request->user()->id;

        $rating = WatchfaceRating::with(['watchface', 'user:id,name'])
            ->findOrFail($ratingId);

        if ((int) $rating->watchface->developer_id !== $developerId) {
            return response()->json([
                'error' => 'Unauthorized',
                'message' => 'Не авторизован',
            ], 403);
        }

        $existingComplaint = WatchfaceRatingComplaint::where('rating_id', $rating->id)
            ->where('developer_id', $developerId)
            ->first();

        if ($existingComplaint) {
            return response()->json([
                'error' => 'complaint_exists',
                'message' => 'Жалоба на этот отзыв уже отправлена',
                'complaint' => $this->transformComplaintForDeveloper($existingComplaint),
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|min:10|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'message' => 'Ошибка валидации',
                'errors' => $validator->errors(),
            ], 422);
        }

        $complaint = WatchfaceRatingComplaint::create([
            'rating_id' => $rating->id,
            'watchface_id' => $rating->watchface_id,
            'developer_id' => $developerId,
            'reason' => $request->input('reason'),
            'review_rating' => $rating->rating,
            'review_comment' => $rating->comment,
            'review_user_name' => $rating->user?->name,
            'status' => WatchfaceRatingComplaint::STATUS_PENDING,
        ]);

        try {
            app(TelegramBotService::class)->notifyReviewComplaint($complaint);
        } catch (\Throwable $e) {
            Log::warning('Review complaint Telegram notify failed', [
                'complaint_id' => $complaint->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            app(SalesMaxBot::class)->notifyReviewComplaint($complaint);
        } catch (\Throwable $e) {
            Log::warning('Review complaint MAX notify failed', [
                'complaint_id' => $complaint->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Жалоба отправлена администратору',
            'complaint' => $this->transformComplaintForDeveloper($complaint),
        ], 201);
    }

    private function transformReview(WatchfaceRating $rating): array
    {
        return [
            'id' => $rating->id,
            'watchface' => [
                'id' => $rating->watchface->id,
                'title' => $rating->watchface->title,
                'slug' => $rating->watchface->slug,
            ],
            'rating' => $rating->rating,
            'comment' => $rating->comment,
            'user' => $rating->user ? [
                'id' => $rating->user->id,
                'name' => $rating->user->name,
                'email' => $rating->user->email,
            ] : null,
            'created_at' => $rating->created_at->format('Y-m-d H:i:s'),
            'created_at_human' => $rating->created_at->diffForHumans(),
            'reply' => $rating->reply ? [
                'id' => $rating->reply->id,
                'reply' => $rating->reply->reply,
                'developer' => $rating->reply->developer ? [
                    'id' => $rating->reply->developer->id,
                    'name' => $rating->reply->developer->name,
                ] : null,
                'created_at' => $rating->reply->created_at->format('Y-m-d H:i:s'),
                'created_at_human' => $rating->reply->created_at->diffForHumans(),
            ] : null,
            'complaint' => $rating->complaint
                ? $this->transformComplaintForDeveloper($rating->complaint)
                : null,
        ];
    }

    private function transformComplaintForDeveloper(WatchfaceRatingComplaint $complaint): array
    {
        return [
            'id' => $complaint->id,
            'status' => $complaint->status,
            'reason' => $complaint->reason,
            'admin_comment' => $complaint->admin_comment,
            'created_at' => $complaint->created_at->format('Y-m-d H:i:s'),
            'created_at_human' => $complaint->created_at->diffForHumans(),
            'resolved_at' => $complaint->resolved_at?->format('Y-m-d H:i:s'),
            'resolved_at_human' => $complaint->resolved_at?->diffForHumans(),
        ];
    }

    private function transformResolvedComplaint(WatchfaceRatingComplaint $complaint): array
    {
        return [
            'id' => $complaint->id,
            'status' => $complaint->status,
            'reason' => $complaint->reason,
            'admin_comment' => $complaint->admin_comment,
            'review_rating' => $complaint->review_rating,
            'review_comment' => $complaint->review_comment,
            'review_user_name' => $complaint->review_user_name,
            'resolved_at' => $complaint->resolved_at?->format('Y-m-d H:i:s'),
            'resolved_at_human' => $complaint->resolved_at?->diffForHumans(),
            'watchface' => $complaint->watchface ? [
                'id' => $complaint->watchface->id,
                'title' => $complaint->watchface->title,
                'slug' => $complaint->watchface->slug,
            ] : null,
        ];
    }
}
