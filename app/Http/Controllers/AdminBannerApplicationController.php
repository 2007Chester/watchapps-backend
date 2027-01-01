<?php

namespace App\Http\Controllers;

use App\Models\BannerWatchfaceApplication;
use App\Services\BannerApplicationModerationService;
use Illuminate\Http\Request;

class AdminBannerApplicationController extends Controller
{
    public function __construct(private BannerApplicationModerationService $moderation) {}

    /**
     * GET /api/admin/banner-applications
     */
    public function index(Request $request)
    {
        $status = $request->query('status', BannerWatchfaceApplication::STATUS_PENDING);
        $query = BannerWatchfaceApplication::query()
            ->with([
                'banner:id,title,slug,slot,is_active',
                'watchface:id,title,slug,developer_id',
                'developer:id,name,email,brand_name',
            ])
            ->orderByDesc('id');

        if (in_array($status, [
            BannerWatchfaceApplication::STATUS_PENDING,
            BannerWatchfaceApplication::STATUS_APPROVED,
            BannerWatchfaceApplication::STATUS_REJECTED,
        ], true)) {
            $query->where('status', $status);
        }

        $items = $query->paginate(min(50, max(1, (int) $request->query('per_page', 30))));

        $counts = [
            'pending' => BannerWatchfaceApplication::where('status', BannerWatchfaceApplication::STATUS_PENDING)->count(),
            'approved' => BannerWatchfaceApplication::where('status', BannerWatchfaceApplication::STATUS_APPROVED)->count(),
            'rejected' => BannerWatchfaceApplication::where('status', BannerWatchfaceApplication::STATUS_REJECTED)->count(),
        ];

        return response()->json([
            'data' => collect($items->items())->map(fn (BannerWatchfaceApplication $app) => $this->format($app)),
            'counts' => $counts,
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    /**
     * POST /api/admin/banner-applications/{id}/approve
     */
    public function approve(Request $request, int $id)
    {
        $application = BannerWatchfaceApplication::findOrFail($id);
        $result = $this->moderation->approve($application, $request->user());

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'application' => isset($result['application']) ? $this->format($result['application']) : null,
        ], $result['ok'] ? 200 : 422);
    }

    /**
     * POST /api/admin/banner-applications/{id}/reject
     */
    public function reject(Request $request, int $id)
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $application = BannerWatchfaceApplication::findOrFail($id);
        $result = $this->moderation->reject(
            $application,
            $request->user(),
            $validated['reason'] ?? null
        );

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'application' => isset($result['application']) ? $this->format($result['application']) : null,
        ], $result['ok'] ? 200 : 422);
    }

    private function format(BannerWatchfaceApplication $application): array
    {
        return [
            'id' => $application->id,
            'status' => $application->status,
            'message' => $application->message,
            'admin_comment' => $application->admin_comment,
            'moderated_at' => optional($application->moderated_at)?->toIso8601String(),
            'created_at' => optional($application->created_at)?->toIso8601String(),
            'banner' => $application->banner ? [
                'id' => $application->banner->id,
                'title' => $application->banner->title,
                'slug' => $application->banner->slug,
                'slot' => $application->banner->slot,
                'is_active' => (bool) $application->banner->is_active,
            ] : null,
            'watchface' => $application->watchface ? [
                'id' => $application->watchface->id,
                'title' => $application->watchface->title,
                'slug' => $application->watchface->slug,
            ] : null,
            'developer' => $application->developer ? [
                'id' => $application->developer->id,
                'name' => $application->developer->name,
                'email' => $application->developer->email,
                'brand_name' => $application->developer->brand_name,
            ] : null,
        ];
    }
}
