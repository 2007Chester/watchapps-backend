<?php

namespace App\Services;

use App\Models\WatchfaceSale;
use Illuminate\Support\Carbon;

class DeveloperIncomeDisplayService
{
    public function buildForDeveloper(int $developerId): array
    {
        $now = Carbon::now();
        $currentStart = $now->copy()->startOfMonth();
        $currentEnd = $now->copy()->endOfMonth();
        $previousStart = $now->copy()->subMonthNoOverflow()->startOfMonth();
        $previousEnd = $previousStart->copy()->endOfMonth();

        $currentRevenue = $this->calculateRevenue($developerId, $currentStart, $currentEnd);
        $previousRevenue = $this->calculateRevenue($developerId, $previousStart, $previousEnd);
        $display = $this->buildDisplay($currentRevenue, $previousRevenue);

        return [
            'period' => [
                'current' => [
                    'start' => $currentStart->toDateString(),
                    'end' => $currentEnd->toDateString(),
                ],
                'previous' => [
                    'start' => $previousStart->toDateString(),
                    'end' => $previousEnd->toDateString(),
                ],
            ],
            'revenue' => [
                'current' => $currentRevenue,
                'previous' => $previousRevenue,
            ],
            'display' => $display,
        ];
    }

    public function calculateRevenue(int $developerId, Carbon $start, Carbon $end): float
    {
        $platformFee = config('watchapps.platform_fee', 0.30);
        $netFactor = 1 - $platformFee;

        return (float) WatchfaceSale::active()
            ->withoutAdminGrants()
            ->where('developer_id', $developerId)
            ->whereNotNull('confirmed_at')
            ->whereBetween('confirmed_at', [$start, $end])
            ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as total', [$netFactor])
            ->value('total');
    }

    public function buildDisplay(float $current, float $previous): array
    {
        $currentFormatted = $this->formatMoney($current);
        $change = $this->buildChange($current, $previous);

        $line1 = $currentFormatted;
        $line2 = $change['indicator'];
        $compact = $currentFormatted.'  '.$change['indicator_compact'];

        return [
            'lines' => [$line1, $line2],
            'text' => $line1."\n".$line2,
            'compact' => $compact,
            'change' => $change,
        ];
    }

    private function buildChange(float $current, float $previous): array
    {
        if ($previous <= 0 && $current > 0) {
            return [
                'direction' => 'up',
                'percent' => null,
                'indicator' => '▲',
                'indicator_compact' => '▲',
            ];
        }

        if ($previous <= 0 && $current <= 0) {
            return [
                'direction' => 'flat',
                'percent' => 0,
                'indicator' => '• 0%',
                'indicator_compact' => '•0%',
            ];
        }

        $percent = (($current - $previous) / $previous) * 100;
        $rounded = (int) round($percent);

        if ($rounded === 0) {
            return [
                'direction' => 'flat',
                'percent' => 0,
                'indicator' => '• 0%',
                'indicator_compact' => '•0%',
            ];
        }

        if ($rounded > 0) {
            return [
                'direction' => 'up',
                'percent' => $rounded,
                'indicator' => '▲ +'.abs($rounded).'%',
                'indicator_compact' => '▲'.abs($rounded).'%',
            ];
        }

        return [
            'direction' => 'down',
            'percent' => $rounded,
            'indicator' => '▼ -'.abs($rounded).'%',
            'indicator_compact' => '▼'.abs($rounded).'%',
        ];
    }

    private function formatMoney(float $value): string
    {
        $rounded = (int) round($value);

        return number_format($rounded, 0, '.', ' ').' ₽';
    }
}
