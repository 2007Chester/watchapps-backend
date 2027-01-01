<?php

namespace Tests\Unit;

use App\Services\ConstructorHandSetPreviewComposer;
use Tests\TestCase;

class ConstructorHandSetPreviewComposerTest extends TestCase
{
    public function test_composes_three_hands_at_reference_time(): void
    {
        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $hourPath = $dir.'/test_hand_h_'.uniqid().'.png';
        $minutePath = $dir.'/test_hand_m_'.uniqid().'.png';
        $secondPath = $dir.'/test_hand_s_'.uniqid().'.png';
        $this->writeUpHandPng($hourPath, 8, [220, 50, 50]);
        $this->writeUpHandPng($minutePath, 5, [50, 220, 50]);
        $this->writeUpHandPng($secondPath, 2, [50, 50, 220]);

        $composer = new ConstructorHandSetPreviewComposer;
        $url = $composer->composeToCatalogUrl(
            '/storage/uploads/'.basename($hourPath),
            '/storage/uploads/'.basename($minutePath),
            '/storage/uploads/'.basename($secondPath),
        );

        $this->assertNotNull($url);
        $this->assertStringContainsString('/storage/uploads/ctor_handset_', $url);

        preg_match('#/storage/uploads/([^?\#]+)#', $url, $m);
        $outPath = $dir.'/'.$m[1];
        $this->assertFileExists($outPath);
        $img = imagecreatefrompng($outPath);
        $this->assertNotFalse($img);
        $this->assertSame(450, imagesx($img));
        $this->assertSame(450, imagesy($img));

        // В центре — белая точка; на 10:08:36 стрелки не все в одной точке у края.
        $opaque = 0;
        for ($y = 0; $y < 450; $y += 5) {
            for ($x = 0; $x < 450; $x += 5) {
                $c = imagecolorat($img, $x, $y);
                $a = ($c >> 24) & 0x7F;
                if ($a < 100) {
                    $opaque++;
                }
            }
        }
        $this->assertGreaterThan(20, $opaque);

        imagedestroy($img);
        @unlink($hourPath);
        @unlink($minutePath);
        @unlink($secondPath);
        @unlink($outPath);
    }

    /** Стрелка вверх от центра (к 12 часам) на прозрачном 450×450. */
    private function writeUpHandPng(string $path, int $thickness, array $rgb): void
    {
        $img = imagecreatetruecolor(450, 450);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $t = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $t);
        imagealphablending($img, true);
        $col = imagecolorallocate($img, $rgb[0], $rgb[1], $rgb[2]);
        imagesetthickness($img, $thickness);
        imageline($img, 225, 225, 225, 40, $col);
        imagepng($img, $path);
        imagedestroy($img);
    }
}
