<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\Showcase;
use App\Services\ShowcaseModerationService;
use Illuminate\Http\Request;

class AdminShowcaseController extends Controller
{
    public const HOMEPAGE_SETTING_KEY = 'homepage_showcases_enabled';

    public function __construct(private ShowcaseModerationService $moderation) {}

    /**
     * GET /api/admin/showcases/settings
     */
    public function settings()
    {
        return response()->json([
            'homepage_enabled' => $this->homepageEnabled(),
        ]);
    }

    /**
     * PUT /api/admin/showcases/settings
     * body: { homepage_enabled: bool }
     */
    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'homepage_enabled' => 'required|boolean',
        ]);

        AppSetting::setValue(
            self::HOMEPAGE_SETTING_KEY,
            $data['homepage_enabled'] ? 'true' : 'false'
        );

        return response()->json([
            'ok' => true,
            'homepage_enabled' => $this->homepageEnabled(),
        ]);
    }

    public static function homepageEnabled(): bool
    {
        $raw = AppSetting::getValue(self::HOMEPAGE_SETTING_KEY, 'true');

        return ! in_array(strtolower((string) $raw), ['0', 'false', 'off', 'no'], true);
    }

    /**
     * GET /api/admin/showcases?status=pending|approved|rejected&page=
     */
    public function index(Request $request)
    {
        $perPage = min(max(1, (int) $request->query('per_page', 20)), 100);
        $status = (string) $request->query('status', '');

        $query = Showcase::query()
            ->with([
                'user:id,name,email',
                'watchface:id,title,slug',
                'upload',
                'moderator:id,name',
            ])
            ->orderByDesc('id');

        if (in_array($status, [
            Showcase::STATUS_PENDING,
            Showcase::STATUS_APPROVED,
            Showcase::STATUS_REJECTED,
        ], true)) {
            $query->where('status', $status);
        }

        $paginator = $query->paginate($perPage);
        $items = $paginator->getCollection()->map(
            fn (Showcase $s) => $this->serialize($s, $request)
        );

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'counts' => [
                'pending' => Showcase::query()->where('status', Showcase::STATUS_PENDING)->count(),
                'approved' => Showcase::query()->where('status', Showcase::STATUS_APPROVED)->count(),
                'rejected' => Showcase::query()->where('status', Showcase::STATUS_REJECTED)->count(),
                'all' => Showcase::query()->count(),
            ],
            'settings' => [
                'homepage_enabled' => self::homepageEnabled(),
            ],
        ]);
    }

    /**
     * POST /api/admin/showcases/{id}/approve
     */
    public function approve(Request $request, int $id)
    {
        $showcase = Showcase::findOrFail($id);
        $result = $this->moderation->approve($showcase, $request->user());

        return response()->json([
            'ok' => $result['ok'],
            'message' => $result['message'],
            'showcase' => isset($result['showcase'])
                ? $this->serialize($result['showcase']->loadMissing(['user:id,name,email', 'watchface:id,title,slug', 'upload', 'moderator:id,name']), $request)
                : null,
        ], $result['ok'] ? 200 : 422);
    }

    /**
     * POST /api/admin/showcases/{id}/reject
     * body: { reason?: string }
     */
    public function reject(Request $request, int $id)
    {
        $data = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $showcase = Showcase::findOrFail($id);
        $result = $this->moderation->reject(
            $showcase,
            $request->user(),
            $data['reason'] ?? null
        );

        return response()->json([
            'ok' => $result['ok'],
            'message' => $result['message'],
            'showcase' => isset($result['showcase'])
                ? $this->serialize($result['showcase']->loadMissing(['user:id,name,email', 'watchface:id,title,slug', 'upload', 'moderator:id,name']), $request)
                : null,
        ], $result['ok'] ? 200 : 422);
    }

    /**
     * DELETE /api/admin/showcases/{id}
     */
    public function destroy(int $id)
    {
        $showcase = Showcase::findOrFail($id);
        $showcase->delete();

        return response()->json([
            'ok' => true,
            'message' => 'Обзор удалён',
        ]);
    }

    private function serialize(Showcase $showcase, Request $request): array
    {
        $upload = $showcase->upload;
        $filename = $upload
            ? ($upload->optimized_filename ?: $upload->filename)
            : null;
        $thumb = $upload?->thumbnail_filename;

        return [
            'id' => $showcase->id,
            'caption' => $showcase->caption,
            'status' => $showcase->status,
            'rejection_reason' => $showcase->rejection_reason,
            'likes_count' => (int) $showcase->likes_count,
            'comments_count' => (int) $showcase->comments_count,
            'views_count' => (int) $showcase->views_count,
            'media_type' => $showcase->isVideo() ? 'video' : 'image',
            'media_url' => $filename ? $this->uploadUrl($filename, $request) : null,
            'thumbnail_url' => $thumb
                ? $this->uploadUrl($thumb, $request)
                : ($filename && ! $showcase->isVideo() ? $this->uploadUrl($filename, $request) : null),
            'created_at' => optional($showcase->created_at)?->toIso8601String(),
            'moderated_at' => optional($showcase->moderated_at)?->toIso8601String(),
            'user' => [
                'id' => $showcase->user?->id,
                'name' => $showcase->user?->name,
                'email' => $showcase->user?->email,
            ],
            'watchface' => [
                'id' => $showcase->watchface?->id,
                'title' => $showcase->watchface?->title,
                'slug' => $showcase->watchface?->slug,
            ],
            'moderator' => $showcase->moderator ? [
                'id' => $showcase->moderator->id,
                'name' => $showcase->moderator->name,
            ] : null,
        ];
    }

    private function uploadUrl(string $filename, Request $request): string
    {
        $base = rtrim((string) (config('app.frontend_url') ?: config('app.url') ?: 'https://watchapps.ru'), '/');

        return $base.'/storage/uploads/'.$filename;
    }
}
