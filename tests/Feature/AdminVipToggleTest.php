<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminVipToggleTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $user = User::factory()->create([
            'is_vip' => false,
            'vip_expires_at' => null,
        ]);
        UserRole::create(['user_id' => $user->id, 'role' => 'admin']);

        return $user;
    }

    public function test_admin_can_toggle_own_vip(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $on = $this->postJson('/api/admin/me/vip', ['enabled' => true]);
        $on->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_vip', true);

        $admin->refresh();
        $this->assertTrue($admin->isVip());
        $this->assertNull($admin->vip_expires_at);

        $off = $this->postJson('/api/admin/me/vip', ['enabled' => false]);
        $off->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_vip', false);

        $admin->refresh();
        $this->assertFalse($admin->isVip());
    }

    public function test_admin_can_toggle_user_vip(): void
    {
        $admin = $this->createAdmin();
        $user = User::factory()->create(['is_vip' => false]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/users/{$user->id}/vip", ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('is_vip', true);

        $user->refresh();
        $this->assertTrue($user->isVip());

        $this->postJson("/api/admin/users/{$user->id}/vip", ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('is_vip', false);

        $user->refresh();
        $this->assertFalse($user->isVip());
    }

    public function test_non_admin_cannot_toggle_vip(): void
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'user']);
        Sanctum::actingAs($user);

        $this->postJson('/api/admin/me/vip', ['enabled' => true])
            ->assertForbidden();
    }

    public function test_users_list_includes_vip_flag(): void
    {
        $admin = $this->createAdmin();
        $admin->forceFill(['is_vip' => true, 'vip_expires_at' => null])->save();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/users?q='.$admin->id)
            ->assertOk()
            ->assertJsonPath('data.0.is_vip', true);
    }
}
