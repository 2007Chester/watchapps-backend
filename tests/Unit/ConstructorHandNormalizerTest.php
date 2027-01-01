<?php

namespace Tests\Unit;

use App\Services\ConstructorHandNormalizer;
use Tests\TestCase;

class ConstructorHandNormalizerTest extends TestCase
{
    public function test_narrow_hand_becomes_450_square_with_transparent_padding(): void
    {
        $img = imagecreatetruecolor(62, 450);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $t = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $t);
        imagealphablending($img, true);
        $red = imagecolorallocate($img, 220, 40, 40);
        imagefilledrectangle($img, 20, 40, 41, 260, $red);
        ob_start();
        imagepng($img);
        $binary = ob_get_clean();
        imagedestroy($img);

        $service = new ConstructorHandNormalizer;
        $png = $service->toTransparentSquarePng($binary);
        $this->assertNotNull($png);

        $out = imagecreatefromstring($png);
        $this->assertNotFalse($out);
        $this->assertSame(450, imagesx($out));
        $this->assertSame(450, imagesy($out));

        $corner = imagecolorat($out, 0, 0);
        $this->assertGreaterThanOrEqual(100, ($corner >> 24) & 0x7F);

        // Центр полосы (после contain: полоса по центру) — непрозрачный
        $mid = imagecolorat($out, 225, 150);
        $this->assertLessThan(40, ($mid >> 24) & 0x7F);

        imagedestroy($out);
    }

    public function test_already_square_stays_450(): void
    {
        $img = imagecreatetruecolor(300, 300);
        $blue = imagecolorallocate($img, 0, 0, 255);
        imagefill($img, 0, 0, $blue);
        ob_start();
        imagepng($img);
        $binary = ob_get_clean();
        imagedestroy($img);

        $service = new ConstructorHandNormalizer;
        $png = $service->toTransparentSquarePng($binary);
        $this->assertNotNull($png);

        $out = imagecreatefromstring($png);
        $this->assertNotFalse($out);
        $this->assertSame(450, imagesx($out));
        $this->assertSame(450, imagesy($out));
        imagedestroy($out);
    }

    public function test_other_hand_becomes_150_square(): void
    {
        $img = imagecreatetruecolor(80, 200);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $t = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $t);
        imagealphablending($img, true);
        $green = imagecolorallocate($img, 40, 200, 80);
        imagefilledrectangle($img, 30, 20, 49, 160, $green);
        ob_start();
        imagepng($img);
        $binary = ob_get_clean();
        imagedestroy($img);

        $service = new ConstructorHandNormalizer;
        $png = $service->toTransparentSquarePng($binary, ConstructorHandNormalizer::SIZE_OTHER);
        $this->assertNotNull($png);

        $out = imagecreatefromstring($png);
        $this->assertNotFalse($out);
        $this->assertSame(150, imagesx($out));
        $this->assertSame(150, imagesy($out));

        $corner = imagecolorat($out, 0, 0);
        $this->assertGreaterThanOrEqual(100, ($corner >> 24) & 0x7F);

        imagedestroy($out);
    }
}
