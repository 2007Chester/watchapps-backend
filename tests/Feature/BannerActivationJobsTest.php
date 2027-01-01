<?php

namespace Tests\Feature;

use App\Jobs\SendBannerActivationEmailsJob;
use App\Jobs\SendBannerActivationNotificationsJob;
use App\Mail\EditorChoiceBannerNotification;
use App\Models\Banner;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BannerActivationJobsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.broadcast_bot_token' => '',
            'services.telegram.bot_token' => '',
            'services.max.bot_token' => '',
        ]);
    }

    public function test_activation_job_queues_email_after_messengers(): void
    {
        Queue::fake();
        Mail::fake();

        $user = User::factory()->create(['email' => 'banner-user@example.com']);
        $banner = Banner::create([
            'title' => 'Индустриальные',
            'slug' => 'industrial-test',
            'slot' => Banner::SLOT_AFTER_TOP,
            'is_active' => true,
            'notify_push_on_activate' => false,
            'notify_email_on_activate' => true,
            'notify_telegram_on_activate' => true,
            'notify_max_on_activate' => true,
        ]);

        (new SendBannerActivationNotificationsJob($banner->id))
            ->handle(app(NotificationService::class));

        Mail::assertNothingSent();
        Queue::assertPushed(SendBannerActivationEmailsJob::class, 1);

        $banner->refresh();
        $result = $banner->last_activation_notification_result;
        $this->assertTrue($result['email']['requested']);
        $this->assertTrue($result['email']['queued']);
        $this->assertSame(1, $result['email']['recipients_count']);
        $this->assertSame(0, $result['email']['sent_count']);
        $this->assertTrue($result['telegram']['requested']);
        $this->assertTrue($result['max']['requested']);
    }

    public function test_email_job_sends_mail_and_updates_result(): void
    {
        Mail::fake();

        User::factory()->create(['email' => 'one@example.com']);
        User::factory()->create(['email' => 'two@example.com']);
        $banner = Banner::create([
            'title' => 'Индустриальные',
            'slug' => 'industrial-email',
            'slot' => Banner::SLOT_AFTER_NEW,
            'is_active' => true,
            'notify_email_on_activate' => true,
            'last_activation_notification_result' => [
                'sent_at' => now()->toIso8601String(),
                'email' => [
                    'requested' => true,
                    'queued' => true,
                    'recipients_count' => 2,
                    'sent_count' => 0,
                    'errors' => [],
                ],
                'telegram' => ['requested' => true, 'sent' => true, 'error' => null],
                'max' => ['requested' => true, 'sent' => true, 'error' => null],
            ],
        ]);

        (new SendBannerActivationEmailsJob($banner->id))
            ->handle(app(NotificationService::class));

        Mail::assertSent(EditorChoiceBannerNotification::class, 2);

        $banner->refresh();
        $email = $banner->last_activation_notification_result['email'];
        $this->assertFalse($email['queued']);
        $this->assertSame(2, $email['sent_count']);
        $this->assertTrue($banner->last_activation_notification_result['telegram']['sent']);
        $this->assertTrue($banner->last_activation_notification_result['max']['sent']);
    }

    public function test_activation_job_skips_email_queue_when_disabled(): void
    {
        Queue::fake();

        Banner::create([
            'title' => 'Без email',
            'slug' => 'no-email',
            'slot' => Banner::SLOT_AFTER_TOP,
            'is_active' => true,
            'notify_push_on_activate' => false,
            'notify_email_on_activate' => false,
            'notify_telegram_on_activate' => false,
            'notify_max_on_activate' => false,
        ]);

        $banner = Banner::where('slug', 'no-email')->first();
        (new SendBannerActivationNotificationsJob($banner->id))
            ->handle(app(NotificationService::class));

        Queue::assertNotPushed(SendBannerActivationEmailsJob::class);
        $this->assertFalse($banner->fresh()->last_activation_notification_result['email']['requested']);
    }
}
