<?php

namespace Tests\Unit;

use App\Services\MonthlyBestWatchfaceService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MonthlyBestWatchfaceServiceTest extends TestCase
{
    public function test_previous_month_period_on_fifth_day(): void
    {
        $service = new MonthlyBestWatchfaceService;
        $asOf = Carbon::parse('2026-05-05 12:00:00', 'Europe/Moscow');

        ['start' => $start, 'end' => $end] = $service->previousMonthPeriod($asOf);

        $this->assertSame('2026-04-01 00:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-30 23:59:59', $end->format('Y-m-d H:i:s'));
    }

    public function test_period_label_is_previous_month_in_russian(): void
    {
        $service = new MonthlyBestWatchfaceService;
        $asOf = Carbon::parse('2026-05-05 12:00:00', 'Europe/Moscow');

        $this->assertSame('апрель 2026', $service->periodLabel($asOf));
    }

    public function test_cache_key_uses_reported_month(): void
    {
        $service = new MonthlyBestWatchfaceService;
        $asOf = Carbon::parse('2026-05-05 12:00:00', 'Europe/Moscow');

        $this->assertSame('monthly_best_watchface_sent:2026-04', $service->cacheKeyForMonth($asOf));
    }
}
