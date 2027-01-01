<?php

namespace Tests\Feature;

use App\Models\TinkoffCallback;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminRevenueTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/revenue?from=2025-12-31&to=2026-01-02&group=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 3, 10));
    }

    private function loginAdmin(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        $this->actingAs($admin, 'sanctum');
    }

    public function test_admin_only_and_valid_dates(): void
    {
        $this->getJson(self::URL.'day')->assertUnauthorized();
        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->getJson(self::URL.'day')->assertForbidden();
        $this->loginAdmin();
        $this->getJson(self::URL.'bad')->assertUnprocessable();
        $this->getJson('/api/admin/revenue?group=day&from=2026-03-10&to=2026-03-09')->assertUnprocessable();
        $this->getJson('/api/admin/revenue?group=day&from=2024-01-01&to=2026-01-01')->assertUnprocessable();
        $this->getJson(self::URL.'day')->assertOk()->assertJsonCount(3, 'periods')->assertJsonPath('total.net', 0);
    }

    private function sale(User $author, string $date, array $extra = []): void
    {
        $face = Watchface::create([
            'developer_id' => $author->id, 'title' => 'Face', 'slug' => uniqid('face-'),
            'price' => 100, 'is_free' => false, 'status' => 'published',
        ]);
        $sale = WatchfaceSale::create($extra + [
            'user_id' => User::factory()->create()->id, 'watchface_id' => $face->id,
            'developer_id' => $author->id, 'currency' => 'RUB', 'price' => 100.25,
            'developer_revenue' => 75.15, 'platform_revenue' => 25.10, 'bonus_spent_points' => 10,
            'confirmed_at' => $date, 'order_id' => uniqid('order-'),
        ]);
        $sale->forceFill(['created_at' => $date])->save();
    }

    public function test_periods_shares_and_developer_filter(): void
    {
        $this->loginAdmin();
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->sale($a, '2025-12-31 23:59:59', ['refunded_at' => '2026-01-02 00:00:00']);
        $this->sale($b, '2026-01-02 23:59:59');
        $this->sale($b, '2026-01-01', ['is_admin_grant' => true]);
        $this->sale($b, '2026-01-01', ['price' => 0]);
        $this->sale($b, '2026-01-03');
        foreach (['day' => 3, 'month' => 2, 'year' => 2] as $group => $count) {
            $this->getJson(self::URL.$group)->assertOk()->assertJsonCount($count, 'periods')
                ->assertJsonCount(2, 'developers')->assertJsonPath('developers.0.id', $b->id)
                ->assertJsonPath('total.orders', 2)->assertJsonPath('total.refunds', 1)
                ->assertJsonPath('total.net', 10025)->assertJsonPath('total.developer', 7515)
                ->assertJsonPath('total.platform', 2510)->assertJsonPath('total.bonus', 10);
        }
        $this->getJson(self::URL.'day&developer_id='.$a->id)->assertOk()
            ->assertJsonPath('periods.1.net', 0)->assertJsonPath('periods.2.net', -10025)
            ->assertJsonPath('total.net', 0)->assertJsonCount(1, 'developers');
        $this->getJson('/api/admin/revenue?group=month&from=2026-01-01&to=2026-01-02&developer_id='.$a->id)
            ->assertJsonPath('total.net', -10025)->assertJsonPath('total.platform', -2510);
    }

    public function test_only_verified_vip_charges_and_refunds_once_per_order(): void
    {
        $this->loginAdmin();
        foreach (['CONFIRMED', 'CONFIRMED', 'AUTHORIZED', 'REFUNDED', 'REFUNDED', 'CONFIRMED'] as $i => $status) {
            $callback = TinkoffCallback::create([
                'order_id' => $i === 5 ? 'vip-user-invalid' : 'vip-charge-test',
                'status' => $status, 'token_valid' => $i !== 5, 'amount' => 12345, 'success' => true,
            ]);
            $callback->forceFill(['created_at' => $i < 3 ? '2025-12-31' : '2026-01-02'])->save();
        }
        $this->getJson(self::URL.'year')->assertOk()->assertJsonPath('total.orders', 1)
            ->assertJsonPath('periods.0.vip', 12345)->assertJsonPath('periods.1.platform', -12345)
            ->assertJsonPath('total.net', 0)->assertJsonPath('total.refunds', 1);
        $this->getJson(self::URL.'year&developer_id=1')->assertJsonPath('total.orders', 0);
    }
}
