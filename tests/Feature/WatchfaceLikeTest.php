<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceLike;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WatchfaceLikeTest extends TestCase
{
    use RefreshDatabase;

    private function createPublishedWatchface(): Watchface
    {
        $developer = User::factory()->create([
            'brand_name' => 'Like Studio',
        ]);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        return Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Likeable Face',
            'slug' => 'likeable-face-'.uniqid(),
            'description' => 'test',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);
    }

    public function test_guest_can_see_likes_count(): void
    {
        $watchface = $this->createPublishedWatchface();
        $user = User::factory()->create();
        WatchfaceLike::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
        ]);

        $response = $this->getJson("/api/watchfaces/{$watchface->id}/likes");

        $response->assertOk()
            ->assertJson([
                'likes_count' => 1,
            ])
            ->assertJsonMissingPath('liked');
    }

    public function test_authenticated_user_can_toggle_like(): void
    {
        $watchface = $this->createPublishedWatchface();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $like = $this->postJson("/api/watchfaces/{$watchface->id}/like/toggle");
        $like->assertCreated()
            ->assertJson([
                'liked' => true,
                'likes_count' => 1,
            ]);

        $this->assertDatabaseHas('watchface_likes', [
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
        ]);

        $unlike = $this->postJson("/api/watchfaces/{$watchface->id}/like/toggle");
        $unlike->assertOk()
            ->assertJson([
                'liked' => false,
                'likes_count' => 0,
            ]);

        $this->assertDatabaseMissing('watchface_likes', [
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
        ]);
    }

    public function test_store_and_destroy_like(): void
    {
        $watchface = $this->createPublishedWatchface();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson("/api/watchfaces/{$watchface->id}/like")
            ->assertCreated()
            ->assertJson(['liked' => true, 'likes_count' => 1]);

        $this->getJson("/api/watchfaces/{$watchface->id}/like")
            ->assertOk()
            ->assertJson(['liked' => true, 'likes_count' => 1]);

        $this->deleteJson("/api/watchfaces/{$watchface->id}/like")
            ->assertOk()
            ->assertJson(['liked' => false, 'likes_count' => 0]);
    }

    public function test_watchface_detail_includes_likes_count_and_liked(): void
    {
        $watchface = $this->createPublishedWatchface();
        $user = User::factory()->create();
        WatchfaceLike::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson("/api/watchface/{$watchface->slug}");

        $response->assertOk()
            ->assertJsonPath('likes_count', 1)
            ->assertJsonPath('liked', true);
    }

    public function test_guest_cannot_like(): void
    {
        $watchface = $this->createPublishedWatchface();

        $this->postJson("/api/watchfaces/{$watchface->id}/like")
            ->assertUnauthorized();
    }
}
