<?php

namespace Tests\Unit;

use App\Services\WeeklyBestWatchfaceService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class WeeklyBestWatchfaceServiceTest extends TestCase
{
    public function test_period_label_covers_seven_days_before_send(): void
    {
        $service = new WeeklyBestWatchfaceService;
        $asOf = Carbon::parse('2026-05-24 12:00:00', 'Europe/Moscow');

        $this->assertSame('17.05 — 23.05.2026', $service->periodLabel($asOf));
    }

    public function test_cache_key_uses_iso_week(): void
    {
        $service = new WeeklyBestWatchfaceService;
        $asOf = Carbon::parse('2026-05-24 12:00:00', 'Europe/Moscow');

        $this->assertSame('weekly_best_watchface_sent:2026-W21', $service->cacheKeyForWeek($asOf));
    }
}
