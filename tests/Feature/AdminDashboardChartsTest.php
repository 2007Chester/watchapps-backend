<?php

namespace Tests\Feature;

use App\Models\CatalogTransitionEvent;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardChartsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_charts_cover_signups_watchfaces_sales_and_active_users(): void
    {
        // Use a day present in both months so the comparison includes the third.
        $this->travelTo(now()->startOfMonth()->addDays(9)->setTime(12, 0));

        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);

        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Face',
            'slug' => 'face-'.uniqid(),
            'description' => 'desc',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
            'first_published_at' => now(),
        ]);

        $this->addSale($watchface, 200, now());
        $this->addSale($watchface, 100, now()->subMonthNoOverflow()->startOfMonth()->addDays(2));

        $visitor = User::factory()->create();
        CatalogTransitionEvent::create([
            'event' => CatalogTransitionEvent::EVENT_CLICK,
            'target_type' => CatalogTransitionEvent::TARGET_WATCHFACE,
            'target_id' => $watchface->id,
            'platform' => CatalogTransitionEvent::PLATFORM_ANDROID,
            'user_id' => $visitor->id,
        ]);
        UserDevice::create([
            'user_id' => $visitor->id,
            'device_type' => 'phone',
            'device_model' => 'Pixel',
            'last_seen_at' => now(),
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/dashboard?period_days=7')
            ->assertOk();

        $today = now()->toDateString();
        $usersToday = collect($response->json('users_daily'))->firstWhere('date', $today);
        $this->assertSame(User::count(), (int) ($usersToday['count'] ?? 0));

        $facesToday = collect($response->json('watchfaces_daily'))->firstWhere('date', $today);
        $this->assertSame(1, (int) ($facesToday['created'] ?? 0));
        $this->assertSame(1, (int) ($facesToday['published'] ?? 0));

        $comparison = $response->json('sales_comparison');
        $this->assertEquals(200, $comparison['summary']['current_revenue']);
        $this->assertEquals(100, $comparison['summary']['previous_same_days_revenue']);
        $this->assertEquals(100.0, $comparison['summary']['revenue_change_percent']);
        $todayPoint = collect($comparison['daily'])->firstWhere('day', now()->day);
        $this->assertEquals(200, $todayPoint['current_revenue']);

        $activeToday = collect($response->json('active_users.daily'))->firstWhere('date', $today);
        $this->assertSame(1, (int) ($activeToday['count'] ?? 0));
        $this->assertSame(1, (int) $response->json('active_users.app_day'));
    }

    private function addSale(Watchface $watchface, float $price, $createdAt): void
    {
        $buyer = User::factory()->create();
        $sale = WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $watchface->developer_id,
            'price' => $price,
            'currency' => 'RUB',
            'order_id' => 'ord-'.uniqid(),
            'developer_revenue' => $price * 0.7,
            'platform_revenue' => $price * 0.3,
            'platform_fee_percent' => 30,
            'confirmed_at' => $createdAt,
        ]);
        $sale->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();
    }
}
