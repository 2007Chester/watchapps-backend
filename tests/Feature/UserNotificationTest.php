<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserNotification;
use App\Models\UserRole;
use App\Services\InAppNotificationService;
use App\Services\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class UserNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_list_and_mark_notifications(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $inbox = app(InAppNotificationService::class);
        $n1 = $inbox->notify($user->id, 'test', 'Заголовок 1', 'Текст 1', ['type' => 'test']);
        $n2 = $inbox->notify($user->id, 'test', 'Заголовок 2', 'Текст 2', ['type' => 'test']);

        $this->assertNotNull($n1);
        $this->assertNotNull($n2);

        $list = $this->getJson('/api/notifications');
        $list->assertOk()
            ->assertJsonPath('meta.unread_count', 2)
            ->assertJsonPath('meta.retention.unread_days', 30)
            ->assertJsonPath('meta.retention.read_days', 7)
            ->assertJsonCount(2, 'data');

        $count = $this->getJson('/api/notifications/unread-count');
        $count->assertOk()->assertJsonPath('unread_count', 2);

        $this->postJson("/api/notifications/{$n1->id}/read")
            ->assertOk()
            ->assertJsonPath('unread_count', 1);

        $this->assertNotNull($n1->fresh()->read_at);

        $this->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        $this->assertNotNull($n2->fresh()->read_at);
    }

    public function test_notifications_are_isolated_per_user(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        app(InAppNotificationService::class)->notify($a->id, 'test', 'A', 'body');
        app(InAppNotificationService::class)->notify($b->id, 'test', 'B', 'body');

        Sanctum::actingAs($a);
        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'A');
    }

    public function test_prune_removes_old_unread_and_stale_read(): void
    {
        $user = User::factory()->create();
        $oldUnread = UserNotification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Старое непрочитанное',
            'body' => 'body',
        ]);
        UserNotification::query()->whereKey($oldUnread->id)->update([
            'created_at' => now()->subDays(31),
            'updated_at' => now()->subDays(31),
        ]);

        $staleRead = UserNotification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Старое прочитанное',
            'body' => 'body',
            'read_at' => now()->subDays(8),
        ]);
        UserNotification::query()->whereKey($staleRead->id)->update([
            'created_at' => now()->subDays(10),
            'updated_at' => now()->subDays(8),
            'read_at' => now()->subDays(8),
        ]);

        $freshRead = UserNotification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Свежее прочитанное',
            'body' => 'body',
            'read_at' => now()->subDays(1),
        ]);

        $freshUnread = UserNotification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Свежее непрочитанное',
            'body' => 'body',
        ]);

        $deleted = app(InAppNotificationService::class)->pruneExpired();
        $this->assertGreaterThanOrEqual(2, $deleted);
        $this->assertNull(UserNotification::find($oldUnread->id));
        $this->assertNull(UserNotification::find($staleRead->id));
        $this->assertNotNull(UserNotification::find($freshRead->id));
        $this->assertNotNull(UserNotification::find($freshUnread->id));
    }

    public function test_user_cap_trims_oldest_read_first(): void
    {
        $user = User::factory()->create();
        $inbox = app(InAppNotificationService::class);

        for ($i = 0; $i < UserNotification::MAX_PER_USER + 5; $i++) {
            $n = $inbox->notify($user->id, 'test', "N$i", 'body');
            if ($i < 10 && $n) {
                $n->forceFill(['read_at' => now()])->save();
            }
        }

        $this->assertLessThanOrEqual(
            UserNotification::MAX_PER_USER,
            UserNotification::query()->where('user_id', $user->id)->count()
        );
    }

    public function test_action_prefers_showcase_over_watchface_slug(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $inbox = app(InAppNotificationService::class);
        $n = $inbox->notify($user->id, 'watchface_showcase', 'Новый обзор', 'body', [
            'showcase_id' => '42',
            'slug' => 'some-face',
            'navigate_to' => 'showcase',
        ]);

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.action.kind', 'showcase')
            ->assertJsonPath('data.0.action.path', '/showcases/42');

        $this->assertNotNull($n);
    }

    public function test_clear_read_and_delete(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $inbox = app(InAppNotificationService::class);
        $read = $inbox->notify($user->id, 'test', 'R', 'body');
        $unread = $inbox->notify($user->id, 'test', 'U', 'body');
        $read->forceFill(['read_at' => now()])->save();

        $this->deleteJson('/api/notifications/read')
            ->assertOk()
            ->assertJsonPath('deleted', 1);

        $this->assertNull(UserNotification::find($read->id));
        $this->assertNotNull(UserNotification::find($unread->id));

        $this->deleteJson("/api/notifications/{$unread->id}")
            ->assertOk();
        $this->assertNull(UserNotification::find($unread->id));
    }

    public function test_admin_can_message_developer(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);

        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        UserDevice::create([
            'user_id' => $developer->id,
            'device_type' => 'phone',
            'push_token' => 'fcm-dev-msg',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $push = Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')
            ->once()
            ->withArgs(function ($tokens, $title, $body, $image, $data) {
                return in_array('fcm-dev-msg', $tokens, true)
                    && $title === 'Важно'
                    && ($data['type'] ?? null) === 'admin_message';
            });
        $this->app->instance(PushNotificationService::class, $push);

        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/developers/{$developer->id}/message", [
            'title' => 'Важно',
            'body' => 'Проверьте платежные данные',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $developer->id,
            'type' => 'admin_message',
            'title' => 'Важно',
        ]);
    }

    public function test_push_also_creates_in_app_notification(): void
    {
        $user = User::factory()->create([
            'notification_subscription_method' => 'push',
        ]);
        UserDevice::create([
            'user_id' => $user->id,
            'device_type' => 'phone',
            'push_token' => 'token-inbox-1',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $push = Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')->once();
        $this->app->instance(PushNotificationService::class, $push);

        $service = app(\App\Services\NotificationService::class);
        $ref = new \ReflectionClass($service);
        $method = $ref->getMethod('sendPushWithInbox');
        $method->setAccessible(true);
        $method->invoke(
            $service,
            ['token-inbox-1'],
            'Тест',
            'Тело',
            null,
            ['type' => 'watchface_update', 'slug' => 'demo']
        );

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $user->id,
            'type' => 'watchface_update',
            'title' => 'Тест',
        ]);
    }
}
