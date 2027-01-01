<?php

namespace App\Services;

/**
 * Нормализация индексов каталога конструктора: вписать в 450×450 PNG с прозрачным фоном.
 */
class ConstructorIndicesNormalizer
{
    public const SIZE = 450;

    /**
     * Читает изображение по URL, сохраняет PNG 450×450 с прозрачностью.
     *
     * @return string|null URL (/storage/uploads/...) или null
     */
    public function normalizeToCatalogUrl(string $sourceUrl): ?string
    {
        $binary = $this->readBinary($sourceUrl);
        if ($binary === null || $binary === '') {
            return null;
        }

        $png = $this->toTransparentPng($binary);
        if ($png === null) {
            return null;
        }

        $filename = 'ctor_indices_'.time().'_'.substr(sha1($sourceUrl.microtime(true)), 0, 10).'.png';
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
     * Contain в квадрат SIZE×SIZE на прозрачном холсте; почти белый фон (углы) снимается.
     */
    public function toTransparentPng(string $binary): ?string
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

        imagealphablending($src, false);
        imagesavealpha($src, true);

        $size = self::SIZE;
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

        imagecopyresampled($dst, $src, $dx, $dy, 0, 0, $dw, $dh, $sw, $sh);
        imagedestroy($src);

        $this->punchNearWhiteBackground($dst);

        ob_start();
        $ok = imagepng($dst, null, 6);
        $png = ob_get_clean();
        imagedestroy($dst);

        if ($ok === false || $png === false || $png === '') {
            return null;
        }

        return $png;
    }

    /**
     * Если углы почти белые/светло-серые — делаем близкий цвет прозрачным (типичный JPG на белом).
     * Уже прозрачные пиксели не трогаем.
     */
    private function punchNearWhiteBackground(\GdImage $img): void
    {
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < 2 || $h < 2) {
            return;
        }

        $corners = [
            imagecolorat($img, 0, 0),
            imagecolorat($img, $w - 1, 0),
            imagecolorat($img, 0, $h - 1),
            imagecolorat($img, $w - 1, $h - 1),
        ];

        $samples = [];
        foreach ($corners as $c) {
            $a = ($c >> 24) & 0x7F;
            if ($a > 100) {
                continue; // угол уже прозрачный
            }
            $r = ($c >> 16) & 0xFF;
            $g = ($c >> 8) & 0xFF;
            $b = $c & 0xFF;
            // Только светлый «бумажный» фон
            if ($r < 220 || $g < 220 || $b < 220) {
                return;
            }
            $samples[] = [$r, $g, $b];
        }
        if ($samples === []) {
            return;
        }

        $tr = (int) round(array_sum(array_column($samples, 0)) / count($samples));
        $tg = (int) round(array_sum(array_column($samples, 1)) / count($samples));
        $tb = (int) round(array_sum(array_column($samples, 2)) / count($samples));
        $tol = 28;
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);

        imagealphablending($img, false);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($img, $x, $y);
                $a = ($c >> 24) & 0x7F;
                if ($a > 20) {
                    continue;
                }
                $r = ($c >> 16) & 0xFF;
                $g = ($c >> 8) & 0xFF;
                $b = $c & 0xFF;
                if (abs($r - $tr) <= $tol && abs($g - $tg) <= $tol && abs($b - $tb) <= $tol) {
                    imagesetpixel($img, $x, $y, $transparent);
                }
            }
        }
        imagesavealpha($img, true);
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
