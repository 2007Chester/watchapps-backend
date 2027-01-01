<?php

namespace App\Http\Controllers;

use App\Models\Banner;
use App\Models\BannerWatchfaceApplication;
use App\Models\Watchface;
use App\Services\BannerApplicationEligibility;
use App\Services\MaxBotService;
use App\Services\TelegramBotService;
use App\Support\BannerApplicationsNotice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeveloperBannerApplicationController extends Controller
{
    /**
     * Подборки, открытые для заявок.
     * GET /api/dev/banner-applications/open-banners
     */
    public function openBanners(Request $request)
    {
        $banners = Banner::query()
            ->where('accepts_applications', true)
            ->where(function ($query) {
                $query->whereNull('applications_until')
                    ->orWhereDate('applications_until', '>=', now()->toDateString());
            })
            ->orderBy('slot')
            ->orderBy('sort_order')
            ->get([
                'id', 'title', 'slug', 'slot', 'image_url', 'is_active', 'accepts_applications',
                'applications_until', 'applications_per_developer', 'application_terms',
                'applications_min_discount_percent', 'applications_min_discount_days',
                'applications_price_stable_hours', 'applications_price_locked_since',
            ]);

        $bannerIds = $banners->pluck('id');
        $usedByBanner = BannerWatchfaceApplication::query()
            ->where('developer_id', $request->user()->id)
            ->whereIn('banner_id', $bannerIds)
            ->whereIn('status', [
                BannerWatchfaceApplication::STATUS_PENDING,
                BannerWatchfaceApplication::STATUS_APPROVED,
            ])
            ->selectRaw('banner_id, COUNT(*) as used')
            ->groupBy('banner_id')
            ->pluck('used', 'banner_id');
        $occupiedWatchfaces = BannerWatchfaceApplication::query()
            ->where('developer_id', $request->user()->id)
            ->whereIn('banner_id', $bannerIds)
            ->whereIn('status', [
                BannerWatchfaceApplication::STATUS_PENDING,
                BannerWatchfaceApplication::STATUS_APPROVED,
            ])
            ->get(['banner_id', 'watchface_id'])
            ->groupBy('banner_id')
            ->map(fn ($rows) => $rows->pluck('watchface_id')->map(fn ($id) => (int) $id)->values()->all());

        $eligibility = app(BannerApplicationEligibility::class);
        $developerWatchfaces = $banners->contains(fn (Banner $banner) => $eligibility->hasRules($banner))
            ? Watchface::query()
                ->where('developer_id', $request->user()->id)
                ->where('status', 'published')
                ->whereNull('banned_at')
                ->get()
            : collect();

        return response()->json([
            'data' => $banners->map(function (Banner $banner) use ($usedByBanner, $occupiedWatchfaces, $eligibility, $developerWatchfaces) {
                $limit = $banner->applications_per_developer !== null
                    ? (int) $banner->applications_per_developer
                    : null;
                $used = (int) ($usedByBanner[$banner->id] ?? 0);

                return [
                    'id' => $banner->id,
                    'title' => $banner->title,
                    'slug' => $banner->slug,
                    'slot' => $banner->slot,
                    'image_url' => $banner->image_url,
                    'is_active' => (bool) $banner->is_active,
                    'accepts_applications' => true,
                    'applications_until' => optional($banner->applications_until)?->toDateString(),
                    'applications_per_developer' => $limit,
                    'applications_used' => $used,
                    'applications_remaining' => $limit === null ? null : max(0, $limit - $used),
                    'occupied_watchface_ids' => $occupiedWatchfaces[$banner->id] ?? [],
                    'application_terms' => $banner->application_terms,
                    'watchface_rules' => $eligibility->hasRules($banner)
                        ? $developerWatchfaces->map(function (Watchface $watchface) use ($eligibility, $banner) {
                            $reason = $eligibility->rejectionReason($banner, $watchface);

                            return [
                                'id' => $watchface->id,
                                'eligible' => $reason === null,
                                'reason' => $reason,
                            ];
                        })->values()->all()
                        : [],
                    'status_label' => $banner->is_active ? 'действующая' : 'запланированная',
                ];
            }),
        ]);
    }

    /**
     * Свои заявки.
     * GET /api/dev/banner-applications
     */
    public function index(Request $request)
    {
        $status = $request->query('status');
        $query = BannerWatchfaceApplication::query()
            ->where('developer_id', $request->user()->id)
            ->with([
                'banner:id,title,slug,slot,is_active,accepts_applications',
                'watchface:id,title,slug',
            ])
            ->orderByDesc('id');

        if (in_array($status, [
            BannerWatchfaceApplication::STATUS_PENDING,
            BannerWatchfaceApplication::STATUS_APPROVED,
            BannerWatchfaceApplication::STATUS_REJECTED,
        ], true)) {
            $query->where('status', $status);
        }

        $items = $query->paginate(min(50, max(1, (int) $request->query('per_page', 20))));

        return response()->json([
            'data' => collect($items->items())->map(fn (BannerWatchfaceApplication $app) => $this->format($app)),
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    /**
     * Создать заявку.
     * POST /api/dev/banner-applications
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'banner_id' => ['required', 'integer', 'exists:banners,id'],
            'watchface_id' => ['required', 'integer', 'exists:watchfaces,id'],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();
        $banner = Banner::findOrFail($validated['banner_id']);

        if (! BannerApplicationsNotice::isOpen($banner)) {
            return response()->json([
                'message' => $banner->accepts_applications
                    ? 'Срок приёма заявок в эту подборку истёк.'
                    : 'Эта подборка сейчас не принимает заявки.',
            ], 422);
        }

        $watchface = Watchface::query()
            ->where('id', $validated['watchface_id'])
            ->where('developer_id', $user->id)
            ->first();

        if (! $watchface) {
            return response()->json([
                'message' => 'Циферблат не найден или вам не принадлежит.',
            ], 422);
        }

        if ($watchface->status !== 'published' || $watchface->banned_at) {
            return response()->json([
                'message' => 'В подборку можно подать только опубликованный и не заблокированный циферблат.',
            ], 422);
        }

        $rejection = app(BannerApplicationEligibility::class)->rejectionReason($banner, $watchface);
        if ($rejection !== null) {
            return response()->json([
                'message' => $rejection,
            ], 422);
        }

        if ($user->developer_banned_at) {
            return response()->json([
                'message' => 'Аккаунт разработчика заблокирован.',
            ], 403);
        }

        $alreadyInBanner = DB::table('banner_watchface')
            ->where('banner_id', $banner->id)
            ->where('watchface_id', $watchface->id)
            ->exists();

        if ($alreadyInBanner) {
            return response()->json([
                'message' => 'Этот циферблат уже есть в подборке.',
            ], 422);
        }

        $pendingExists = BannerWatchfaceApplication::query()
            ->where('banner_id', $banner->id)
            ->where('watchface_id', $watchface->id)
            ->where('status', BannerWatchfaceApplication::STATUS_PENDING)
            ->exists();

        if ($pendingExists) {
            return response()->json([
                'message' => 'Заявка на этот циферблат в эту подборку уже на рассмотрении.',
            ], 422);
        }

        $application = DB::transaction(function () use ($banner, $watchface, $user, $validated) {
            $locked = Banner::query()->whereKey($banner->id)->lockForUpdate()->first();
            $limit = $locked?->applications_per_developer;
            if ($limit !== null) {
                $used = BannerWatchfaceApplication::query()
                    ->where('banner_id', $banner->id)
                    ->where('developer_id', $user->id)
                    ->whereIn('status', [
                        BannerWatchfaceApplication::STATUS_PENDING,
                        BannerWatchfaceApplication::STATUS_APPROVED,
                    ])
                    ->lockForUpdate()
                    ->count();

                if ($used >= (int) $limit) {
                    return null;
                }
            }

            return BannerWatchfaceApplication::create([
                'banner_id' => $banner->id,
                'watchface_id' => $watchface->id,
                'developer_id' => $user->id,
                'status' => BannerWatchfaceApplication::STATUS_PENDING,
                'message' => isset($validated['message']) ? trim((string) $validated['message']) : null,
            ]);
        });

        if ($application === null) {
            $limit = (int) $banner->applications_per_developer;

            return response()->json([
                'message' => 'С этого аккаунта уже подано максимальное число заявок в эту подборку ('.$limit.'). Отклонённые заявки место не занимают.',
            ], 422);
        }

        $application->load(['banner', 'watchface', 'developer']);

        try {
            app(TelegramBotService::class)->notifyBannerApplicationModeration($application);
        } catch (\Throwable $e) {
            Log::warning('Banner application Telegram notify failed', [
                'application_id' => $application->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            (new MaxBotService('', 'sales'))->notifyBannerApplicationModeration($application);
        } catch (\Throwable $e) {
            Log::warning('Banner application MAX notify failed', [
                'application_id' => $application->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'application' => $this->format($application),
        ], 201);
    }

    /**
     * Отозвать свою pending-заявку.
     * DELETE /api/dev/banner-applications/{id}
     */
    public function destroy(Request $request, int $id)
    {
        $application = BannerWatchfaceApplication::query()
            ->where('id', $id)
            ->where('developer_id', $request->user()->id)
            ->firstOrFail();

        if ($application->status !== BannerWatchfaceApplication::STATUS_PENDING) {
            return response()->json([
                'message' => 'Можно отозвать только заявку на рассмотрении.',
            ], 422);
        }

        try {
            app(\App\Services\BannerApplicationModerationService::class)
                ->deleteBotModerationMessages($application);
        } catch (\Throwable $e) {
            // не блокируем отзыв
        }

        $application->delete();

        return response()->json(['success' => true]);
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
        ];
    }
}
