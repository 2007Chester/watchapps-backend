<?php

namespace Tests\Unit;

use App\Services\PushNotificationBannerComposer;
use Tests\TestCase;

class PushNotificationBannerComposerTest extends TestCase
{
    public function test_compose_png_places_icon_into_watch_dial(): void
    {
        $composer = new PushNotificationBannerComposer;

        $icon = imagecreatetruecolor(200, 200);
        $this->assertNotFalse($icon);
        $red = imagecolorallocate($icon, 220, 40, 40);
        imagefilledrectangle($icon, 0, 0, 199, 199, $red);
        ob_start();
        imagepng($icon);
        $iconPng = ob_get_clean();
        imagedestroy($icon);

        $this->assertNotFalse($iconPng);
        $this->assertNotSame('', $iconPng);

        $bannerPng = $composer->composePng($iconPng);
        $this->assertNotNull($bannerPng);
        $this->assertNotSame('', $bannerPng);

        $banner = imagecreatefromstring($bannerPng);
        $this->assertNotFalse($banner);

        $w = imagesx($banner);
        $h = imagesy($banner);
        $this->assertSame(PushNotificationBannerComposer::TEMPLATE_WIDTH, $w);
        $this->assertSame(PushNotificationBannerComposer::TEMPLATE_HEIGHT, $h);

        $scaleX = $w / PushNotificationBannerComposer::TEMPLATE_WIDTH;
        $scaleY = $h / PushNotificationBannerComposer::TEMPLATE_HEIGHT;
        $cx = (int) round(PushNotificationBannerComposer::DIAL_CENTER_X * $scaleX);
        $cy = (int) round(PushNotificationBannerComposer::DIAL_CENTER_Y * $scaleY);

        $rgb = imagecolorat($banner, $cx, $cy);
        $r = ($rgb >> 16) & 0xFF;
        $g = ($rgb >> 8) & 0xFF;
        $b = $rgb & 0xFF;

        // В центре экрана должна быть красная иконка, а не чёрный плейсхолдер.
        $this->assertGreaterThan(150, $r);
        $this->assertLessThan(80, $g);
        $this->assertLessThan(80, $b);

        imagedestroy($banner);
    }

    public function test_compose_png_returns_null_for_invalid_icon(): void
    {
        $composer = new PushNotificationBannerComposer;
        $this->assertNull($composer->composePng('not-an-image'));
    }
}
