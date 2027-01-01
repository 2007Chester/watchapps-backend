<?php

namespace Tests\Feature;

use App\Jobs\SendAdminAudienceBroadcastJob;
use App\Mail\AdminAudienceBroadcastMail;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserNotification;
use App\Models\UserRole;
use App\Services\AdminAudienceBroadcastService;
use App\Services\InAppNotificationService;
use App\Services\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminAudienceBroadcastTest extends TestCase
{
    use RefreshDatabase;

    public function test_developers_receive_push_and_email_without_other_users(): void
    {
        $developer = User::factory()->create([
            'notification_subscription_method' => 'push',
        ]);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        UserDevice::create([
            'user_id' => $developer->id,
            'device_type' => 'phone',
            'device_model' => 'dev',
            'push_token' => 'token-developer',
        ]);

        $banned = User::factory()->create();
        UserRole::create(['user_id' => $banned->id, 'role' => 'developer']);
        $banned->forceFill(['developer_banned_at' => now()])->save();
        UserDevice::create([
            'user_id' => $banned->id,
            'device_type' => 'phone',
            'device_model' => 'banned',
            'push_token' => 'token-banned',
        ]);

        $regular = User::factory()->create([
            'notification_subscription_method' => 'both',
        ]);
        UserDevice::create([
            'user_id' => $regular->id,
            'device_type' => 'phone',
            'device_model' => 'user',
            'push_token' => 'token-user',
        ]);

        $captured = [];
        $this->mock(PushNotificationService::class, function ($mock) use (&$captured) {
            $mock->shouldReceive('send')->once()->andReturnUsing(function ($tokens) use (&$captured) {
                $captured = $tokens;
            });
        });
        Mail::fake();

        $stats = app(AdminAudienceBroadcastService::class)->send(
            'developers',
            'Новость',
            'Текст для разработчиков',
            'https://watchapps.ru/dev',
            null,
        );

        $this->assertFalse($stats['groups']);
        $this->assertTrue($stats['report_bots']);
        $this->assertSame(0, $stats['telegram_chats']);
        $this->assertSame(0, $stats['max_chats']);
        $this->assertFalse($stats['vk']);
        $this->assertSame(1, $stats['email_sent']);
        $this->assertSame(['token-developer'], array_values($captured));

        Mail::assertSent(AdminAudienceBroadcastMail::class, function (AdminAudienceBroadcastMail $mail) use ($developer) {
            return $mail->hasTo($developer->email)
                && $mail->title === 'Новость'
                && $mail->url === 'https://watchapps.ru/dev';
        });
        Mail::assertNotSent(AdminAudienceBroadcastMail::class, function (AdminAudienceBroadcastMail $mail) use ($regular, $banned) {
            return $mail->hasTo($regular->email) || $mail->hasTo($banned->email);
        });

        $this->assertSame(1, UserNotification::query()->where('type', 'admin_broadcast')->count());
        $notice = UserNotification::query()->where('user_id', $developer->id)->first();
        $this->assertNotNull($notice);
        $action = app(InAppNotificationService::class)->resolveAction($notice);
        $this->assertSame('url', $action['kind']);
        $this->assertSame('https://watchapps.ru/dev', $action['path']);
    }

    public function test_everyone_respects_subscription_and_does_not_email_push_only(): void
    {
        $both = User::factory()->create([
            'notification_subscription_method' => 'both',
        ]);
        UserDevice::create([
            'user_id' => $both->id,
            'device_type' => 'phone',
            'device_model' => 'both',
            'push_token' => 'token-both',
        ]);

        $emailOnly = User::factory()->create([
            'notification_subscription_method' => 'email',
        ]);

        $pushOnly = User::factory()->create([
            'notification_subscription_method' => 'push',
        ]);
        UserDevice::create([
            'user_id' => $pushOnly->id,
            'device_type' => 'phone',
            'device_model' => 'push',
            'push_token' => 'token-push',
        ]);

        $optedOut = User::factory()->create([
            'notification_subscription_method' => 'both',
        ]);
        $optedOut->forceFill(['email_marketing_opted_out_at' => now()])->save();

        $captured = [];
        $this->mock(PushNotificationService::class, function ($mock) use (&$captured) {
            $mock->shouldReceive('send')->once()->andReturnUsing(function ($tokens) use (&$captured) {
                $captured = $tokens;
            });
        });
        Mail::fake();

        $stats = app(AdminAudienceBroadcastService::class)->send(
            'all',
            'Всем',
            'Общий текст',
            null,
            null,
        );

        $this->assertTrue($stats['groups']);
        $this->assertSame(0, $stats['telegram_chats']);
        $this->assertSame(0, $stats['max_chats']);
        $this->assertFalse($stats['vk']);
        $this->assertSame(2, $stats['email_sent']);
        sort($captured);
        $this->assertSame(['token-both', 'token-push'], array_values($captured));

        Mail::assertSent(AdminAudienceBroadcastMail::class, fn (AdminAudienceBroadcastMail $mail) => $mail->hasTo($both->email));
        Mail::assertSent(AdminAudienceBroadcastMail::class, fn (AdminAudienceBroadcastMail $mail) => $mail->hasTo($emailOnly->email));
        Mail::assertNotSent(AdminAudienceBroadcastMail::class, fn (AdminAudienceBroadcastMail $mail) => $mail->hasTo($pushOnly->email));
        Mail::assertNotSent(AdminAudienceBroadcastMail::class, fn (AdminAudienceBroadcastMail $mail) => $mail->hasTo($optedOut->email));
    }

    public function test_admin_queues_audience_broadcast(): void
    {
        Bus::fake();
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/notifications/audience', [
            'audience' => 'all',
            'title' => 'Заголовок',
            'body' => 'Текст',
            'url' => 'https://watchapps.ru/catalog',
        ])->assertOk()
            ->assertJsonPath('queued', true);

        Bus::assertDispatched(SendAdminAudienceBroadcastJob::class, function (SendAdminAudienceBroadcastJob $job) {
            return $job->audience === 'all'
                && $job->title === 'Заголовок'
                && $job->url === 'https://watchapps.ru/catalog'
                && $job->queue === 'watchapps';
        });
    }

    public function test_audience_broadcast_requires_title_and_admin(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/admin/notifications/audience', [
            'audience' => 'developers',
            'title' => 'Заголовок',
            'body' => 'Текст',
        ])->assertForbidden();

        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/notifications/audience', [
            'audience' => 'developers',
            'body' => 'Текст',
        ])->assertStatus(422);
    }
}
