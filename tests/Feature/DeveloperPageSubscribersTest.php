<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeveloperPageSubscribersTest extends TestCase
{
    use RefreshDatabase;

    public function test_developer_watchfaces_includes_subscribers_count(): void
    {
        $developer = User::factory()->create([
            'brand_name' => 'Studio',
        ]);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $subscriberA = User::factory()->create();
        $subscriberB = User::factory()->create();
        Subscription::create([
            'user_id' => $subscriberA->id,
            'developer_id' => $developer->id,
        ]);
        Subscription::create([
            'user_id' => $subscriberB->id,
            'developer_id' => $developer->id,
        ]);

        $this->getJson("/api/developer/{$developer->id}/watchfaces")
            ->assertOk()
            ->assertJsonPath('developer.id', $developer->id)
            ->assertJsonPath('developer.subscribers_count', 2);
    }

    public function test_developer_without_subscribers_returns_zero(): void
    {
        $developer = User::factory()->create([
            'brand_name' => 'Empty Studio',
        ]);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $this->getJson("/api/developer/{$developer->id}/watchfaces")
            ->assertOk()
            ->assertJsonPath('developer.subscribers_count', 0);
    }
}
