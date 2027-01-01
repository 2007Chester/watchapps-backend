<?php

namespace App\Services;

use App\Models\Watchface;
use App\Models\WatchfaceFile;
use Illuminate\Support\Facades\Log;

/**
 * Собирает баннер для push/мессенджеров: иконка циферблата вставляется
 * в чёрный экран часов на шаблоне, если отдельной картинки push_notification нет.
 */
class PushNotificationBannerComposer
{
    /** Путь к шаблону относительно base_path / resources. */
    public const TEMPLATE_RELATIVE = 'resources/images/push-notification-watch-banner.png';

    /**
     * Координаты экрана часов на шаблоне rew.png 1924×1459.
     * При другом размере шаблона масштабируются пропорционально ширине/высоте.
     */
    public const TEMPLATE_WIDTH = 1924;

    public const TEMPLATE_HEIGHT = 1459;

    /** Подобрано по краю экрана на шаблоне (Hough + визуальная проверка). */
    public const DIAL_CENTER_X = 1218;

    public const DIAL_CENTER_Y = 721;

    public const DIAL_RADIUS = 454;

    private const WATCH_SCALE = 1.10;

    // Leave space for the crown on the right and the wordmark on the left.
    private const PUSH_CENTER_X = 1204;

    /**
     * Собирает JPEG и сохраняет в public/uploads. Возвращает публичный URL или null.
     */
    public function composeForWatchface(Watchface $watchface): ?string
    {
        $watchface->loadMissing('files.upload');

        $iconBinary = $this->resolveDialImageBinary($watchface);
        if ($iconBinary === null) {
            return null;
        }

        $sourceKey = $this->dialImageCacheKey($watchface)
            .'|dial:'.self::PUSH_CENTER_X.','.self::DIAL_CENTER_Y.','.self::DIAL_RADIUS.','.self::WATCH_SCALE;
        $filename = sprintf(
            'push_banner_wf%d_%s.jpg',
            (int) $watchface->id,
            substr(sha1($sourceKey), 0, 12)
        );

        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            Log::warning('PushNotificationBannerComposer: uploads dir unavailable', [
                'watchface_id' => $watchface->id,
                'dir' => $dir,
            ]);

            return null;
        }

        $path = $dir.'/'.$filename;
        if (! is_file($path)) {
            $encoded = $this->compose($iconBinary, true);
            if ($encoded === null || $encoded === '') {
                return null;
            }
            if (@file_put_contents($path, $encoded) === false) {
                Log::warning('PushNotificationBannerComposer: failed to write banner', [
                    'watchface_id' => $watchface->id,
                    'path' => $path,
                ]);

                return null;
            }
        }

        $base = rtrim(
            (string) (config('app.asset_url')
                ?? config('app.frontend_url')
                ?? config('app.url')
                ?? 'https://watchapps.ru'),
            '/'
        );

        return $base.'/storage/uploads/'.$filename;
    }

    /**
     * Собирает PNG из бинарника иконки и шаблона (без записи на диск).
     */
    public function composePng(string $iconBinary): ?string
    {
        return $this->compose($iconBinary, false);
    }

    private function compose(string $iconBinary, bool $jpeg): ?string
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists($jpeg ? 'imagejpeg' : 'imagepng')) {
            return null;
        }

        $templatePath = base_path(self::TEMPLATE_RELATIVE);
        if (! is_file($templatePath)) {
            Log::warning('PushNotificationBannerComposer: template missing', [
                'path' => $templatePath,
            ]);

            return null;
        }

        $template = @imagecreatefrompng($templatePath);
        if ($template === false) {
            return null;
        }

        $icon = @imagecreatefromstring($iconBinary);
        if ($icon === false) {
            imagedestroy($template);

            return null;
        }

        $tw = imagesx($template);
        $th = imagesy($template);
        $scaleX = $tw / self::TEMPLATE_WIDTH;
        $scaleY = $th / self::TEMPLATE_HEIGHT;
        $cx = (int) round(self::PUSH_CENTER_X * $scaleX);
        $cy = (int) round(self::DIAL_CENTER_Y * $scaleY);
        $radius = (int) round(self::DIAL_RADIUS * self::WATCH_SCALE * min($scaleX, $scaleY));
        $diameter = max(2, $radius * 2);

        $template = $this->zoomCase($template, $cx, $cy, $scaleX, $scaleY);
        $masked = $this->makeCircularIcon($icon, $diameter);
        imagedestroy($icon);

        if ($masked === null) {
            imagedestroy($template);

            return null;
        }

        imagealphablending($template, true);
        imagesavealpha($template, true);
        imagecopy(
            $template,
            $masked,
            $cx - $radius,
            $cy - $radius,
            0,
            0,
            $diameter,
            $diameter
        );
        imagedestroy($masked);

        ob_start();
        $ok = $jpeg ? imagejpeg($template, null, 94) : imagepng($template, null, 6);
        $encoded = ob_get_clean();
        imagedestroy($template);

        if ($ok === false || $encoded === false || $encoded === '') {
            return null;
        }

        return $encoded;
    }

    private function zoomCase(\GdImage $source, int $cx, int $cy, float $sx, float $sy): \GdImage
    {
        $w = imagesx($source);
        $h = imagesy($source);
        $result = imagecreatetruecolor($w, $h);
        $dx = $cx - (int) round(self::DIAL_CENTER_X * $sx * self::WATCH_SCALE);
        $dy = $cy - (int) round(self::DIAL_CENTER_Y * $sy * self::WATCH_SCALE);
        imagecopyresampled($result, $source, $dx, $dy, 0, 0,
            (int) round($w * self::WATCH_SCALE), (int) round($h * self::WATCH_SCALE), $w, $h);

        // Restore the original branding. Feather only the dark background around it.
        $right = (int) round(550 * $sx);
        $top = (int) round(500 * $sy);
        $bottom = (int) round(920 * $sy);
        imagecopy($result, $source, 0, $top, 0, $top, $right, $bottom - $top);
        $fade = max(1, (int) round(40 * min($sx, $sy)));
        for ($i = 0; $i < $fade; ++$i) {
            $opacity = (int) round(100 * (1 - $i / $fade));
            $x = $right + $i;
            $y = $top - $i - 1;
            $end = $bottom + $i;
            imagecopymerge($result, $source, $x, $y, $x, $y, 1, $end - $y + 1, $opacity);
            imagecopymerge($result, $source, 0, $y, 0, $y, $x, 1, $opacity);
            imagecopymerge($result, $source, 0, $end, 0, $end, $x, 1, $opacity);
        }

        return $result;
    }

    private function makeCircularIcon(\GdImage $icon, int $diameter): ?\GdImage
    {
        $sw = imagesx($icon);
        $sh = imagesy($icon);
        if ($sw < 1 || $sh < 1 || $diameter < 2) {
            return null;
        }

        // Cover: центральный квадрат иконки → diameter×diameter
        $side = min($sw, $sh);
        $sx = (int) floor(($sw - $side) / 2);
        $sy = (int) floor(($sh - $side) / 2);

        $square = imagecreatetruecolor($diameter, $diameter);
        if ($square === false) {
            return null;
        }
        imagealphablending($square, false);
        imagesavealpha($square, true);
        $transparent = imagecolorallocatealpha($square, 0, 0, 0, 127);
        imagefill($square, 0, 0, $transparent);
        imagealphablending($square, true);
        imagecopyresampled($square, $icon, 0, 0, $sx, $sy, $diameter, $diameter, $side, $side);

        $out = imagecreatetruecolor($diameter, $diameter);
        if ($out === false) {
            imagedestroy($square);

            return null;
        }
        imagealphablending($out, false);
        imagesavealpha($out, true);
        $clear = imagecolorallocatealpha($out, 0, 0, 0, 127);
        imagefill($out, 0, 0, $clear);

        $r = $diameter / 2.0;
        $rInner = $r - 1.0;
        $rOuter = $r;
        $rInner2 = $rInner * $rInner;
        $rOuter2 = $rOuter * $rOuter;

        for ($y = 0; $y < $diameter; $y++) {
            for ($x = 0; $x < $diameter; $x++) {
                $dx = ($x + 0.5) - $r;
                $dy = ($y + 0.5) - $r;
                $d2 = $dx * $dx + $dy * $dy;
                if ($d2 > $rOuter2) {
                    continue;
                }
                $c = imagecolorat($square, $x, $y);
                $cr = ($c >> 16) & 0xFF;
                $cg = ($c >> 8) & 0xFF;
                $cb = $c & 0xFF;
                $ca = ($c >> 24) & 0x7F;
                // Мягкий край круга (антиалиасинг по альфе GD 0..127)
                if ($d2 > $rInner2) {
                    $dist = sqrt($d2);
                    $t = ($dist - $rInner) / max(0.001, $rOuter - $rInner);
                    $edgeA = (int) round(127 * min(1.0, max(0.0, $t)));
                    $ca = max($ca, $edgeA);
                }
                if ($ca >= 127) {
                    continue;
                }
                $col = imagecolorallocatealpha($out, $cr, $cg, $cb, $ca);
                imagesetpixel($out, $x, $y, $col);
            }
        }

        imagedestroy($square);

        return $out;
    }

    private function resolveDialImageBinary(Watchface $watchface): ?string
    {
        $files = $watchface->files ?? collect();
        foreach (['icon', 'watch_screenshot', 'screenshot'] as $type) {
            $file = $files->firstWhere('type', $type);
            if (! $file instanceof WatchfaceFile) {
                continue;
            }
            $binary = $this->readWatchfaceFileBinary($file);
            if ($binary !== null && $binary !== '') {
                return $binary;
            }
        }

        return null;
    }

    private function dialImageCacheKey(Watchface $watchface): string
    {
        $files = $watchface->files ?? collect();
        foreach (['icon', 'watch_screenshot', 'screenshot'] as $type) {
            $file = $files->firstWhere('type', $type);
            if (! $file instanceof WatchfaceFile || ! $file->upload) {
                continue;
            }
            $upload = $file->upload;
            $name = $upload->filename
                ?: $upload->thumbnail_filename
                ?: $upload->optimized_filename
                ?: '';
            if ($name !== '') {
                $local = storage_path('app/public/uploads/'.$name);
                $mtime = is_file($local) ? (string) filemtime($local) : '0';

                return $type.'|'.$name.'|'.$mtime;
            }
        }

        return 'wf'.(string) $watchface->id.'|empty';
    }

    private function readWatchfaceFileBinary(WatchfaceFile $file): ?string
    {
        $upload = $file->upload;
        if (! $upload) {
            return null;
        }

        $candidates = array_values(array_filter([
            $upload->filename,
            $file->type === 'icon' ? $upload->small_thumbnail_filename : null,
            $upload->thumbnail_filename,
            $upload->optimized_filename,
        ]));

        foreach ($candidates as $filename) {
            $path = storage_path('app/public/uploads/'.$filename);
            if (! is_file($path)) {
                continue;
            }
            $bin = @file_get_contents($path);
            if ($bin !== false && $bin !== '') {
                return $bin;
            }
        }

        return null;
    }
}
