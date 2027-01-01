<?php

namespace Tests\Feature;

use App\Jobs\SendEditorChoiceBroadcastJob;
use App\Mail\EditorChoiceWatchfaceNotification;
use App\Models\BroadcastCampaign;
use App\Models\BroadcastCampaignEvent;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceFile;
use App\Services\NotificationService;
use App\Services\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class EditorChoiceBroadcastTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'admin']);

        return $user;
    }

    private function createPublishedWatchfaceWithIcon(): Watchface
    {
        $developer = User::factory()->create(['brand_name' => 'Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Editor Choice Face',
            'slug' => 'editor-choice-face-'.uniqid(),
            'description' => 'test',
            'price' => 150,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);

        $filename = 'icon-test-'.uniqid().'.png';
        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        // минимальный валидный PNG 1x1
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        file_put_contents($dir.'/'.$filename, $png);

        $upload = Upload::create([
            'user_id' => $developer->id,
            'filename' => $filename,
            'original_name' => 'icon-test.png',
            'mime' => 'image/png',
            'size' => strlen($png),
        ]);

        WatchfaceFile::create([
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'type' => 'icon',
            'sort_order' => 0,
        ]);

        return $watchface->fresh(['files.upload', 'developer']);
    }

    public function test_admin_can_send_editor_choice_broadcast(): void
    {
        config(['app.asset_url' => 'https://watchapps.ru']);
        Queue::fake();

        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $watchface = $this->createPublishedWatchfaceWithIcon();

        $response = $this->postJson('/api/admin/broadcast-campaigns/editor-choice', [
            'watchface_id' => $watchface->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('campaign.type', 'editor_choice')
            ->assertJsonPath('campaign.status', 'sending');

        Queue::assertPushed(SendEditorChoiceBroadcastJob::class, function (SendEditorChoiceBroadcastJob $job) {
            return true;
        });

        $this->assertSame(1, BroadcastCampaign::query()->count());
        $campaign = BroadcastCampaign::query()->first();
        $this->assertSame($watchface->id, $campaign->watchface_id);
        $this->assertSame($admin->id, $campaign->created_by_admin_id);
        $this->assertSame(BroadcastCampaign::STATUS_SENDING, $campaign->status);
    }

    public function test_editor_choice_broadcast_job_completes_campaign(): void
    {
        config(['app.asset_url' => 'https://watchapps.ru']);
        Mail::fake();

        $push = Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')->once();
        $this->app->instance(PushNotificationService::class, $push);

        $admin = $this->createAdmin();
        $watchface = $this->createPublishedWatchfaceWithIcon();

        $recipient = User::factory()->create(['email' => 'user@example.com']);
        UserDevice::create([
            'user_id' => $recipient->id,
            'device_id' => 'dev-1',
            'push_token' => 'token-abc',
        ]);

        $campaign = BroadcastCampaign::create([
            'type' => BroadcastCampaign::TYPE_EDITOR_CHOICE,
            'watchface_id' => $watchface->id,
            'title' => 'Выбор редакции: test',
            'status' => BroadcastCampaign::STATUS_SENDING,
            'created_by_admin_id' => $admin->id,
        ]);

        $job = new SendEditorChoiceBroadcastJob($campaign->id);
        $job->handle(app(\App\Services\EditorChoiceBroadcastService::class));

        $campaign->refresh();
        $this->assertSame(BroadcastCampaign::STATUS_SENT, $campaign->status);
        $this->assertNotNull($campaign->sent_at);
        $this->assertSame(1, $campaign->stats['push_tokens'] ?? 0);

        Mail::assertSent(EditorChoiceWatchfaceNotification::class, function (EditorChoiceWatchfaceNotification $mail) use ($recipient) {
            return $mail->hasTo($recipient->email);
        });
    }

    public function test_editor_choice_email_and_push_not_duplicated_for_same_campaign(): void
    {
        config(['app.asset_url' => 'https://watchapps.ru']);
        Cache::flush();
        Mail::fake();

        $watchface = $this->createPublishedWatchfaceWithIcon();
        $recipient = User::factory()->create(['email' => 'dup-user@example.com']);

        $service = app(NotificationService::class);
        $service->notifyEditorChoiceWatchface($watchface, 501);
        $service->notifyEditorChoiceWatchface($watchface, 501);

        $sentToRecipient = collect(Mail::sent(EditorChoiceWatchfaceNotification::class))
            ->filter(fn (EditorChoiceWatchfaceNotification $mail) => $mail->hasTo($recipient->email))
            ->count();
        $this->assertSame(1, $sentToRecipient);
    }

    public function test_non_published_watchface_rejected(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Draft',
            'slug' => 'draft-'.uniqid(),
            'description' => 'x',
            'price' => 10,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'draft',
        ]);

        $this->postJson('/api/admin/broadcast-campaigns/editor-choice', [
            'watchface_id' => $watchface->id,
        ])->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_admin_can_list_campaigns_with_interaction_stats(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $watchface = $this->createPublishedWatchfaceWithIcon();
        $campaign = BroadcastCampaign::create([
            'type' => BroadcastCampaign::TYPE_EDITOR_CHOICE,
            'watchface_id' => $watchface->id,
            'title' => 'Выбор редакции: test',
            'status' => BroadcastCampaign::STATUS_SENT,
            'created_by_admin_id' => $admin->id,
            'stats' => [
                'push_tokens' => 5,
                'email_sent' => 10,
                'telegram_chats' => 2,
                'max_chats' => 1,
                'telegram_sent' => true,
                'max_sent' => true,
                'errors' => 0,
            ],
            'sent_at' => now(),
        ]);

        BroadcastCampaignEvent::recordOnce($campaign, 'opened', null, 'client-1', 'push');
        BroadcastCampaignEvent::recordOnce($campaign, 'clicked', null, 'client-1', 'push');
        BroadcastCampaignEvent::recordOnce($campaign, 'clicked', null, 'client-2', 'email');

        $list = $this->getJson('/api/admin/broadcast-campaigns');
        $list->assertOk()
            ->assertJsonPath('data.0.id', $campaign->id)
            ->assertJsonPath('data.0.sent.push_tokens', 5)
            ->assertJsonPath('data.0.sent.email_sent', 10)
            ->assertJsonPath('data.0.interactions.opened', 1)
            ->assertJsonPath('data.0.interactions.clicked', 2);
    }

    public function test_public_can_record_campaign_event(): void
    {
        $watchface = $this->createPublishedWatchfaceWithIcon();
        $campaign = BroadcastCampaign::create([
            'type' => BroadcastCampaign::TYPE_EDITOR_CHOICE,
            'watchface_id' => $watchface->id,
            'title' => 'Выбор редакции',
            'status' => BroadcastCampaign::STATUS_SENT,
            'stats' => [],
            'sent_at' => now(),
        ]);

        $this->postJson('/api/broadcast-campaigns/'.$campaign->id.'/event', [
            'event' => 'clicked',
            'channel' => 'push',
        ], [
            'X-Client-Id' => 'android-device-1',
        ])->assertOk()
            ->assertJsonPath('recorded', true);

        // повтор не дублируется
        $this->postJson('/api/broadcast-campaigns/'.$campaign->id.'/event', [
            'event' => 'clicked',
            'channel' => 'push',
        ], [
            'X-Client-Id' => 'android-device-1',
        ])->assertOk()
            ->assertJsonPath('recorded', false);

        $this->assertSame(1, BroadcastCampaignEvent::query()->count());
    }

    public function test_non_admin_cannot_send_broadcast(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $watchface = $this->createPublishedWatchfaceWithIcon();

        $this->postJson('/api/admin/broadcast-campaigns/editor-choice', [
            'watchface_id' => $watchface->id,
        ])->assertForbidden();
    }
}
