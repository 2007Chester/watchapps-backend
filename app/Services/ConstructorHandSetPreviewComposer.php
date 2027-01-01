<?php

namespace App\Services;

use App\Models\ConstructorAsset;

/**
 * Превью набора стрелок: час + мин + сек на эталонном времени 10:08:36.
 */
class ConstructorHandSetPreviewComposer
{
    public const SIZE = 450;

    /**
     * Собирает PNG 450×450 и сохраняет в uploads.
     *
     * @return string|null абсолютный URL или null
     */
    public function composeToCatalogUrl(string $hourUrl, string $minuteUrl, string $secondUrl): ?string
    {
        $png = $this->composePng($hourUrl, $minuteUrl, $secondUrl);
        if ($png === null) {
            return null;
        }

        $filename = 'ctor_handset_'.time().'_'.substr(sha1($hourUrl.$minuteUrl.$secondUrl.microtime(true)), 0, 10).'.png';
        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return null;
        }
        $path = $dir.'/'.$filename;
        if (@file_put_contents($path, $png) === false) {
            return null;
        }

        return ConstructorAsset::absolutePublicUrl('/storage/uploads/'.$filename);
    }

    public function composePng(string $hourUrl, string $minuteUrl, string $secondUrl): ?string
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagepng')) {
            return null;
        }

        $size = self::SIZE;
        $canvas = imagecreatetruecolor($size, $size);
        if ($canvas === false) {
            return null;
        }
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);
        imagealphablending($canvas, true);

        // Углы по часовой от 12:00 для 10:08:36 (как в renderPreviewPng / Android).
        $hourDeg = (10 + 8 / 60 + 36 / 3600) * 30;
        $minuteDeg = (8 + 36 / 60) * 6;
        $secondDeg = 36 * 6;

        $layers = [
            [$hourUrl, $hourDeg],
            [$minuteUrl, $minuteDeg],
            [$secondUrl, $secondDeg],
        ];
        foreach ($layers as [$url, $clockDeg]) {
            if (! $this->blitRotatedHand($canvas, $url, $clockDeg, $size)) {
                imagedestroy($canvas);

                return null;
            }
        }

        // Центральная точка — как на превью циферблата
        $hub = imagecolorallocatealpha($canvas, 255, 255, 255, 0);
        $cx = (int) round($size / 2);
        $cy = (int) round($size / 2);
        imagefilledellipse($canvas, $cx, $cy, 10, 10, $hub);

        ob_start();
        $ok = imagepng($canvas, null, 6);
        $png = ob_get_clean();
        imagedestroy($canvas);

        if ($ok === false || $png === false || $png === '') {
            return null;
        }

        return $png;
    }

    private function blitRotatedHand(\GdImage $canvas, string $url, float $clockwiseDeg, int $size): bool
    {
        $binary = $this->readBinary($url);
        if ($binary === null || $binary === '') {
            return false;
        }
        $src = @imagecreatefromstring($binary);
        if ($src === false) {
            return false;
        }

        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($sw < 1 || $sh < 1) {
            imagedestroy($src);

            return false;
        }

        imagealphablending($src, false);
        imagesavealpha($src, true);

        // Вписать в SIZE×SIZE (contain), центр совпадает с центром циферблата.
        $fitted = imagecreatetruecolor($size, $size);
        if ($fitted === false) {
            imagedestroy($src);

            return false;
        }
        imagealphablending($fitted, false);
        imagesavealpha($fitted, true);
        $transparent = imagecolorallocatealpha($fitted, 0, 0, 0, 127);
        imagefill($fitted, 0, 0, $transparent);
        $scale = min($size / $sw, $size / $sh);
        $dw = max(1, (int) round($sw * $scale));
        $dh = max(1, (int) round($sh * $scale));
        $dx = (int) floor(($size - $dw) / 2);
        $dy = (int) floor(($size - $dh) / 2);
        imagealphablending($fitted, true);
        imagecopyresampled($fitted, $src, $dx, $dy, 0, 0, $dw, $dh, $sw, $sh);
        imagedestroy($src);

        // imagerotate — против часовой; стрелка в файле смотрит на 12 → крутим по часовой.
        $rotated = imagerotate($fitted, -$clockwiseDeg, $transparent);
        imagedestroy($fitted);
        if ($rotated === false) {
            return false;
        }
        imagesavealpha($rotated, true);

        $rw = imagesx($rotated);
        $rh = imagesy($rotated);
        $ox = (int) round(($size - $rw) / 2);
        $oy = (int) round(($size - $rh) / 2);
        imagealphablending($canvas, true);
        imagecopy($canvas, $rotated, $ox, $oy, 0, 0, $rw, $rh);
        imagedestroy($rotated);

        return true;
    }

    private function readBinary(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        if (preg_match('#/storage/uploads/([^?\#]+)#', $url, $m)) {
            $path = storage_path('app/public/uploads/'.$m[1]);
            if (is_file($path)) {
                $bin = @file_get_contents($path);

                return $bin === false ? null : $bin;
            }
        }
        if (str_starts_with($url, '/storage/uploads/')) {
            $path = storage_path('app/public'.substr($url, strlen('/storage')));
            if (is_file($path)) {
                $bin = @file_get_contents($path);

                return $bin === false ? null : $bin;
            }
        }

        $ctx = stream_context_create([
            'http' => ['timeout' => 12, 'follow_location' => 1],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $bin = @file_get_contents($url, false, $ctx);

        return $bin === false ? null : $bin;
    }
}
