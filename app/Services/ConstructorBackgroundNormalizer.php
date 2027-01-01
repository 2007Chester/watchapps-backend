<?php

namespace App\Services;

/**
 * Нормализация фонов каталога конструктора: center-crop → 450×450 → круглая PNG с прозрачностью.
 */
class ConstructorBackgroundNormalizer
{
    public const SIZE = 450;

    /**
     * Читает изображение по URL (локальный uploads или http), сохраняет круглый PNG 450×450.
     *
     * @return string|null URL сохранённого файла (/storage/uploads/...) или null при ошибке
     */
    public function normalizeToCatalogUrl(string $sourceUrl): ?string
    {
        $binary = $this->readBinary($sourceUrl);
        if ($binary === null || $binary === '') {
            return null;
        }

        $png = $this->toCircularPng($binary);
        if ($png === null) {
            return null;
        }

        $filename = 'ctor_bg_'.time().'_'.substr(sha1($sourceUrl.microtime(true)), 0, 10).'.png';
        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return null;
        }
        $path = $dir.'/'.$filename;
        if (@file_put_contents($path, $png) === false) {
            return null;
        }

        return \App\Models\ConstructorAsset::absolutePublicUrl('/storage/uploads/'.$filename);
    }

    /**
     * Center-crop в квадрат, resize 450×450, круглая альфа-маска → PNG.
     */
    public function toCircularPng(string $binary): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagepng')) {
            return null;
        }

        $src = @imagecreatefromstring($binary);
        if ($src === false) {
            return null;
        }

        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($sw < 1 || $sh < 1) {
            imagedestroy($src);

            return null;
        }

        $side = min($sw, $sh);
        $sx = (int) floor(($sw - $side) / 2);
        $sy = (int) floor(($sh - $side) / 2);
        $size = self::SIZE;

        $dst = imagecreatetruecolor($size, $size);
        if ($dst === false) {
            imagedestroy($src);

            return null;
        }

        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefill($dst, 0, 0, $transparent);
        imagealphablending($dst, true);
        imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $size, $size, $side, $side);
        imagedestroy($src);

        imagealphablending($dst, false);
        $cx = ($size - 1) / 2.0;
        $cy = ($size - 1) / 2.0;
        $r2 = ($size / 2.0) * ($size / 2.0);
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $dx = $x - $cx;
                $dy = $y - $cy;
                if (($dx * $dx + $dy * $dy) > $r2) {
                    imagesetpixel($dst, $x, $y, $transparent);
                }
            }
        }
        imagesavealpha($dst, true);

        ob_start();
        $ok = imagepng($dst, null, 6);
        $png = ob_get_clean();
        imagedestroy($dst);

        if ($ok === false || $png === false || $png === '') {
            return null;
        }

        return $png;
    }

    private function readBinary(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        if (preg_match('#/storage/uploads/([^?\#]+)#', $url, $m)) {
            $local = storage_path('app/public/uploads/'.basename($m[1]));
            if (is_file($local)) {
                $bin = @file_get_contents($local);

                return $bin === false ? null : $bin;
            }
        }

        if (str_starts_with($url, '/storage/uploads/')) {
            $local = storage_path('app/public/uploads/'.basename($url));
            if (is_file($local)) {
                $bin = @file_get_contents($local);

                return $bin === false ? null : $bin;
            }
        }

        if (! preg_match('#^https?://#i', $url)) {
            return null;
        }

        $ctx = stream_context_create([
            'http' => ['timeout' => 20],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $bin = @file_get_contents($url, false, $ctx);

        return $bin === false ? null : $bin;
    }
}
