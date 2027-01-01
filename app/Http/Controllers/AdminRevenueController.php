<?php

namespace App\Http\Controllers;

use App\Models\WatchfaceSale;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminRevenueController extends Controller
{
    // All money is in kopecks, including the JSON response.
    private const ZERO = [
        'orders' => 0, 'gross' => 0, 'refunds' => 0, 'returned' => 0,
        'net' => 0, 'developer' => 0, 'platform' => 0, 'vip' => 0, 'bonus' => 0,
    ];

    public function __invoke(Request $request): JsonResponse
    {
        $today = CarbonImmutable::today();
        $params = $request->validate([
            'group' => 'required|in:day,month,year',
            'from' => 'required|date_format:Y-m-d|after_or_equal:2020-01-01',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from|before_or_equal:'.$today->toDateString(),
            'developer_id' => 'sometimes|integer|min:0',
        ]);
        $from = CarbonImmutable::parse($params['from']);
        $until = CarbonImmutable::parse($params['to'])->addDay();
        $group = $params['group'];
        $id = isset($params['developer_id']) ? (int) $params['developer_id'] : null;
        $format = ['day' => 'Y-m-d', 'month' => 'Y-m', 'year' => 'Y'][$group];
        if ($group === 'day' && $from->diffInDays($until) > 366) {
            throw ValidationException::withMessages(['from' => 'Для разбивки по дням выберите до 366 дней.']);
        }

        $sales = WatchfaceSale::withoutAdminGrants()->where('currency', 'RUB')->where('price', '>', 0);
        $authors = (clone $sales)->leftJoin('users as u', 'u.id', '=', 'watchface_sales.developer_id')
            ->selectRaw("COALESCE(watchface_sales.developer_id, 0) as id, COALESCE(NULLIF(u.brand_name, ''), u.name) as name")
            ->distinct()->orderBy('name')->toBase()->get()->keyBy('id');
        if ($id !== null) {
            $sales->whereRaw('COALESCE(developer_id, 0) = ?', [$id]);
        }

        $periods = $byAuthor = [];
        for ($date = $from->startOf($group); $date < $until; $date = $date->addUnit($group)) {
            $key = $date->format($format);
            $periods[$key] = ['period' => $key] + self::ZERO;
        }
        $total = self::ZERO;
        $fee = max(0, min(1, (float) config('watchapps.platform_fee', 0.30)));

        // Record each refund on its own date, even for an earlier purchase.
        foreach (['created_at', 'refunded_at'] as $column) {
            $rows = (clone $sales)->where($column, '>=', $from)->where($column, '<', $until)
                ->selectRaw("DATE($column) as day, developer_id, COUNT(*) as n,
                    SUM(ROUND(price * 100)) as cash,
                    SUM(ROUND(COALESCE(developer_revenue, price * ?) * 100)) as share,
                    SUM(bonus_spent_points) as points", [1 - $fee])
                ->groupBy('day', 'developer_id')->toBase()->get();
            foreach ($rows as $row) {
                $author = (int) $row->developer_id;
                $key = CarbonImmutable::parse($row->day)->format($format);
                $byAuthor[$author] ??= ['id' => $author, 'name' => $authors->get($author)?->name] + self::ZERO;
                $amounts = $this->amounts($column === 'refunded_at', (int) $row->n, (int) $row->cash,
                    (int) $row->share, (int) $row->points, false);
                $this->add($periods[$key], $amounts);
                $this->add($byAuthor[$author], $amounts);
                $this->add($total, $amounts);
            }
        }

        if ($id === null) {
            // A subscription only stores the last charge. Count each verified bank order once.
            $events = DB::table('tinkoff_callbacks')->where('order_id', 'like', 'vip-%')
                ->where('token_valid', true)->where('success', true)->where('amount', '>', 0)
                ->whereIn('status', ['CONFIRMED', 'AUTHORIZED_AND_CONFIRM', 'REFUNDED'])
                ->selectRaw("order_id, CASE WHEN status = 'REFUNDED' THEN 1 ELSE 0 END as refunded, MIN(id) as first_id")
                ->groupBy('order_id', 'refunded');
            $vip = DB::table('tinkoff_callbacks as c')->joinSub($events, 'e', 'e.first_id', '=', 'c.id')
                ->where('c.created_at', '>=', $from)->where('c.created_at', '<', $until)
                ->get(['c.created_at', 'c.amount', 'e.refunded']);
            foreach ($vip as $event) {
                $key = CarbonImmutable::parse($event->created_at)->format($format);
                $amounts = $this->amounts((bool) $event->refunded, 1, (int) $event->amount, 0, 0, true);
                $this->add($periods[$key], $amounts);
                $this->add($total, $amounts);
            }
        }

        return response()->json([
            'total' => $total,
            'periods' => array_values($periods),
            'authors' => $authors->values(),
            'developers' => collect($byAuthor)->sortByDesc('developer')->values(),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function amounts(bool $refund, int $count, int $cash, int $share, int $points, bool $vip): array
    {
        $sign = $refund ? -1 : 1;

        return [
            'orders' => $refund ? 0 : $count,
            'gross' => $refund ? 0 : $cash,
            'refunds' => $refund ? $count : 0,
            'returned' => $refund ? $cash : 0,
            'net' => $sign * $cash,
            'developer' => $sign * $share,
            'platform' => $sign * ($cash - $share),
            'vip' => $vip ? $sign * $cash : 0,
            'bonus' => $sign * $points,
        ];
    }

    private function add(array &$target, array $amounts): void
    {
        foreach ($amounts as $key => $value) {
            $target[$key] += $value;
        }
    }
}
