<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WatchfaceSaleBalanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_month_developer_balance_grows_per_sale(): void
    {
        $developer = User::factory()->create();
        $buyer = User::factory()->create();
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Balance Test Face',
            'slug' => 'balance-test-face-'.uniqid(),
            'price' => 100,
            'is_free' => false,
            'status' => 'published',
        ]);

        $base = Carbon::parse('2026-07-10 12:00:00', config('app.timezone'));

        $first = WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $developer->id,
            'price' => 100,
            'currency' => 'RUB',
            'order_id' => 'wf-'.$watchface->id.'-user-'.$buyer->id.'-'.$base->timestamp,
            'developer_revenue' => 70,
            'platform_revenue' => 30,
            'created_at' => $base,
            'updated_at' => $base,
        ]);

        $second = WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $developer->id,
            'price' => 200,
            'currency' => 'RUB',
            'order_id' => 'wf-'.$watchface->id.'-user-'.$buyer->id.'-'.($base->timestamp + 60),
            'developer_revenue' => 140,
            'platform_revenue' => 60,
            'created_at' => $base->copy()->addMinute(),
            'updated_at' => $base->copy()->addMinute(),
        ]);

        $this->assertSame(70.0, $first->fresh()->monthDeveloperBalanceAsOfSale());
        $this->assertSame(210.0, $second->fresh()->monthDeveloperBalanceAsOfSale());
    }
}
