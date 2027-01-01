<?php

namespace App\Http\Controllers;

use App\Models\Subscription;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceSale;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AdminDashboardController extends Controller
{
    /**
     * Главная страница админ-панели.
     * Возвращает агрегированную статистику по всей платформе
     * и показатели по каждому разработчику.
     */
    public function dashboard(Request $request)
    {
        $platformFee = config('watchapps.platform_fee', 0.30);
        $netFactor = 1 - $platformFee;
        $periodDays = (int) $request->query('period_days', 30);
        $periodStart = Carbon::now()->subDays($periodDays);
        $developerShare = number_format($netFactor, 4, '.', '');
        $platformShare = number_format($platformFee, 4, '.', '');

        $totalUsers = User::count();
        $verifiedUsers = User::whereNotNull('email_verified_at')->count();
        $newUsers = User::where('created_at', '>=', $periodStart)->count();

        $totalDevelopers = UserRole::where('role', 'developer')
            ->distinct('user_id')
            ->count('user_id');

        $newDevelopers = UserRole::where('role', 'developer')
            ->where('created_at', '>=', $periodStart)
            ->distinct('user_id')
            ->count('user_id');

        $pendingDevelopers = User::whereHas('roles', function ($query) {
            $query->where('role', 'developer');
        })
            ->where(function ($query) {
                $query->whereNull('payment_approved_by_admin')
                    ->orWhere('payment_approved_by_admin', false);
            })
            ->count();

        $watchfaceStatusCounts = Watchface::select(
            'developer_id',
            DB::raw('COUNT(*) as total'),
            DB::raw("SUM(CASE WHEN status = 'published' AND banned_at IS NULL THEN 1 ELSE 0 END) as published_count"),
            DB::raw("SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) as draft_count"),
            DB::raw("SUM(CASE WHEN status = 'hidden' THEN 1 ELSE 0 END) as hidden_count"),
            DB::raw('SUM(CASE WHEN banned_at IS NOT NULL THEN 1 ELSE 0 END) as banned_count')
        )
            ->groupBy('developer_id')
            ->get()
            ->keyBy('developer_id');

        $totalWatchfaces = $watchfaceStatusCounts->sum('total');
        $publishedWatchfaces = $watchfaceStatusCounts->sum('published_count');
        $draftWatchfaces = $watchfaceStatusCounts->sum('draft_count');
        $hiddenWatchfaces = $watchfaceStatusCounts->sum('hidden_count');
        $bannedWatchfaces = $watchfaceStatusCounts->sum('banned_count');

        $grossRevenue = (float) WatchfaceSale::active()->withoutAdminGrants()->sum('price');
        $developerRevenue = (float) WatchfaceSale::active()->withoutAdminGrants()
            ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as total', [$netFactor])
            ->value('total');
        $platformRevenue = (float) WatchfaceSale::active()->withoutAdminGrants()
            ->selectRaw('SUM(COALESCE(platform_revenue, price * ?)) as total', [$platformFee])
            ->value('total');

        $totalSales = WatchfaceSale::active()->withoutAdminGrants()->count();
        $totalDownloads = WatchfaceDownload::excludingBloggers()->count();
        $monthStart = Carbon::now()->startOfMonth();
        $monthGrossRevenue = (float) WatchfaceSale::active()->withoutAdminGrants()
            ->where('created_at', '>=', $monthStart)
            ->sum('price');
        $monthDeveloperRevenue = (float) WatchfaceSale::active()->withoutAdminGrants()
            ->where('created_at', '>=', $monthStart)
            ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as total', [$netFactor])
            ->value('total');
        $monthPlatformRevenue = (float) WatchfaceSale::active()->withoutAdminGrants()
            ->where('created_at', '>=', $monthStart)
            ->selectRaw('SUM(COALESCE(platform_revenue, price * ?)) as total', [$platformFee])
            ->value('total');
        $periodGrossRevenue = (float) WatchfaceSale::active()->withoutAdminGrants()
            ->where('created_at', '>=', $periodStart)
            ->sum('price');
        $periodDeveloperRevenue = (float) WatchfaceSale::active()->withoutAdminGrants()
            ->where('created_at', '>=', $periodStart)
            ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as total', [$netFactor])
            ->value('total');
        $periodPlatformRevenue = (float) WatchfaceSale::active()->withoutAdminGrants()
            ->where('created_at', '>=', $periodStart)
            ->selectRaw('SUM(COALESCE(platform_revenue, price * ?)) as total', [$platformFee])
            ->value('total');
        $periodSales = WatchfaceSale::active()->withoutAdminGrants()
            ->where('created_at', '>=', $periodStart)
            ->count();

        $subscriptionsCount = Subscription::count();

        $watchfaceCounts = $watchfaceStatusCounts->mapWithKeys(function ($item, $developerId) {
            return [
                $developerId => [
                    'total' => (int) $item->total,
                    'published' => (int) $item->published_count,
                    'draft' => (int) $item->draft_count,
                    'hidden' => (int) $item->hidden_count,
                    'banned' => (int) ($item->banned_count ?? 0),
                ],
            ];
        });

        $salesByDeveloper = WatchfaceSale::active()->withoutAdminGrants()
            ->where('watchface_sales.created_at', '>=', $monthStart)
            ->select(
                'watchfaces.developer_id as developer_id',
                DB::raw('COUNT(*) as sales_count'),
                DB::raw('SUM(watchface_sales.price) as gross_revenue'),
                DB::raw('SUM(COALESCE(watchface_sales.developer_revenue, watchface_sales.price * '.$developerShare.')) as developer_revenue'),
                DB::raw('SUM(COALESCE(watchface_sales.platform_revenue, watchface_sales.price * '.$platformShare.')) as platform_revenue'),
                DB::raw('MAX(watchface_sales.created_at) as last_sale_at')
            )
            ->join('watchfaces', 'watchface_sales.watchface_id', '=', 'watchfaces.id')
            ->groupBy('watchfaces.developer_id')
            ->get()
            ->keyBy('developer_id');

        $downloadsByDeveloper = WatchfaceDownload::excludingBloggers()
            ->select(
                'watchfaces.developer_id as developer_id',
                DB::raw('COUNT(*) as downloads_count')
            )
            ->join('watchfaces', 'watchface_downloads.watchface_id', '=', 'watchfaces.id')
            ->groupBy('watchfaces.developer_id')
            ->pluck('downloads_count', 'developer_id');

        $subscribersByDeveloper = Subscription::select(
            'developer_id',
            DB::raw('COUNT(DISTINCT user_id) as subscribers_count')
        )
            ->groupBy('developer_id')
            ->pluck('subscribers_count', 'developer_id');

        $developers = User::whereHas('roles', function ($query) {
            $query->where('role', 'developer');
        })
            ->orderBy('name')
            ->get()
            ->map(function (User $developer) use (
                $watchfaceCounts,
                $salesByDeveloper,
                $downloadsByDeveloper,
                $subscribersByDeveloper,
                $netFactor,
                $platformFee
            ) {
                $counts = $watchfaceCounts[$developer->id] ?? ['total' => 0, 'published' => 0, 'draft' => 0, 'hidden' => 0, 'banned' => 0];
                $sales = $salesByDeveloper[$developer->id] ?? null;
                $lastOrderAt = $sales?->last_sale_at
                    ? Carbon::parse($sales->last_sale_at)->toIso8601String()
                    : null;

                return [
                    'id' => $developer->id,
                    'name' => $developer->name,
                    'email' => $developer->email,
                    'brand_name' => $developer->brand_name,
                    'created_at' => optional($developer->created_at)?->toIso8601String(),
                    'watchfaces' => [
                        'total' => $counts['total'],
                        'published' => $counts['published'],
                        'draft' => $counts['draft'],
                        'hidden' => $counts['hidden'],
                        'banned' => $counts['banned'] ?? 0,
                    ],
                    'sales' => [
                        'total_orders' => $sales?->sales_count ?? 0,
                        'gross_revenue' => (float) ($sales?->gross_revenue ?? 0),
                        'developer_revenue' => (float) ($sales?->developer_revenue ?? (($sales?->gross_revenue ?? 0) * $netFactor)),
                        'platform_revenue' => (float) ($sales?->platform_revenue ?? (($sales?->gross_revenue ?? 0) * $platformFee)),
                        'net_revenue' => (float) ($sales?->developer_revenue ?? (($sales?->gross_revenue ?? 0) * $netFactor)),
                        'last_order_at' => $lastOrderAt,
                    ],
                    'downloads' => (int) ($downloadsByDeveloper[$developer->id] ?? 0),
                    'subscribers' => (int) ($subscribersByDeveloper[$developer->id] ?? 0),
                    'status' => [
                        'onboarding_completed' => (bool) $developer->onboarding_completed,
                        'payment_sent_for_approval' => (bool) $developer->payment_sent_for_approval,
                        'payment_approved' => (bool) $developer->payment_approved_by_admin,
                    ],
                ];
            })
            ->filter(fn ($developer) => ($developer['sales']['gross_revenue'] ?? 0) > 0)
            ->sortByDesc(fn ($developer) => $developer['sales']['gross_revenue'])
            ->values();

        $recentSales = WatchfaceSale::active()->withoutAdminGrants()->with([
            'watchface:id,title,developer_id',
            'watchface.developer:id,name',
            'user:id,name,email',
        ])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(function (WatchfaceSale $sale) use ($netFactor, $platformFee) {
                $developerRevenueValue = $sale->developer_revenue ?? ($sale->price * $netFactor);
                $platformRevenueValue = $sale->platform_revenue ?? ($sale->price * $platformFee);

                return [
                    'id' => $sale->id,
                    'watchface_id' => $sale->watchface_id,
                    'watchface_title' => optional($sale->watchface)->title,
                    'developer_id' => optional($sale->watchface)->developer_id,
                    'developer_name' => optional(optional($sale->watchface)->developer)->name,
                    'buyer_email' => optional($sale->user)->email,
                    'price' => (float) $sale->price,
                    'developer_revenue' => (float) $developerRevenueValue,
                    'platform_revenue' => (float) $platformRevenueValue,
                    'net_revenue' => (float) $developerRevenueValue,
                    'created_at' => optional($sale->created_at)?->toIso8601String(),
                ];
            });

        $monthStart = Carbon::now()->startOfMonth();
        $monthEnd = Carbon::now()->endOfDay();
        $dailySalesRaw = WatchfaceSale::active()->withoutAdminGrants()
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->selectRaw('DATE(created_at) as day, COUNT(*) as orders_count, SUM(price) as revenue_sum, SUM(COALESCE(developer_revenue, price * '.$developerShare.')) as developer_revenue_sum, SUM(COALESCE(platform_revenue, price * '.$platformShare.')) as platform_revenue_sum')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->keyBy('day');

        $dailySales = [];
        $cursor = $monthStart->copy();
        while ($cursor->lte($monthEnd)) {
            $dayKey = $cursor->format('Y-m-d');
            $row = $dailySalesRaw->get($dayKey);
            $dailySales[] = [
                'date' => $dayKey,
                'orders' => (int) ($row->orders_count ?? 0),
                'revenue' => (float) ($row->revenue_sum ?? 0),
                'developer_revenue' => (float) ($row->developer_revenue_sum ?? 0),
                'platform_revenue' => (float) ($row->platform_revenue_sum ?? 0),
            ];
            $cursor->addDay();
        }

        $chartFrom = Carbon::now()->startOfDay()->subDays(max(1, min(90, $periodDays)) - 1);
        $chartTo = Carbon::now()->endOfDay();

        return response()->json([
            'generated_at' => Carbon::now()->toIso8601String(),
            'summary' => [
                'users' => [
                    'total' => $totalUsers,
                    'verified' => $verifiedUsers,
                    'new_last_period' => $newUsers,
                ],
                'developers' => [
                    'total' => $totalDevelopers,
                    'new_last_period' => $newDevelopers,
                    'pending_approval' => $pendingDevelopers,
                ],
                'watchfaces' => [
                    'total' => $totalWatchfaces,
                    'published' => $publishedWatchfaces,
                    'draft' => $draftWatchfaces,
                    'hidden' => $hiddenWatchfaces,
                    'banned' => $bannedWatchfaces,
                ],
                'commerce' => [
                    'total_orders' => $totalSales,
                    'total_downloads' => $totalDownloads,
                    'subscriptions' => $subscriptionsCount,
                    'gross_revenue' => (float) $grossRevenue,
                    'developer_revenue' => (float) $developerRevenue,
                    'platform_revenue' => (float) $platformRevenue,
                    'net_revenue' => (float) $developerRevenue,
                    'month_gross_revenue' => (float) $monthGrossRevenue,
                    'month_developer_revenue' => (float) $monthDeveloperRevenue,
                    'month_platform_revenue' => (float) $monthPlatformRevenue,
                    'period_orders' => $periodSales,
                    'period_gross_revenue' => (float) $periodGrossRevenue,
                    'period_developer_revenue' => (float) $periodDeveloperRevenue,
                    'period_platform_revenue' => (float) $periodPlatformRevenue,
                    'period_revenue' => (float) $periodDeveloperRevenue,
                ],
            ],
            'developers' => $developers,
            'recent_sales' => $recentSales,
            'sales_daily' => $dailySales,
            'sales_comparison' => $this->salesMonthComparison($developerShare, $platformShare),
            'users_daily' => $this->dailyCounts('users', 'created_at', $chartFrom, $chartTo),
            'watchfaces_daily' => $this->watchfacesDaily($chartFrom, $chartTo),
            'active_users' => [
                'app_day' => $this->activeAppUsers(Carbon::now()->subDay()),
                'app_week' => $this->activeAppUsers(Carbon::now()->subDays(7)),
                'app_month' => $this->activeAppUsers(Carbon::now()->subDays(30)),
                'daily' => $this->activeUsersDaily($chartFrom, $chartTo),
            ],
        ]);
    }

    /**
     * Продажи текущего календарного месяца против прошлого, по числу месяца.
     *
     * @return array{summary: array<string, mixed>, daily: list<array<string, mixed>>}
     */
    private function salesMonthComparison(string $developerShare, string $platformShare): array
    {
        $now = Carbon::now();
        $currentStart = $now->copy()->startOfMonth();
        $previousStart = $now->copy()->subMonthNoOverflow()->startOfMonth();
        $previousEnd = $previousStart->copy()->endOfMonth();
        $todayDay = $now->day;

        $current = $this->salesByDay($currentStart, $now->copy()->endOfDay(), $developerShare, $platformShare);
        $previous = $this->salesByDay($previousStart, $previousEnd, $developerShare, $platformShare);

        $daily = [];
        $currentRevenue = 0.0;
        $currentOrders = 0;
        $previousSameRevenue = 0.0;
        $previousSameOrders = 0;
        $previousFullRevenue = 0.0;
        $previousFullOrders = 0;
        $days = max($todayDay, $previousStart->daysInMonth);

        for ($day = 1; $day <= $days; $day++) {
            $currentKey = $day <= $currentStart->daysInMonth
                ? $currentStart->copy()->day($day)->format('Y-m-d')
                : null;
            $previousKey = $day <= $previousStart->daysInMonth
                ? $previousStart->copy()->day($day)->format('Y-m-d')
                : null;
            $currentRow = $currentKey ? $current->get($currentKey) : null;
            $previousRow = $previousKey ? $previous->get($previousKey) : null;
            $currentValue = $day <= $todayDay && $currentKey ? (float) ($currentRow->revenue_sum ?? 0) : null;
            $currentOrderValue = $day <= $todayDay && $currentKey ? (int) ($currentRow->orders_count ?? 0) : null;
            $previousValue = $previousKey ? (float) ($previousRow->revenue_sum ?? 0) : null;
            $previousOrderValue = $previousKey ? (int) ($previousRow->orders_count ?? 0) : null;

            if ($currentValue !== null) {
                $currentRevenue += $currentValue;
                $currentOrders += $currentOrderValue;
            }
            if ($previousValue !== null) {
                $previousFullRevenue += $previousValue;
                $previousFullOrders += $previousOrderValue;
                if ($day <= $todayDay) {
                    $previousSameRevenue += $previousValue;
                    $previousSameOrders += $previousOrderValue;
                }
            }

            $daily[] = [
                'day' => $day,
                'current_revenue' => $currentValue,
                'current_orders' => $currentOrderValue,
                'previous_revenue' => $previousValue,
                'previous_orders' => $previousOrderValue,
            ];
        }

        $change = $previousSameRevenue > 0
            ? round((($currentRevenue - $previousSameRevenue) / $previousSameRevenue) * 100, 1)
            : null;

        return [
            'summary' => [
                'current_label' => $currentStart->copy()->locale('ru')->translatedFormat('F Y'),
                'previous_label' => $previousStart->copy()->locale('ru')->translatedFormat('F Y'),
                'current_revenue' => $currentRevenue,
                'current_orders' => $currentOrders,
                'previous_same_days_revenue' => $previousSameRevenue,
                'previous_same_days_orders' => $previousSameOrders,
                'previous_revenue' => $previousFullRevenue,
                'previous_orders' => $previousFullOrders,
                'revenue_change_percent' => $change,
            ],
            'daily' => $daily,
        ];
    }

    private function salesByDay(Carbon $from, Carbon $to, string $developerShare, string $platformShare)
    {
        return WatchfaceSale::active()->withoutAdminGrants()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as day, COUNT(*) as orders_count, SUM(price) as revenue_sum, SUM(COALESCE(developer_revenue, price * '.$developerShare.')) as developer_revenue_sum, SUM(COALESCE(platform_revenue, price * '.$platformShare.')) as platform_revenue_sum')
            ->groupBy('day')
            ->get()
            ->keyBy('day');
    }

    /**
     * @return list<array{date: string, count: int}>
     */
    private function dailyCounts(string $table, string $column, Carbon $from, Carbon $to): array
    {
        $rows = DB::table($table)
            ->whereBetween($column, [$from, $to])
            ->selectRaw('DATE('.$column.') as day, COUNT(*) as total')
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        return $this->fillDays($from, $to, function (string $day) use ($rows) {
            return ['count' => (int) ($rows->get($day)->total ?? 0)];
        });
    }

    /**
     * @return list<array{date: string, created: int, published: int}>
     */
    private function watchfacesDaily(Carbon $from, Carbon $to): array
    {
        $created = DB::table('watchfaces')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->get()
            ->keyBy('day');
        $published = DB::table('watchfaces')
            ->whereNotNull('first_published_at')
            ->whereBetween('first_published_at', [$from, $to])
            ->selectRaw('DATE(first_published_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        return $this->fillDays($from, $to, function (string $day) use ($created, $published) {
            return [
                'created' => (int) ($created->get($day)->total ?? 0),
                'published' => (int) ($published->get($day)->total ?? 0),
            ];
        });
    }

    /**
     * Уникальные авторизованные пользователи с переходом в каталоге за день.
     *
     * @return list<array{date: string, count: int}>
     */
    private function activeUsersDaily(Carbon $from, Carbon $to): array
    {
        $rows = DB::table('catalog_transition_events')
            ->whereNotNull('user_id')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as day, COUNT(DISTINCT user_id) as total')
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        return $this->fillDays($from, $to, function (string $day) use ($rows) {
            return ['count' => (int) ($rows->get($day)->total ?? 0)];
        });
    }

    private function activeAppUsers(Carbon $since): int
    {
        return (int) DB::table('user_devices')
            ->where('last_seen_at', '>=', $since)
            ->distinct()
            ->count('user_id');
    }

    /**
     * @param  callable(string): array<string, int>  $values
     * @return list<array<string, mixed>>
     */
    private function fillDays(Carbon $from, Carbon $to, callable $values): array
    {
        $out = [];
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();
        while ($cursor->lte($end)) {
            $day = $cursor->format('Y-m-d');
            $out[] = array_merge(['date' => $day], $values($day));
            $cursor->addDay();
        }

        return $out;
    }
}
