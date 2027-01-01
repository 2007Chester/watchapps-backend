<?php

namespace Tests\Feature;

use App\Mail\DiscountNotification;
use App\Models\Favorite;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Services\NotificationService;
use App\Services\PushNotificationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

class FavoriteDiscountNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function createPublishedDiscountWatchface(): array
    {
        $developer = User::factory()->create([
            'brand_name' => 'Test Studio',
        ]);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $tz = 'Europe/Moscow';
        $start = Carbon::now($tz)->startOfDay();
        $end = $start->copy()->addDays(5)->endOfDay();

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Favorite Discount Face',
            'slug' => 'favorite-discount-face-'.uniqid(),
            'description' => 'test',
            'price' => 200,
            'discount_price' => 100,
            'discount_percent' => 50,
            'discount_start_at' => $start,
            'discount_end_at' => $end,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);

        return compact('developer', 'watchface');
    }

    public function test_discount_notification_goes_to_favorite_users_by_email(): void
    {
        Mail::fake();

        ['developer' => $developer, 'watchface' => $watchface] = $this->createPublishedDiscountWatchface();

        $favoriter = User::factory()->create([
            'notification_subscription_method' => 'email',
        ]);
        Favorite::create([
            'user_id' => $favoriter->id,
            'watchface_id' => $watchface->id,
        ]);

        $unrelated = User::factory()->create([
            'notification_subscription_method' => 'email',
        ]);

        app(NotificationService::class)->notifyDiscount($watchface);

        Mail::assertSent(DiscountNotification::class, function (DiscountNotification $mail) use ($favoriter, $watchface) {
            return $mail->hasTo($favoriter->email)
                && $mail->watchface->id === $watchface->id;
        });

        Mail::assertNotSent(DiscountNotification::class, function (DiscountNotification $mail) use ($unrelated) {
            return $mail->hasTo($unrelated->email);
        });
    }

    public function test_discount_notification_goes_to_favorite_users_by_push(): void
    {
        Mail::fake();

        ['developer' => $developer, 'watchface' => $watchface] = $this->createPublishedDiscountWatchface();

        $favoriter = User::factory()->create([
            'notification_subscription_method' => 'push',
        ]);
        Favorite::create([
            'user_id' => $favoriter->id,
            'watchface_id' => $watchface->id,
        ]);

        UserDevice::create([
            'user_id' => $favoriter->id,
            'device_type' => 'phone',
            'push_token' => 'fcm-token-favorite-1',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $push = Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')
            ->once()
            ->withArgs(function ($tokens, $title, $body) use ($watchface) {
                return in_array('fcm-token-favorite-1', $tokens, true)
                    && is_string($title)
                    && str_contains($title, 'Скидка')
                    && $body === $watchface->title;
            });

        $this->app->instance(PushNotificationService::class, $push);

        app(NotificationService::class)->notifyDiscount($watchface);

        Mail::assertNothingSent();
    }

    public function test_favoriter_who_is_also_subscriber_gets_one_email(): void
    {
        Mail::fake();

        ['developer' => $developer, 'watchface' => $watchface] = $this->createPublishedDiscountWatchface();

        $user = User::factory()->create([
            'notification_subscription_method' => 'email',
        ]);
        Favorite::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
        ]);
        Subscription::create([
            'user_id' => $user->id,
            'developer_id' => $developer->id,
        ]);

        app(NotificationService::class)->notifyDiscount($watchface);

        Mail::assertSent(DiscountNotification::class, 1);
        Mail::assertSent(DiscountNotification::class, function (DiscountNotification $mail) use ($user) {
            return $mail->hasTo($user->email);
        });
    }

    public function test_subscribers_and_favoriters_both_notified(): void
    {
        Mail::fake();

        ['developer' => $developer, 'watchface' => $watchface] = $this->createPublishedDiscountWatchface();

        $subscriber = User::factory()->create([
            'notification_subscription_method' => 'email',
        ]);
        Subscription::create([
            'user_id' => $subscriber->id,
            'developer_id' => $developer->id,
        ]);

        $favoriter = User::factory()->create([
            'notification_subscription_method' => 'email',
        ]);
        Favorite::create([
            'user_id' => $favoriter->id,
            'watchface_id' => $watchface->id,
        ]);

        app(NotificationService::class)->notifyDiscount($watchface);

        Mail::assertSent(DiscountNotification::class, 2);
        Mail::assertSent(DiscountNotification::class, fn (DiscountNotification $m) => $m->hasTo($subscriber->email));
        Mail::assertSent(DiscountNotification::class, fn (DiscountNotification $m) => $m->hasTo($favoriter->email));
    }

    public function test_notify_discount_if_not_sent_still_reaches_favoriters(): void
    {
        Mail::fake();

        ['watchface' => $watchface] = $this->createPublishedDiscountWatchface();

        $favoriter = User::factory()->create([
            'notification_subscription_method' => 'email',
        ]);
        Favorite::create([
            'user_id' => $favoriter->id,
            'watchface_id' => $watchface->id,
        ]);

        $this->assertNull($watchface->discount_notified_at);

        $sent = app(NotificationService::class)->notifyDiscountIfNotSent($watchface);
        $this->assertTrue($sent);

        $watchface->refresh();
        $this->assertNotNull($watchface->discount_notified_at);

        Mail::assertSent(DiscountNotification::class, fn (DiscountNotification $m) => $m->hasTo($favoriter->email));

        $sentAgain = app(NotificationService::class)->notifyDiscountIfNotSent($watchface->fresh());
        $this->assertFalse($sentAgain);
        Mail::assertSent(DiscountNotification::class, 1);
    }

    public function test_discount_notification_skips_subscribers_when_flag_is_off(): void
    {
        Mail::fake();

        ['watchface' => $watchface] = $this->createPublishedDiscountWatchface();
        $watchface->forceFill([
            'discount_notify_groups' => false,
            'discount_notify_subscribers' => false,
        ])->save();

        $favoriter = User::factory()->create([
            'notification_subscription_method' => 'email',
        ]);
        Favorite::create([
            'user_id' => $favoriter->id,
            'watchface_id' => $watchface->id,
        ]);

        app(NotificationService::class)->notifyDiscount($watchface->fresh());

        Mail::assertNothingSent();
    }
}
