<?php

namespace Tests\Unit;

use App\Services\ConstructorIconNormalizer;
use Tests\TestCase;

class ConstructorIconNormalizerTest extends TestCase
{
    public function test_to_transparent_png_is_50_with_transparent_padding(): void
    {
        $img = imagecreatetruecolor(200, 100);
        $blue = imagecolorallocate($img, 0, 0, 255);
        imagefill($img, 0, 0, $blue);
        ob_start();
        imagepng($img);
        $binary = ob_get_clean();
        imagedestroy($img);

        $service = new ConstructorIconNormalizer;
        $png = $service->toTransparentPng($binary);
        $this->assertNotNull($png);

        $out = imagecreatefromstring($png);
        $this->assertNotFalse($out);
        $this->assertSame(50, imagesx($out));
        $this->assertSame(50, imagesy($out));

        // Углы — прозрачные (letterbox)
        $corner = imagecolorat($out, 0, 0);
        $this->assertGreaterThanOrEqual(100, ($corner >> 24) & 0x7F);

        // Центр — синий непрозрачный
        $center = imagecolorat($out, 25, 25);
        $this->assertLessThan(40, ($center >> 24) & 0x7F);
        $this->assertGreaterThan(200, $center & 0xFF);

        imagedestroy($out);
    }

    public function test_near_white_background_becomes_transparent(): void
    {
        $img = imagecreatetruecolor(64, 64);
        $white = imagecolorallocate($img, 255, 255, 255);
        $red = imagecolorallocate($img, 220, 30, 30);
        imagefill($img, 0, 0, $white);
        imagefilledrectangle($img, 20, 20, 43, 43, $red);
        ob_start();
        imagepng($img);
        $binary = ob_get_clean();
        imagedestroy($img);

        $service = new ConstructorIconNormalizer;
        $png = $service->toTransparentPng($binary);
        $this->assertNotNull($png);

        $out = imagecreatefromstring($png);
        $this->assertNotFalse($out);
        $corner = imagecolorat($out, 2, 2);
        $this->assertGreaterThanOrEqual(100, ($corner >> 24) & 0x7F);

        imagedestroy($out);
    }
}
