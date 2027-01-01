<?php

namespace Tests\Feature;

use App\Models\Showcase;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminShowcaseTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);

        return $admin;
    }

    private function makePendingShowcase(): Showcase
    {
        $developer = User::factory()->create(['brand_name' => 'Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Face',
            'slug' => 'face-'.uniqid(),
            'description' => 't',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);
        $user = User::factory()->create();
        WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $user->id,
            'developer_id' => $developer->id,
            'price' => 100,
            'confirmed_at' => now(),
        ]);
        Storage::fake('public');
        $filename = 's-'.uniqid().'.jpg';
        Storage::disk('public')->put('uploads/'.$filename, 'img');
        $upload = Upload::create([
            'filename' => $filename,
            'original_name' => 'p.jpg',
            'mime' => 'image/jpeg',
            'size' => 10,
            'user_id' => $user->id,
        ]);

        return Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'caption' => 'Тест',
            'status' => Showcase::STATUS_PENDING,
        ]);
    }

    public function test_admin_can_list_and_moderate_showcases(): void
    {
        $admin = $this->makeAdmin();
        $showcase = $this->makePendingShowcase();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/showcases?status=pending')
            ->assertOk()
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('data.0.id', $showcase->id);

        $this->postJson("/api/admin/showcases/{$showcase->id}/approve")
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('showcase.status', 'approved');

        $this->assertEquals(Showcase::STATUS_APPROVED, $showcase->fresh()->status);
    }

    public function test_admin_can_reject_and_delete_showcase(): void
    {
        $admin = $this->makeAdmin();
        $showcase = $this->makePendingShowcase();
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/showcases/{$showcase->id}/reject", [
            'reason' => 'Не подходит',
        ])
            ->assertOk()
            ->assertJsonPath('showcase.status', 'rejected')
            ->assertJsonPath('showcase.rejection_reason', 'Не подходит');

        $this->deleteJson("/api/admin/showcases/{$showcase->id}")
            ->assertOk();

        $this->assertDatabaseMissing('showcases', ['id' => $showcase->id]);
    }

    public function test_non_admin_cannot_access_admin_showcases(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/admin/showcases')->assertForbidden();
    }

    public function test_admin_can_toggle_homepage_showcases(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/showcases/settings')
            ->assertOk()
            ->assertJsonPath('homepage_enabled', true);

        $this->putJson('/api/admin/showcases/settings', [
            'homepage_enabled' => false,
        ])
            ->assertOk()
            ->assertJsonPath('homepage_enabled', false);

        $this->getJson('/api/showcases/homepage')
            ->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonPath('data', []);

        $this->putJson('/api/admin/showcases/settings', [
            'homepage_enabled' => true,
        ])->assertOk();
    }
}
