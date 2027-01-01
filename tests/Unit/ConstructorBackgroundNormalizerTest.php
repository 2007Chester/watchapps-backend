<?php

namespace Tests\Unit;

use App\Services\ConstructorBackgroundNormalizer;
use Tests\TestCase;

class ConstructorBackgroundNormalizerTest extends TestCase
{
    public function test_to_circular_png_is_450_and_transparent_outside_circle(): void
    {
        $img = imagecreatetruecolor(800, 600);
        $red = imagecolorallocate($img, 255, 0, 0);
        imagefill($img, 0, 0, $red);
        ob_start();
        imagepng($img);
        $binary = ob_get_clean();
        imagedestroy($img);

        $service = new ConstructorBackgroundNormalizer;
        $png = $service->toCircularPng($binary);
        $this->assertNotNull($png);

        $out = imagecreatefromstring($png);
        $this->assertNotFalse($out);
        $this->assertSame(450, imagesx($out));
        $this->assertSame(450, imagesy($out));

        // Угол — прозрачный
        $corner = imagecolorat($out, 0, 0);
        $this->assertGreaterThanOrEqual(120, ($corner >> 24) & 0x7F);

        // Центр — непрозрачный красный
        $center = imagecolorat($out, 225, 225);
        $alpha = ($center >> 24) & 0x7F;
        $r = ($center >> 16) & 0xFF;
        $this->assertLessThan(40, $alpha);
        $this->assertGreaterThan(200, $r);

        imagedestroy($out);
    }

    public function test_normalize_to_catalog_url_writes_file(): void
    {
        $uploads = storage_path('app/public/uploads');
        if (! is_dir($uploads)) {
            mkdir($uploads, 0755, true);
        }

        $img = imagecreatetruecolor(320, 240);
        imagefill($img, 0, 0, imagecolorallocate($img, 0, 128, 255));
        $srcName = 'src_bg_'.uniqid('', true).'.png';
        $srcPath = $uploads.'/'.$srcName;
        imagepng($img, $srcPath);
        imagedestroy($img);

        $service = new ConstructorBackgroundNormalizer;
        $url = $service->normalizeToCatalogUrl('/storage/uploads/'.$srcName);
        $this->assertNotNull($url);
        $this->assertMatchesRegularExpression('#^https?://.+/storage/uploads/ctor_bg_.+\.png$#', $url);

        $outPath = storage_path('app/public/uploads/'.basename($url));
        $this->assertFileExists($outPath);
        $size = getimagesize($outPath);
        $this->assertSame(450, $size[0] ?? 0);
        $this->assertSame(450, $size[1] ?? 0);

        @unlink($srcPath);
        @unlink($outPath);
    }
}
