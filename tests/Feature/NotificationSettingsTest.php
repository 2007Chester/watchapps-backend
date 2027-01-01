<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_get_and_update_showcase_notification_prefs(): void
    {
        $user = User::factory()->create([
            'notification_subscription_method' => 'email',
        ]);
        Sanctum::actingAs($user);

        $this->getJson('/api/auth/notification-settings')
            ->assertOk()
            ->assertJsonPath('notification_subscription_method', 'email')
            ->assertJsonPath('notify_showcase_engagement', true)
            ->assertJsonPath('notify_watchface_showcase', true)
            ->assertJsonPath('is_developer', false);

        $this->putJson('/api/auth/notification-settings', [
            'notification_subscription_method' => 'both',
            'notify_showcase_engagement' => false,
            'notify_watchface_showcase' => false,
        ])
            ->assertOk()
            ->assertJsonPath('notification_subscription_method', 'both')
            ->assertJsonPath('notify_showcase_engagement', false)
            ->assertJsonPath('is_developer', false);

        $fresh = $user->fresh();
        $this->assertSame('both', $fresh->notification_subscription_method);
        $this->assertFalse((bool) $fresh->notify_showcase_engagement);
        // у обычного пользователя настройка разработчика не меняется
        $this->assertTrue((bool) $fresh->notify_watchface_showcase);
    }

    public function test_developer_can_toggle_watchface_showcase_pref(): void
    {
        $developer = User::factory()->create([
            'notification_subscription_method' => 'push',
        ]);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        Sanctum::actingAs($developer);

        $this->getJson('/api/auth/notification-settings')
            ->assertOk()
            ->assertJsonPath('is_developer', true);

        $this->putJson('/api/auth/notification-settings', [
            'notification_subscription_method' => 'push',
            'notify_showcase_engagement' => true,
            'notify_watchface_showcase' => false,
        ])
            ->assertOk()
            ->assertJsonPath('notify_watchface_showcase', false)
            ->assertJsonPath('is_developer', true);

        $this->assertFalse((bool) $developer->fresh()->notify_watchface_showcase);
    }
}
