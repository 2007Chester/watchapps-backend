<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminDeveloperCountryTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'admin']);

        return $user;
    }

    public function test_admin_developer_detail_includes_country_code(): void
    {
        $admin = $this->createAdmin();
        $developer = User::factory()->create(['country_code' => 'DE']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/developers/{$developer->id}")
            ->assertOk()
            ->assertJsonPath('developer.country_code', 'DE');
    }

    public function test_admin_developers_list_includes_country_code(): void
    {
        $admin = $this->createAdmin();
        $developer = User::factory()->create(['country_code' => 'FR']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/developers')
            ->assertOk()
            ->assertJsonPath('data.0.country_code', 'FR');
    }
}
