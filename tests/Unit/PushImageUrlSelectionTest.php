<?php

namespace Tests\Unit;

use App\Models\Upload;
use App\Models\WatchfaceFile;
use App\Services\NotificationService;
use ReflectionMethod;
use Tests\TestCase;

class PushImageUrlSelectionTest extends TestCase
{
    public function test_push_image_prefers_png_over_optimized_webp(): void
    {
        config(['app.frontend_url' => 'https://watchapps.ru']);

        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $pngName = 'test_icon_512_'.uniqid().'.png';
        $pngPath = $dir.'/'.$pngName;
        $im = imagecreatetruecolor(16, 16);
        imagepng($im, $pngPath);
        imagedestroy($im);

        try {
            $upload = new Upload([
                'filename' => $pngName,
                'optimized_filename' => 'test_icon_512_optimized.webp',
                'thumbnail_filename' => 'test_icon_512_thumb.webp',
            ]);

            $file = new WatchfaceFile(['type' => 'icon']);
            $file->setRelation('upload', $upload);

            $url = $this->buildUrlFromUpload($file);

            $this->assertNotNull($url);
            $this->assertStringContainsString($pngName, $url);
            $this->assertStringNotContainsString('.webp', $url);
        } finally {
            @unlink($pngPath);
        }
    }

    public function test_build_url_skips_missing_files_on_disk(): void
    {
        config(['app.frontend_url' => 'https://watchapps.ru']);

        $upload = new Upload([
            'filename' => 'definitely_missing_'.uniqid().'.png',
        ]);
        $file = new WatchfaceFile(['type' => 'push_notification']);
        $file->setRelation('upload', $upload);

        $this->assertNull($this->buildUrlFromUpload($file));
    }

    private function buildUrlFromUpload(WatchfaceFile $file): ?string
    {
        $service = app(NotificationService::class);
        $method = new ReflectionMethod(NotificationService::class, 'buildWatchfaceFileImageUrlFromUpload');
        $method->setAccessible(true);

        return $method->invoke($service, $file);
    }
}
