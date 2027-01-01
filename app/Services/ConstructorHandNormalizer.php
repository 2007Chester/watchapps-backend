<?php

namespace App\Services;

/**
 * Нормализация стрелок каталога: contain на прозрачный квадрат.
 * Час/мин/сек — 450×450; «Другая» (subtype other) — 150×150. Pivot в центре.
 */
class ConstructorHandNormalizer
{
    public const SIZE = 450;

    /** Размер PNG для стрелки «Другая» в каталоге. */
    public const SIZE_OTHER = 150;

    /**
     * Читает изображение по URL, сохраняет PNG size×size с прозрачностью.
     *
     * @return string|null абсолютный URL или null
     */
    public function normalizeToCatalogUrl(string $sourceUrl, ?int $size = null): ?string
    {
        $size = $this->resolveSize($size);
        $binary = $this->readBinary($sourceUrl);
        if ($binary === null || $binary === '') {
            return null;
        }

        if (! function_exists('imagecreatefromstring')) {
            return null;
        }
        $probe = @imagecreatefromstring($binary);
        if ($probe === false) {
            return null;
        }
        $sw = imagesx($probe);
        $sh = imagesy($probe);
        imagedestroy($probe);

        // Уже квадрат нужного размера — оставляем как есть (не плодим копии при повторном сохранении).
        if ($sw === $size && $sh === $size) {
            if (preg_match('#(/storage/uploads/[^?#]+)#', $sourceUrl, $m)) {
                return \App\Models\ConstructorAsset::absolutePublicUrl($m[1]);
            }
            if (str_starts_with($sourceUrl, 'http://') || str_starts_with($sourceUrl, 'https://')) {
                return $sourceUrl;
            }

            return \App\Models\ConstructorAsset::absolutePublicUrl($sourceUrl);
        }

        $png = $this->toTransparentSquarePng($binary, $size);
        if ($png === null) {
            return null;
        }

        $filename = 'ctor_hand_'.time().'_'.substr(sha1($sourceUrl.microtime(true)), 0, 10).'.png';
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
     * Contain в квадрат size×size на прозрачном холсте (без растягивания).
     */
    public function toTransparentSquarePng(string $binary, ?int $size = null): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagepng')) {
            return null;
        }

        $size = $this->resolveSize($size);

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

        imagealphablending($src, false);
        imagesavealpha($src, true);

        $scale = min($size / $sw, $size / $sh);
        $dw = max(1, (int) round($sw * $scale));
        $dh = max(1, (int) round($sh * $scale));
        $dx = (int) floor(($size - $dw) / 2);
        $dy = (int) floor(($size - $dh) / 2);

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
        imagecopyresampled($dst, $src, $dx, $dy, 0, 0, $dw, $dh, $sw, $sh);
        imagedestroy($src);

        imagealphablending($dst, false);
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

    private function resolveSize(?int $size): int
    {
        if ($size === null || $size < 1) {
            return self::SIZE;
        }

        return $size;
    }

    private function readBinary(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        if (preg_match('#/storage/uploads/([^?\#]+)#', $url, $m)) {
            $local = storage_path('app/public/uploads/'.rawurldecode(basename($m[1])));
            if (! is_file($local)) {
                $local = storage_path('app/public/uploads/'.basename($m[1]));
            }
            if (is_file($local)) {
                $bin = @file_get_contents($local);

                return $bin === false ? null : $bin;
            }
        }

        if (str_starts_with($url, '/storage/uploads/')) {
            $local = storage_path('app/public/uploads/'.rawurldecode(basename($url)));
            if (! is_file($local)) {
                $local = storage_path('app/public/uploads/'.basename($url));
            }
            if (is_file($local)) {
                $bin = @file_get_contents($local);

                return $bin === false ? null : $bin;
            }
        }

        if (! preg_match('#^https?://#i', $url)) {
            return null;
        }

        $ctx = stream_context_create([
            'http' => ['timeout' => 20, 'follow_location' => 1],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $bin = @file_get_contents($url, false, $ctx);

        return $bin === false ? null : $bin;
    }
}
