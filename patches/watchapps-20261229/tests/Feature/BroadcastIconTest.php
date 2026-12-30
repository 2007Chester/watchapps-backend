<?php

namespace Tests\Feature;

use App\Mail\DiscountNotification;
use App\Mail\EditorChoiceWatchfaceNotification;
use App\Mail\MonthlyBestWatchfaceNotification;
use App\Mail\NewWatchfaceNotification;
use App\Mail\WatchfaceUpdateNotification;
use App\Mail\WeeklyBestWatchfaceNotification;
use App\Models\MaxChat;
use App\Models\Subscription;
use App\Models\TelegramChat;
use App\Models\UserDevice;
use App\Models\UserNotification;
use App\Services\PushNotificationBannerComposer;
use App\Services\PushNotificationService;
use App\Models\User;
use App\Models\Watchface;
use App\Services\BroadcastIcon;
use App\Services\NotificationService;
use App\Services\TelegramBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BroadcastIconTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = '1_1234567890abcdef1234567890abcdef.webp';
    private const STATIC_URL = 'https://example.test/preview.png';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('public')->put('uploads/animated-icons/'.self::NAME, file_get_contents(__DIR__.'/../Fixtures/dial-0.webp'));
    }

    private function face(): Watchface
    {
        return Watchface::create([
            'developer_id' => User::factory()->create()->id, 'title' => 'Arc',
            'type' => 'watchface', 'slug' => 'test-arc', 'description' => 'Preview',
            'status' => 'published', 'price' => 199, 'discount_price' => 99, 'animated_icon' => self::NAME,
        ]);
    }

    public function test_custom_image_then_animation_when_removed(): void
    {
        $face = $this->face();
        $disk = Storage::disk('public');
        $disk->put('uploads/custom.png', file_get_contents(base_path(PushNotificationBannerComposer::TEMPLATE_RELATIVE)));
        $upload = \App\Models\Upload::create(['user_id' => $face->developer_id, 'filename' => 'custom.png',
            'original_name' => 'custom.png', 'mime' => 'image/png', 'size' => 100]);
        $face->files()->create(['type' => 'push_notification', 'upload_id' => $upload->id]);
        $this->assertNull(BroadcastIcon::video($face));
        $this->assertNull(BroadcastIcon::gif($face));
        $this->assertSame($disk->url('uploads/custom.png'), BroadcastIcon::email($face, null));
        $disk->delete('uploads/custom.png');
        $this->assertNotNull(BroadcastIcon::video($face));
        $this->assertStringEndsWith('.gif', BroadcastIcon::email($face, null));
        Http::assertNothingSent();
    }

    public function test_email_and_movies_use_real_frames_and_cached_derivatives(): void
    {
        $face = $this->face();
        $developer = User::findOrFail($face->developer_id);
        $source = Storage::disk('public')->path('uploads/animated-icons/'.self::NAME);
        file_put_contents($source.'.gif', 'legacy');
        file_put_contents($source.'.mp4', 'legacy');
        $gif = BroadcastIcon::gif($face);
        $this->assertNotNull($gif);
        $frames = new \Imagick($gif);
        $this->assertSame([480, 480], array_slice(getimagesize($gif), 0, 2));
        $frames->setFirstIterator();
        $mark = $frames->getImagePixelColor(47, 25)->getColor();
        $this->assertGreaterThan(145, $mark['b']);
        $this->assertGreaterThan($mark['g'], $mark['b']);
        $signatures = [];
        foreach ($frames as $frame) {
            $signatures[$frame->getImageSignature()] = true;
        }
        $this->assertGreaterThan(1, count($signatures));
        $video = BroadcastIcon::video($face);
        $this->assertNotNull($video);
        $this->assertSame('video/mp4', mime_content_type($video));
        $probe = new \Symfony\Component\Process\Process(['ffprobe', '-v', 'error', '-show_entries',
            'stream=codec_name,width,height,nb_frames,duration', '-of', 'json', $video]);
        $stream = json_decode($probe->mustRun()->getOutput(), true)['streams'][0];
        $this->assertSame('h264', $stream['codec_name']);
        $this->assertSame([960, 960], [$stream['width'], $stream['height']]);
        $this->assertSame(24, (int) $stream['nb_frames']);
        $this->assertEqualsWithDelta(2.88, $stream['duration'], 0.001);
        $inode = fileinode($video);
        $this->assertSame($inode, fileinode(BroadcastIcon::video($face)));
        foreach ([
            new NewWatchfaceNotification($face, $developer, self::STATIC_URL),
            new DiscountNotification($face, $developer, self::STATIC_URL),
            new WatchfaceUpdateNotification($face, $developer),
            new WeeklyBestWatchfaceNotification($face, $developer, 'Week', self::STATIC_URL),
            new MonthlyBestWatchfaceNotification($face, $developer, 'Month', self::STATIC_URL),
            new EditorChoiceWatchfaceNotification($face, $developer, self::STATIC_URL),
        ] as $mail) {
            $mail->assertSeeInHtml(basename($gif));
        }
        foreach ([$gif, $video, $source.'.gif', $source.'.mp4'] as $path) {
            touch($path, now()->subMonth()->timestamp);
        }
        $this->artisan('watchapps:prune-orphan-uploads')->assertSuccessful();
        $this->assertFileExists($gif);
        $this->assertFileExists($video);
        $this->assertSame('legacy', file_get_contents($source.'.gif'));
        $this->assertSame('legacy', file_get_contents($source.'.mp4'));
        $face->update(['animated_icon' => null]);
        $this->artisan('watchapps:prune-orphan-uploads')->assertSuccessful();
        $this->assertFileDoesNotExist($gif);
        $this->assertFileDoesNotExist($video);
        Http::assertNothingSent();
    }

    public function test_push_enlarges_case_and_screen_without_moving_the_logo(): void
    {
        $icon = imagecreatetruecolor(200, 200);
        imagefill($icon, 0, 0, 0xff0000);
        ob_start();
        imagepng($icon);
        $png = ob_get_clean();
        $banner = imagecreatefromstring((new PushNotificationBannerComposer)->composePng($png));
        $original = imagecreatefrompng(base_path(PushNotificationBannerComposer::TEMPLATE_RELATIVE));
        $this->assertSame([1924, 1459], [imagesx($banner), imagesy($banner)]);
        $red = 0;
        for ($x = 0; $x < imagesx($banner); ++$x) {
            if (imagecolorat($banner, $x, 721) === 0xff0000) {
                ++$red;
            }
        }
        $this->assertEqualsWithDelta(908 * 1.10, $red, 3);
        foreach ([[330, 640], [350, 785], [250, 860]] as [$x, $y]) {
            $this->assertSame(imagecolorat($original, $x, $y), imagecolorat($banner, $x, $y));
        }
        $this->assertGreaterThan(180, (imagecolorat($banner, 1864, 721) >> 16) & 255);
        Http::assertNothingSent();
    }

    public function test_optional_or_unreadable_icon_keeps_original_image(): void
    {
        $face = $this->face();
        foreach ([null, 'missing.webp', '../'.self::NAME, '2_'.str_repeat('a', 32).'.webp'] as $name) {
            $face->animated_icon = $name;
            $this->assertSame(self::STATIC_URL, BroadcastIcon::email($face, self::STATIC_URL));
            $this->assertNull(BroadcastIcon::video($face));
        }
        $face->animated_icon = self::NAME;
        Storage::disk('public')->put('uploads/animated-icons/'.self::NAME, 'bad data');
        $this->assertSame(self::STATIC_URL, BroadcastIcon::email($face, self::STATIC_URL));
        $this->assertNull(BroadcastIcon::video($face));
    }

    public function test_new_watchface_delivers_animation_with_links_in_all_three_messengers(): void
    {
        $face = $this->face();
        config(['services.telegram.broadcast_bot_token' => 'test', 'services.max.bot_token' => 'test',
            'services.max.api_url' => 'https://max.test', 'services.vk.access_token' => 'test', 'services.vk.group_id' => 42]);
        foreach ([21, 22] as $id) {
            $data = ['chat_id' => $id, 'bot_type' => 'broadcast', 'is_active' => true, 'type' => 'channel'];
            TelegramChat::forceCreate($data);
            MaxChat::forceCreate($data);
        }
        Http::fake([
            '*/sendAnimation' => function (Request $request) {
                if ($request->isMultipart()) {
                    $this->assertTrue($request->hasFile('animation'));
                    $this->assertStringContainsString('reply_markup', $request->body());
                    $this->assertStringContainsString('caption', $request->body());
                }

                return Http::response(['ok' => true, 'result' => ['animation' => ['file_id' => 'cached-tg']]]);
            },
            '*/uploads?type=video' => Http::response(['url' => 'https://upload.test/clip', 'token' => 'cached-max']),
            'https://upload.test/clip' => Http::response(['ok' => true]),
            'https://max.test/messages*' => Http::response(['ok' => true]),
            '*/docs.getWallUploadServer' => Http::response(['response' => ['upload_url' => 'https://upload.test/animated']]),
            'https://upload.test/animated' => Http::response(['file' => 'animation']),
            '*/docs.save' => Http::response(['response' => ['doc' => ['owner_id' => -42, 'id' => 15]]]),
            '*/wall.post' => Http::response(['response' => ['post_id' => 100]]),
        ]);
        $subscriber = User::factory()->create(['notification_subscription_method' => 'push']);
        Subscription::create(['developer_id' => $face->developer_id, 'user_id' => $subscriber->id]);
        UserDevice::create(['user_id' => $subscriber->id, 'device_type' => 'phone', 'push_token' => 'test-only',
            'first_seen_at' => now(), 'last_seen_at' => now()]);
        $this->mock(PushNotificationBannerComposer::class)->shouldReceive('composeForWatchface')->andReturn(self::STATIC_URL);
        $this->mock(PushNotificationService::class)->shouldReceive('send')->once()
            ->withArgs(fn ($tokens, $title, $body, $image, $data) => $tokens === ['test-only']
                && $image === self::STATIC_URL && $data['animated_icon_url'] === $face->animated_icon_url);
        app(NotificationService::class)->notifyNewWatchface($face);
        $inbox = UserNotification::where('user_id', $subscriber->id)->sole();
        $this->assertSame(self::STATIC_URL, $inbox->image_url);
        $this->assertSame($face->animated_icon_url, $inbox->data['animated_icon_url']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendAnimation') && $r->isMultipart());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendAnimation') && ! $r->isMultipart()
            && $r['animation'] === 'cached-tg' && isset($r['reply_markup']['inline_keyboard']));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://upload.test/clip' && $r->hasFile('data'));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://max.test/messages')
            && $r['attachments'][0]['type'] === 'video' && $r['attachments'][1]['type'] === 'inline_keyboard');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://upload.test/animated' && $r->hasFile('file'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/wall.post') && $r['attachments'] === 'doc-42_15');
        Http::assertSentCount(10);
    }

    public function test_telegram_media_rejection_falls_back_to_photo_with_keyboard(): void
    {
        TelegramChat::forceCreate(['chat_id' => 12, 'bot_type' => 'broadcast', 'is_active' => true, 'type' => 'channel']);
        Http::fake([
            '*/sendAnimation' => Http::response(['description' => 'Bad Request: invalid animation'], 400),
            '*/sendPhoto' => Http::response(['ok' => true]),
        ]);
        (new TelegramBotService('test', 'broadcast'))->broadcastWatchface('Arc', 'A', 'arc', 1,
            self::STATIC_URL, 'discount', 20, false, 100, BroadcastIcon::video($this->face()));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendPhoto') && isset($r['reply_markup']));
        Http::assertSentCount(2);
    }
}
