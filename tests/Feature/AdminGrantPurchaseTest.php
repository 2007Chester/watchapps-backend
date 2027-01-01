<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminGrantPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'admin']);

        return $user;
    }

    private function createWatchface(): array
    {
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Grant Test Face',
            'slug' => 'grant-test-face-'.uniqid(),
            'price' => 99,
            'is_free' => false,
            'status' => 'published',
        ]);

        return compact('developer', 'watchface');
    }

    public function test_admin_can_grant_watchface_to_user(): void
    {
        $admin = $this->createAdmin();
        $buyer = User::factory()->create();
        ['watchface' => $watchface] = $this->createWatchface();

        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/admin/purchases/grant', [
            'user_id' => $buyer->id,
            'watchface_id' => $watchface->id,
            'reason' => 'Оплата прошла, sale не создался',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('sale.user_id', $buyer->id)
            ->assertJsonPath('sale.watchface_id', $watchface->id)
            ->assertJsonPath('sale.is_admin_grant', true);

        $this->assertDatabaseHas('watchface_sales', [
            'user_id' => $buyer->id,
            'watchface_id' => $watchface->id,
            'is_admin_grant' => 1,
            'price' => 0,
            'developer_revenue' => 0,
        ]);
    }

    public function test_grant_is_idempotent_when_already_owned(): void
    {
        $admin = $this->createAdmin();
        $buyer = User::factory()->create();
        ['watchface' => $watchface] = $this->createWatchface();

        WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $watchface->developer_id,
            'price' => 99,
            'currency' => 'RUB',
            'developer_revenue' => 69.3,
            'platform_revenue' => 29.7,
            'platform_fee_percent' => 0.3,
            'confirmed_at' => now(),
            'is_admin_grant' => false,
        ]);

        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/purchases/grant', [
            'user_id' => $buyer->id,
            'watchface_id' => $watchface->id,
            'reason' => 'Повторная попытка выдачи',
        ])->assertStatus(422)
            ->assertJsonPath('already_owned', true);
    }

    public function test_admin_can_revoke_granted_access(): void
    {
        $admin = $this->createAdmin();
        $buyer = User::factory()->create();
        ['watchface' => $watchface] = $this->createWatchface();

        Sanctum::actingAs($admin);
        $grant = $this->postJson('/api/admin/purchases/grant', [
            'user_id' => $buyer->id,
            'watchface_id' => $watchface->id,
            'reason' => 'Компенсация после сбоя',
        ])->assertCreated()->json('sale');

        $this->postJson("/api/admin/purchases/{$grant['id']}/revoke-grant", [
            'reason' => 'Выдано по ошибке',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertNotNull(WatchfaceSale::find($grant['id'])?->refunded_at);
        $this->assertFalse(
            WatchfaceSale::active()
                ->where('user_id', $buyer->id)
                ->where('watchface_id', $watchface->id)
                ->exists()
        );
    }

    public function test_non_admin_cannot_grant(): void
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'user']);
        ['watchface' => $watchface] = $this->createWatchface();

        Sanctum::actingAs($user);

        $this->postJson('/api/admin/purchases/grant', [
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'reason' => 'Попытка без прав админа',
        ])->assertStatus(403);
    }
}
