<?php

namespace App\Http\Controllers;

use App\Models\WatchfaceSale;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class WearRevenueComplicationController extends Controller
{
    /**
     * Доход для усложнений часов.
     * Разработчик видит свою долю, администратор — долю платформы.
     * GET /api/device/revenue-complication
     */
    public function show(Request $request)
    {
        $user = $request->user();
        $roles = $user->getRoleNames();
        $isAdmin = in_array('admin', $roles, true);
        $isApprovedDeveloper = in_array('developer', $roles, true)
            && (bool) $user->developer_verified_by_admin
            && $user->developer_banned_at === null;

        $now = Carbon::now();
        $todayStart = $now->copy()->startOfDay();
        $monthStart = $now->copy()->startOfMonth();

        return response()->json([
            'developer' => $isApprovedDeveloper ? [
                'today' => $this->developerRevenue((int) $user->id, $todayStart, $now),
                'month' => $this->developerRevenue((int) $user->id, $monthStart, $now),
            ] : null,
            'platform' => $isAdmin ? [
                'today' => $this->platformRevenue($todayStart, $now),
                'month' => $this->platformRevenue($monthStart, $now),
            ] : null,
        ]);
    }

    private function developerRevenue(int $developerId, Carbon $from, Carbon $to): float
    {
        $netFactor = 1 - (float) config('watchapps.platform_fee', 0.30);

        return round((float) WatchfaceSale::active()->withoutAdminGrants()
            ->where('developer_id', $developerId)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as total', [$netFactor])
            ->value('total'), 2);
    }

    private function platformRevenue(Carbon $from, Carbon $to): float
    {
        $platformFee = (float) config('watchapps.platform_fee', 0.30);

        return round((float) WatchfaceSale::active()->withoutAdminGrants()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('SUM(COALESCE(platform_revenue, price * ?)) as total', [$platformFee])
            ->value('total'), 2);
    }
}
