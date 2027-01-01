<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WearRevenueComplicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_user_sees_neither_complication(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/device/revenue-complication')
            ->assertOk()
            ->assertJsonPath('developer', null)
            ->assertJsonPath('platform', null);
    }

    public function test_unverified_or_banned_developer_does_not_see_income(): void
    {
        $unverified = User::factory()->create();
        UserRole::create(['user_id' => $unverified->id, 'role' => 'developer']);

        $this->actingAs($unverified, 'sanctum')
            ->getJson('/api/device/revenue-complication')
            ->assertOk()
            ->assertJsonPath('developer', null);

        $banned = $this->approvedDeveloper();
        $banned->forceFill(['developer_banned_at' => now()])->save();

        $this->actingAs($banned, 'sanctum')
            ->getJson('/api/device/revenue-complication')
            ->assertOk()
            ->assertJsonPath('developer', null);
    }

    public function test_approved_developer_sees_own_day_and_month_revenue(): void
    {
        $developer = $this->approvedDeveloper();
        $watchface = $this->watchface($developer);
        $this->sale($watchface, 150, 50, now());
        $older = now()->startOfMonth();
        $monthTotal = 150;
        if (! $older->isSameDay(now())) {
            $this->sale($watchface, 100, 20, $older);
            $monthTotal = 250;
        }
        $this->sale($watchface, 999, 999, now(), refunded: true);
        $this->sale($watchface, 777, 777, now(), grant: true);

        $other = $this->approvedDeveloper();
        $this->sale($this->watchface($other), 40, 30, now());

        $this->actingAs($developer, 'sanctum')
            ->getJson('/api/device/revenue-complication')
            ->assertOk()
            ->assertJsonPath('developer.today', 150)
            ->assertJsonPath('developer.month', $monthTotal)
            ->assertJsonPath('platform', null);
    }

    public function test_admin_sees_platform_revenue_and_developer_revenue_when_also_approved(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        $developer = $this->approvedDeveloper();
        $watchface = $this->watchface($developer);
        $this->sale($watchface, 150, 50, now());
        $older = now()->startOfMonth();
        $monthPlatform = 50;
        if (! $older->isSameDay(now())) {
            $this->sale($watchface, 100, 20, $older);
            $monthPlatform = 70;
        }

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/device/revenue-complication')
            ->assertOk()
            ->assertJsonPath('developer', null)
            ->assertJsonPath('platform.today', 50)
            ->assertJsonPath('platform.month', $monthPlatform);

        UserRole::create(['user_id' => $admin->id, 'role' => 'developer']);
        $admin->forceFill(['developer_verified_by_admin' => true])->save();
        $own = $this->watchface($admin);
        $this->sale($own, 10, 5, now());

        $this->actingAs($admin->fresh(), 'sanctum')
            ->getJson('/api/device/revenue-complication')
            ->assertOk()
            ->assertJsonPath('developer.today', 10)
            ->assertJsonPath('platform.today', 55);
    }

    private function approvedDeveloper(): User
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'developer']);
        $user->forceFill(['developer_verified_by_admin' => true])->save();

        return $user;
    }

    private function watchface(User $developer): Watchface
    {
        return Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Face',
            'slug' => 'face-'.uniqid(),
            'description' => 'desc',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);
    }

    private function sale(
        Watchface $watchface,
        float $developerRevenue,
        float $platformRevenue,
        $createdAt,
        bool $refunded = false,
        bool $grant = false,
    ): void {
        $buyer = User::factory()->create();
        $sale = WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $watchface->developer_id,
            'price' => $developerRevenue + $platformRevenue,
            'currency' => 'RUB',
            'order_id' => 'ord-'.uniqid(),
            'developer_revenue' => $developerRevenue,
            'platform_revenue' => $platformRevenue,
            'platform_fee_percent' => 30,
            'confirmed_at' => $createdAt,
            'is_admin_grant' => $grant,
            'refunded_at' => $refunded ? $createdAt : null,
        ]);
        $sale->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();
    }
}
