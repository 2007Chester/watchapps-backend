<?php

namespace App\Http\Controllers;

use App\Models\WatchfaceRating;
use App\Models\WatchfaceRatingComplaint;
use App\Services\ReviewComplaintModerationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AdminReviewComplaintController extends Controller
{
    /**
     * Список жалоб на отзывы
     * GET /api/admin/review-complaints?status=pending
     */
    public function index(Request $request)
    {
        $perPage = min($request->integer('per_page', 20), 100);
        $status = $request->query('status');

        $query = WatchfaceRatingComplaint::query()
            ->with([
                'watchface:id,title,slug',
                'developer:id,name,email,brand_name',
                'rating.user:id,name,email',
                'admin:id,name',
            ])
            ->orderByDesc('created_at');

        if (in_array($status, [
            WatchfaceRatingComplaint::STATUS_PENDING,
            WatchfaceRatingComplaint::STATUS_APPROVED,
            WatchfaceRatingComplaint::STATUS_REJECTED,
        ], true)) {
            $query->where('status', $status);
        }

        $complaints = $query->paginate($perPage);
        $complaints->getCollection()->transform(fn (WatchfaceRatingComplaint $complaint) => $this->transformComplaint($complaint));

        return response()->json([
            'data' => $complaints->items(),
            'meta' => [
                'current_page' => $complaints->currentPage(),
                'per_page' => $complaints->perPage(),
                'total' => $complaints->total(),
                'last_page' => $complaints->lastPage(),
            ],
            'counts' => [
                'pending' => WatchfaceRatingComplaint::where('status', WatchfaceRatingComplaint::STATUS_PENDING)->count(),
            ],
        ]);
    }

    /**
     * Рассмотреть жалобу
     * POST /api/admin/review-complaints/{id}/resolve
     */
    public function resolve(Request $request, int $id)
    {
        $complaint = WatchfaceRatingComplaint::findOrFail($id);

        if ($complaint->status !== WatchfaceRatingComplaint::STATUS_PENDING) {
            return response()->json([
                'error' => 'already_resolved',
                'message' => 'Жалоба уже рассмотрена',
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'admin_comment' => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'message' => 'Ошибка валидации',
                'errors' => $validator->errors(),
            ], 422);
        }

        $action = $request->input('action');
        $adminComment = $request->input('admin_comment');
        $moderation = app(ReviewComplaintModerationService::class);
        $result = $action === 'approve'
            ? $moderation->approve($complaint, $request->user(), $adminComment)
            : $moderation->reject($complaint, $request->user(), $adminComment);

        if (! $result['ok']) {
            return response()->json([
                'error' => 'already_resolved',
                'message' => $result['message'],
            ], 422);
        }

        $complaint = $result['complaint'] ?? $complaint;
        $complaint->load([
            'watchface:id,title,slug',
            'developer:id,name,email,brand_name',
            'rating.user:id,name,email',
            'admin:id,name',
        ]);

        return response()->json([
            'success' => true,
            'message' => $action === 'approve' ? 'Отзыв удалён' : 'Жалоба отклонена',
            'complaint' => $this->transformComplaint($complaint->fresh()),
        ]);
    }

    /**
     * Удалить отзыв напрямую (без жалобы)
     * DELETE /api/admin/ratings/{ratingId}
     */
    public function destroyRating(int $ratingId)
    {
        $rating = WatchfaceRating::findOrFail($ratingId);
        $rating->delete();

        return response()->json([
            'success' => true,
            'message' => 'Отзыв удалён',
        ]);
    }

    private function transformComplaint(WatchfaceRatingComplaint $complaint): array
    {
        $rating = $complaint->rating;

        return [
            'id' => $complaint->id,
            'status' => $complaint->status,
            'reason' => $complaint->reason,
            'admin_comment' => $complaint->admin_comment,
            'created_at' => $complaint->created_at->format('Y-m-d H:i:s'),
            'created_at_human' => $complaint->created_at->diffForHumans(),
            'resolved_at' => $complaint->resolved_at?->format('Y-m-d H:i:s'),
            'resolved_at_human' => $complaint->resolved_at?->diffForHumans(),
            'watchface' => $complaint->watchface ? [
                'id' => $complaint->watchface->id,
                'title' => $complaint->watchface->title,
                'slug' => $complaint->watchface->slug,
            ] : null,
            'developer' => $complaint->developer ? [
                'id' => $complaint->developer->id,
                'name' => $complaint->developer->name,
                'email' => $complaint->developer->email,
                'brand_name' => $complaint->developer->brand_name,
            ] : null,
            'admin' => $complaint->admin ? [
                'id' => $complaint->admin->id,
                'name' => $complaint->admin->name,
            ] : null,
            'review' => [
                'id' => $rating?->id,
                'rating' => $rating?->rating ?? $complaint->review_rating,
                'comment' => $rating?->comment ?? $complaint->review_comment,
                'user' => $rating?->user ? [
                    'id' => $rating->user->id,
                    'name' => $rating->user->name,
                    'email' => $rating->user->email,
                ] : [
                    'name' => $complaint->review_user_name,
                ],
                'deleted' => $rating === null,
            ],
        ];
    }
}
