<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use App\Services\NotificationService;
use App\Support\CatalogCache;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AdminWatchfaceController extends Controller
{
    private const PUBLISH_LIMIT_SETTING = 'watchface_daily_publish_limit';

    public function __construct(private NotificationService $notificationService) {}

    public function index(Request $request)
    {
        $perPage = min($request->integer('per_page', 20), 100);

        $monthStart = now()->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();

        $query = Watchface::with(['developer:id,name,email,brand_name'])
            ->withCount([
                'sales as sales_count' => function ($q) {
                    $q->withoutAdminGrants();
                },
                'statsDownloads as downloads_count',
                'ratings as ratings_count',
            ])
            ->withSum([
                'sales as revenue_month' => function ($q) use ($monthStart, $monthEnd) {
                    $q->withoutAdminGrants()
                        ->whereNotNull('confirmed_at')
                        ->whereNull('refunded_at')
                        ->whereBetween('confirmed_at', [$monthStart, $monthEnd]);
                },
            ], 'developer_revenue');

        if ($search = trim((string) $request->query('q', ''))) {
            $query->where(function ($q) use ($search) {
                if (ctype_digit($search)) {
                    $q->orWhere('id', (int) $search);
                }

                $q->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%")
                    ->orWhereHas('developer', function ($developerQuery) use ($search) {
                        $developerQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('brand_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        if ($status = $request->query('status')) {
            switch ($status) {
                case 'banned':
                    $query->whereNotNull('banned_at');
                    break;
                case 'published':
                    $query->where('status', 'published')->whereNull('banned_at');
                    break;
                case 'draft':
                    $query->where('status', 'draft');
                    break;
                case 'hidden':
                    $query->where('status', 'hidden')->whereNull('banned_at');
                    break;
            }
        }

        if ($developerId = $request->query('developer_id')) {
            $query->where('developer_id', $developerId);
        }

        $watchfaces = $query->orderByDesc('updated_at')->paginate($perPage);

        $catalogBumped = false;
        $watchfaces->getCollection()->each(function (Watchface $wf) use (&$catalogBumped) {
            if ($wf->clearStoredDiscountIfExpired()) {
                $catalogBumped = true;
                $wf->refresh();
            }
        });
        if ($catalogBumped) {
            CatalogCache::bump();
        }

        $adminId = $request->user()?->id;
        $watchfaceIds = $watchfaces->pluck('id')->all();
        $adminAccessMap = [];

        if ($adminId && $watchfaceIds) {
            $adminAccessMap = WatchfaceSale::active()
                ->where('user_id', $adminId)
                ->where('is_admin_grant', true)
                ->whereIn('watchface_id', $watchfaceIds)
                ->pluck('watchface_id')
                ->flip()
                ->all();
        }

        $watchfaces->getCollection()->transform(
            fn (Watchface $watchface) => $this->transformWatchface(
                $watchface,
                isset($adminAccessMap[$watchface->id])
            )
        );

        return response()->json([
            'data' => $watchfaces->items(),
            'meta' => [
                'current_page' => $watchfaces->currentPage(),
                'per_page' => $watchfaces->perPage(),
                'total' => $watchfaces->total(),
                'last_page' => $watchfaces->lastPage(),
            ],
        ]);
    }

    public function reports(Request $request)
    {
        $perPage = min($request->integer('per_page', 20), 100);

        [$from, $to] = $this->resolvePeriod($request);

        $query = Watchface::with(['developer:id,name,email,brand_name'])
            ->withCount([
                'views as views_count' => function ($q) use ($from, $to) {
                    $this->applyPeriod($q, $from, $to);
                },
                'downloads as downloads_count' => function ($q) use ($from, $to) {
                    $q->excludingBloggers();
                    $this->applyPeriod($q, $from, $to);
                },
                'ratings as ratings_count' => function ($q) use ($from, $to) {
                    $this->applyPeriod($q, $from, $to);
                },
                'sales as sales_count' => function ($q) use ($from, $to) {
                    $q->withoutAdminGrants()
                        ->whereNotNull('confirmed_at')
                        ->whereNull('refunded_at');
                    if ($from && $to) {
                        $q->whereBetween('confirmed_at', [$from, $to]);
                    }
                },
            ])
            ->withAvg([
                'ratings as rating_avg' => function ($q) use ($from, $to) {
                    $this->applyPeriod($q, $from, $to);
                },
            ], 'rating');

        $sort = (string) $request->query('sort', 'created_at');
        $direction = strtolower((string) $request->query('direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        if ($sort === 'title') {
            $query->orderBy('title', $direction);
        } elseif ($sort === 'views') {
            $query->orderBy('views_count', $direction);
        } elseif ($sort === 'downloads') {
            $query->orderBy('downloads_count', $direction);
        } elseif ($sort === 'purchases') {
            $query->orderBy('sales_count', $direction);
        } elseif ($sort === 'reviews' || $sort === 'ratings') {
            $query->orderBy('ratings_count', $direction);
        } elseif ($sort === 'avg_rating') {
            $query->orderBy('rating_avg', $direction);
        } elseif ($sort === 'conversion') {
            $query->orderByRaw('CASE WHEN views_count > 0 THEN sales_count / views_count ELSE 0 END '.$direction);
        } else {
            $query->orderBy('created_at', $direction);
        }

        $query->orderByDesc('created_at');

        $watchfaces = $query->paginate($perPage);

        $watchfaces->getCollection()->transform(
            fn (Watchface $watchface) => $this->transformReportWatchface($watchface)
        );

        return response()->json([
            'data' => $watchfaces->items(),
            'meta' => [
                'current_page' => $watchfaces->currentPage(),
                'per_page' => $watchfaces->perPage(),
                'total' => $watchfaces->total(),
                'last_page' => $watchfaces->lastPage(),
            ],
            'period' => [
                'start' => $from?->toDateString(),
                'end' => $to?->toDateString(),
            ],
        ]);
    }

    public function developers()
    {
        $developers = User::query()
            ->whereHas('roles', fn ($q) => $q->where('role', 'developer'))
            ->orderBy('name')
            ->orderBy('email')
            ->get(['id', 'name', 'email', 'brand_name']);

        return response()->json([
            'data' => $developers->map(fn (User $developer) => [
                'id' => $developer->id,
                'name' => $developer->name,
                'email' => $developer->email,
                'brand_name' => $developer->brand_name,
            ]),
        ]);
    }

    public function getPublishLimit()
    {
        $limit = (int) AppSetting::getValue(self::PUBLISH_LIMIT_SETTING, 0);

        return response()->json([
            'limit' => $limit,
        ]);
    }

    public function updatePublishLimit(Request $request)
    {
        $data = $request->validate([
            'limit' => ['required', 'integer', 'min:0', 'max:1000'],
        ]);

        AppSetting::setValue(self::PUBLISH_LIMIT_SETTING, (int) $data['limit']);

        return response()->json([
            'success' => true,
            'limit' => (int) $data['limit'],
        ]);
    }

    public function approve($id)
    {
        $watchface = Watchface::with('developer')->findOrFail($id);

        $watchface->forceFill([
            'status' => 'published',
            'banned_at' => null,
            'banned_reason' => null,
        ]);
        if (! $watchface->first_published_at) {
            $watchface->first_published_at = now();
        }
        $watchface->save();

        $this->notifyDiscountIfNeeded($watchface);

        $watchface->loadCount([
            'sales as sales_count' => function ($q) {
                $q->withoutAdminGrants();
            },
            'statsDownloads as downloads_count',
            'ratings as ratings_count',
        ])->load('developer:id,name,email,brand_name');

        return response()->json([
            'success' => true,
            'watchface' => $this->transformWatchface($watchface),
        ]);
    }

    public function ban(Request $request, $id)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5'],
        ]);

        $watchface = Watchface::with('developer')->findOrFail($id);
        $watchface->forceFill([
            'banned_at' => now(),
            'banned_reason' => $data['reason'],
            'status' => $watchface->status === 'draft' ? 'draft' : 'hidden',
        ])->save();

        $watchface->loadCount([
            'sales as sales_count' => function ($q) {
                $q->withoutAdminGrants();
            },
            'statsDownloads as downloads_count',
            'ratings as ratings_count',
        ]);

        $this->notificationService->notifyWatchfaceModeration($watchface, 'banned', $data['reason']);

        return response()->json([
            'success' => true,
            'watchface' => $this->transformWatchface($watchface),
        ]);
    }

    public function unban(Request $request, $id)
    {
        $data = $request->validate([
            'target_status' => ['nullable', 'in:draft,hidden,published'],
        ]);

        $watchface = Watchface::with('developer')->findOrFail($id);
        $targetStatus = $data['target_status'] ?? ($watchface->status === 'draft' ? 'draft' : 'hidden');

        $watchface->forceFill([
            'banned_at' => null,
            'banned_reason' => null,
            'status' => $targetStatus,
        ]);
        if ($targetStatus === 'published' && ! $watchface->first_published_at) {
            $watchface->first_published_at = now();
        }
        $watchface->save();

        if ($targetStatus === 'published') {
            $this->notifyDiscountIfNeeded($watchface);
        }

        $watchface->loadCount([
            'sales as sales_count' => function ($q) {
                $q->withoutAdminGrants();
            },
            'statsDownloads as downloads_count',
            'ratings as ratings_count',
        ]);

        $this->notificationService->notifyWatchfaceModeration($watchface, 'unbanned');

        return response()->json([
            'success' => true,
            'watchface' => $this->transformWatchface($watchface),
        ]);
    }

    public function grantAdminPurchase(Request $request, $id)
    {
        $admin = $request->user();
        $watchface = Watchface::findOrFail($id);

        $existing = WatchfaceSale::active()
            ->where('watchface_id', $watchface->id)
            ->where('user_id', $admin->id)
            ->where('is_admin_grant', true)
            ->first();

        if (! $existing) {
            WatchfaceSale::create([
                'watchface_id' => $watchface->id,
                'user_id' => $admin->id,
                'developer_id' => $watchface->developer_id,
                'price' => 0,
                'currency' => 'RUB',
                'developer_revenue' => 0,
                'platform_revenue' => 0,
                'platform_fee_percent' => 0,
                'confirmed_at' => now(),
                'is_admin_grant' => true,
            ]);
        }

        return response()->json([
            'success' => true,
            'admin_has_access' => true,
        ]);
    }

    public function revokeAdminPurchase(Request $request, $id)
    {
        $admin = $request->user();
        $watchface = Watchface::findOrFail($id);

        WatchfaceSale::where('watchface_id', $watchface->id)
            ->where('user_id', $admin->id)
            ->where('is_admin_grant', true)
            ->delete();

        return response()->json([
            'success' => true,
            'admin_has_access' => false,
        ]);
    }

    private function transformWatchface(Watchface $watchface, bool $adminHasAccess = false): array
    {
        return [
            'id' => $watchface->id,
            'title' => $watchface->title,
            'slug' => $watchface->slug,
            'status' => $watchface->status,
            'price' => $watchface->price,
            'is_free' => (bool) $watchface->is_free,
            'banned_at' => optional($watchface->banned_at)?->toIso8601String(),
            'banned_reason' => $watchface->banned_reason,
            'updated_at' => optional($watchface->updated_at)?->toIso8601String(),
            'developer' => $watchface->developer ? [
                'id' => $watchface->developer->id,
                'name' => $watchface->developer->name,
                'email' => $watchface->developer->email,
                'brand_name' => $watchface->developer->brand_name,
            ] : null,
            'metrics' => [
                'sales' => (int) ($watchface->sales_count ?? 0),
                'downloads' => (int) ($watchface->downloads_count ?? 0),
                'ratings' => (int) ($watchface->ratings_count ?? 0),
            ],
            'revenue_month' => (float) ($watchface->revenue_month ?? 0),
            'admin_has_access' => $adminHasAccess,
        ];
    }

    private function transformReportWatchface(Watchface $watchface): array
    {
        $views = (int) ($watchface->views_count ?? 0);
        $sales = (int) ($watchface->sales_count ?? 0);
        $conversion = $views > 0 ? $sales / $views : 0;

        return [
            'id' => $watchface->id,
            'title' => $watchface->title,
            'slug' => $watchface->slug,
            'developer' => $watchface->developer ? [
                'id' => $watchface->developer->id,
                'name' => $watchface->developer->name,
                'email' => $watchface->developer->email,
                'brand_name' => $watchface->developer->brand_name,
            ] : null,
            'views' => $views,
            'downloads' => (int) ($watchface->downloads_count ?? 0),
            'purchases' => $sales,
            'reviews' => (int) ($watchface->ratings_count ?? 0),
            'ratings' => (int) ($watchface->ratings_count ?? 0),
            'avg_rating' => $watchface->rating_avg !== null ? round((float) $watchface->rating_avg, 2) : null,
            'conversion' => $conversion,
            'created_at' => optional($watchface->created_at)?->toIso8601String(),
        ];
    }

    private function resolvePeriod(Request $request): array
    {
        $month = trim((string) $request->query('month', ''));
        if ($month === 'all') {
            return [null, null];
        }
        if (preg_match('/^\d{4}-\d{2}$/', $month)) {
            $start = Carbon::createFromFormat('Y-m', $month, config('app.timezone'))->startOfMonth();

            return [$start, $start->copy()->endOfMonth()];
        }

        $period = (string) $request->query('period', '');
        $days = match ($period) {
            '24h' => 1,
            '7d' => 7,
            '30d' => 30,
            '90d' => 90,
            'all' => null,
            default => null,
        };

        if ($days === null) {
            return [null, null];
        }

        $from = Carbon::now()->subDays($days)->startOfDay();

        return [$from, Carbon::now()->endOfDay()];
    }

    private function applyPeriod($query, ?Carbon $from, ?Carbon $to): void
    {
        if ($from && $to) {
            $query->whereBetween('created_at', [$from, $to]);
        }
    }

    private function notifyDiscountIfNeeded(Watchface $watchface): void
    {
        if ($watchface->hasActiveDiscount()) {
            $this->notificationService->notifyDiscountIfNotSent($watchface);
        }
    }
}
