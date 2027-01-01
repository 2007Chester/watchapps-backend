<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WatchPreviewPreferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_authenticated_users_can_sync_their_last_watch_frame(): void
    {
        $this->putJson('/api/auth/watch-preview', ['frame_id' => 'galaxyWatch7'])
            ->assertUnauthorized();

        $user = User::factory()->create();
        $other = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/auth/user')->assertOk()->assertJsonPath('last_watch_frame_id', null);
        $this->putJson('/api/auth/watch-preview', [
            'frame_id' => 'galaxyWatch7',
            'user_id' => $other->id,
        ])->assertNoContent();
        $this->getJson('/api/auth/user')->assertOk()->assertJsonPath('last_watch_frame_id', 'galaxyWatch7');

        $this->putJson('/api/auth/watch-preview', ['frame_id' => 'gwgalaxy8classicblack'])
            ->assertNoContent();
        $this->putJson('/api/auth/watch-preview', ['frame_id' => '../../invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors(['frame_id']);

        $this->getJson('/api/auth/user')->assertOk()->assertJsonPath('last_watch_frame_id', 'gwgalaxy8classicblack');
        $this->assertNull($other->fresh()->last_watch_frame_id);
    }
}
