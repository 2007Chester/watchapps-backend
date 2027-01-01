<?php

namespace Tests\Unit;

use App\Models\Upload;
use App\Models\Watchface;
use App\Models\WatchfaceFile;
use App\Services\NotificationService;
use App\Services\PushNotificationBannerComposer;
use App\Services\PushNotificationService;
use App\Services\TelegramBotService;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class PushImageFallbackBannerTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_get_push_image_url_uses_composed_banner_when_no_push_notification(): void
    {
        config(['app.frontend_url' => 'https://watchapps.ru']);

        $watchface = new Watchface;
        $watchface->id = 42;
        $watchface->setRelation('files', collect([
            new WatchfaceFile(['type' => 'icon']),
        ]));

        $composer = Mockery::mock(PushNotificationBannerComposer::class);
        $composer->shouldReceive('composeForWatchface')
            ->once()
            ->with($watchface)
            ->andReturn('https://watchapps.ru/storage/uploads/push_banner_wf42_abc.png');

        $service = new NotificationService(
            Mockery::mock(PushNotificationService::class),
            Mockery::mock(TelegramBotService::class),
            $composer
        );

        $method = new ReflectionMethod(NotificationService::class, 'getPushImageUrl');
        $method->setAccessible(true);
        $url = $method->invoke($service, $watchface);

        $this->assertSame(
            'https://watchapps.ru/storage/uploads/push_banner_wf42_abc.png',
            $url
        );
    }

    public function test_get_push_image_url_prefers_explicit_push_notification(): void
    {
        config(['app.frontend_url' => 'https://watchapps.ru']);

        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $name = 'custom_push_'.uniqid().'.png';
        $path = $dir.'/'.$name;
        $im = imagecreatetruecolor(16, 16);
        imagepng($im, $path);
        imagedestroy($im);

        try {
            $upload = new Upload([
                'filename' => $name,
            ]);
            $pushFile = new WatchfaceFile(['type' => 'push_notification']);
            $pushFile->setRelation('upload', $upload);

            $watchface = new Watchface;
            $watchface->id = 7;
            $watchface->setRelation('files', collect([$pushFile]));

            $composer = Mockery::mock(PushNotificationBannerComposer::class);
            $composer->shouldReceive('composeForWatchface')->never();

            $service = new NotificationService(
                Mockery::mock(PushNotificationService::class),
                Mockery::mock(TelegramBotService::class),
                $composer
            );

            $method = new ReflectionMethod(NotificationService::class, 'getPushImageUrl');
            $method->setAccessible(true);
            $url = $method->invoke($service, $watchface);

            $this->assertNotNull($url);
            $this->assertStringContainsString($name, $url);
        } finally {
            @unlink($path);
        }
    }

    public function test_missing_push_file_on_disk_falls_back_to_composed_banner(): void
    {
        config(['app.frontend_url' => 'https://watchapps.ru']);

        $upload = new Upload([
            'filename' => 'deleted_push_'.uniqid().'.png',
        ]);
        $pushFile = new WatchfaceFile(['type' => 'push_notification']);
        $pushFile->setRelation('upload', $upload);
        // Accessor url всё ещё мог бы вернуть ссылку — getPushImageUrl не должен её брать.
        $pushFile->setRelation('url', 'https://watchapps.ru/storage/uploads/'.$upload->filename);

        $watchface = new Watchface;
        $watchface->id = 99;
        $watchface->setRelation('files', collect([$pushFile]));

        $composer = Mockery::mock(PushNotificationBannerComposer::class);
        $composer->shouldReceive('composeForWatchface')
            ->once()
            ->with($watchface)
            ->andReturn('https://watchapps.ru/storage/uploads/push_banner_wf99_fallback.png');

        $service = new NotificationService(
            Mockery::mock(PushNotificationService::class),
            Mockery::mock(TelegramBotService::class),
            $composer
        );

        $method = new ReflectionMethod(NotificationService::class, 'getPushImageUrl');
        $method->setAccessible(true);
        $url = $method->invoke($service, $watchface);

        $this->assertSame(
            'https://watchapps.ru/storage/uploads/push_banner_wf99_fallback.png',
            $url
        );
    }
}
