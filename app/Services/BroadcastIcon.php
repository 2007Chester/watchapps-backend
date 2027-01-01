<?php

namespace App\Services;

use App\Models\Watchface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

final class BroadcastIcon
{
    private const DIR = 'uploads/animated-icons/';

    public const SUFFIX = '.watch-v3.';

    public static function customImage(Watchface $watchface): ?string
    {
        if (! $watchface->exists && ! $watchface->relationLoaded('files')) {
            return null;
        }
        $watchface->loadMissing('files.upload');
        $file = \App\Support\WatchfaceLocale::pickLocalizedFiles(
            $watchface->files, 'push_notification', \App\Support\WatchfaceLocale::DEFAULT
        )->first();
        $upload = $file?->upload;
        if (! $upload) {
            return null;
        }
        $disk = Storage::disk('public');
        foreach ([$upload->filename, $upload->optimized_filename, $upload->thumbnail_filename] as $name) {
            if (! $name || basename($name) !== $name || ! preg_match('/\.(jpe?g|png|webp)$/iD', $name)) {
                continue;
            }
            $path = $disk->path('uploads/'.$name);
            if (is_file($path) && ! is_link($path) && filesize($path) && @getimagesize($path)) {
                return $name;
            }
        }

        return null;
    }

    public static function email(Watchface $watchface, ?string $fallback): ?string
    {
        if ($name = self::customImage($watchface)) {
            return Storage::disk('public')->url('uploads/'.$name);
        }
        $gif = self::gif($watchface);

        return $gif ? Storage::disk('public')->url(self::DIR.basename($gif)) : $fallback;
    }

    public static function gif(Watchface $watchface): ?string
    {
        return self::file($watchface, 'gif');
    }

    public static function video(Watchface $watchface): ?string
    {
        return self::file($watchface, 'mp4');
    }

    // Only local, immutable names issued by AnimatedIcon. No network media input.
    private static function file(Watchface $watchface, string $ext): ?string
    {
        $name = $watchface->animated_icon;
        if (! $name || ! preg_match('/\A[0-9]+_[a-f0-9]{32}\.webp\z/', $name)) {
            return null;
        }

        if (self::customImage($watchface)) {
            return null;
        }

        $suffix = self::SUFFIX.$ext;
        $key = "broadcast-icon:$name$suffix";
        try {
            $source = Storage::disk('public')->path(self::DIR.$name);
            $target = $source.$suffix;
            if (! is_file($source) || is_link($source) || filesize($source) > 1048576) {
                return null;
            }
            if (is_file($target)) {
                return $target;
            }
            if (Cache::has($key.':failed')) {
                return null;
            }

            return Cache::lock($key, 45)->block(15, function () use ($source, $target, $ext) {
                clearstatcache(true, $target);
                if (is_file($target)) {
                    return $target;
                }
                $tmp = $target.'.'.bin2hex(random_bytes(6)).'.tmp';
                try {
                    self::encode($source, $tmp, $ext);
                    if (! is_file($tmp) || ! filesize($tmp) || filesize($tmp) > 4194304 || ! rename($tmp, $target)) {
                        throw new \RuntimeException('Invalid broadcast media');
                    }

                    return $target;
                } finally {
                    if (is_file($tmp)) {
                        unlink($tmp);
                    }
                }
            });
        } catch (\Throwable $e) {
            Log::warning('Animated broadcast icon unavailable', ['id' => $watchface->id, 'format' => $ext, 'error' => $e::class]);
            try {
                Cache::put($key.':failed', true, 300);
            } catch (\Throwable) {
                // A cache outage must not suppress the original static broadcast.
            }

            return null;
        }
    }

    // Derive both formats directly from full-colour frames. A GIF intermediary
    // would quantize the video to 256 colours and round 125 ms frames to 120 ms.
    private static function encode(string $source, string $tmp, string $ext): void
    {
        [$bytes, $delays] = AnimatedIcon::normalize(file_get_contents($source));
        $input = new \Imagick;
        $input->readImageBlob($bytes);
        $frames = $input->coalesceImages();
        $input->clear();
        if ($frames->getNumberImages() !== count($delays)) {
            throw new \RuntimeException('Inconsistent WebP frame count');
        }

        $width = $frames->getImageWidth();
        $fixed = count(array_unique($delays)) === 1;
        $tick = $fixed ? $delays[0] : 40;
        $movie = $ext === 'mp4';
        $side = $movie ? 960 : 480;
        $diameter = intdiv($side * 2, 3);
        $watch = tempnam(sys_get_temp_dir(), 'wa-case-');
        if ($watch === false) {
            throw new \RuntimeException('No watch template workspace');
        }
        try {
            [$x, $y] = self::watchOverlay($watch, $side, $diameter);
            // The one transparent PNG is held over the entire moving dial.
            $filter = "[0:v]scale=$diameter:$diameter:flags=lanczos,format=rgb24,pad=$side:$side:$x:{$y}[dial];"
                .'[dial][1:v]overlay=format=rgb';
            if (! $movie) {
                $filter .= ',split[a][b];[a]palettegen[pal];[b][pal]paletteuse=dither=bayer:bayer_scale=3:diff_mode=rectangle';
            }
            // GIF timestamps have 10 ms precision. FFmpeg otherwise copies the
            // preceding delay at the end, adding 10 ms to a 48 × 125 ms loop.
            $duration = array_sum($delays);
            $last = round($duration / 10) - round(($duration - $tick) / 10);
            $codec = $movie
                ? ['-c:v', 'libx264', '-crf', '15', '-pix_fmt', 'yuv420p', '-movflags', '+faststart']
                : ['-gifflags', '+transdiff+offsetting', '-loop', '0', '-final_delay', (string) $last];
            (new Process([
                'ffmpeg', '-nostdin', '-loglevel', 'error', '-filter_complex_threads', '1',
                '-protocol_whitelist', 'pipe', '-f', 'rawvideo', '-pix_fmt', 'rgb24',
                '-video_size', $width.'x'.$width, '-framerate', '1000/'.$tick, '-i', 'pipe:0',
                '-protocol_whitelist', 'file', '-f', 'png_pipe', '-i', $watch,
                '-filter_complex', $filter, '-an', '-map_metadata', '-1', '-threads', '2',
                ...$codec, '-t', '6', '-f', $ext, $tmp,
            ]))->setInput(self::pixels($frames, $delays, $tick, $width))->setTimeout(25)->mustRun();
        } finally {
            $frames->clear();
            unlink($watch);
        }
    }

    private static function pixels(\Imagick $frames, array $delays, int $tick, int $width): \Generator
    {
        $elapsed = $sent = 0;
        foreach ($frames as $index => $frame) {
            $frame->setImageBackgroundColor('black');
            $frame->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
            $frame->setImageDepth(8);
            $frame->setImageFormat('rgb');
            $pixels = $frame->getImageBlob();
            if (strlen($pixels) !== $width * $width * 3) {
                throw new \RuntimeException('Invalid RGB frame');
            }
            // For variable delays round cumulative time to 25 fps, avoiding drift.
            $elapsed += $delays[$index];
            $end = (int) round($elapsed / $tick);
            while ($sent < $end) {
                yield $pixels;
                ++$sent;
            }
        }
    }

    private static function watchOverlay(string $path, int $side, int $diameter): array
    {
        $watch = new \Imagick('png:'.base_path(PushNotificationBannerComposer::TEMPLATE_RELATIVE));
        if ($watch->getImageWidth() !== PushNotificationBannerComposer::TEMPLATE_WIDTH
            || $watch->getImageHeight() !== PushNotificationBannerComposer::TEMPLATE_HEIGHT) {
            throw new \RuntimeException('Unexpected watch template size');
        }
        // Reuse the complete Watch Apps lockup from the notification template.
        $logo = clone $watch;
        $logo->cropImage(432, 360, 120, 532);
        $logo->setImagePage(0, 0, 0, 0);
        $alpha = clone $logo;
        $alpha->setImageAlphaChannel(\Imagick::ALPHACHANNEL_DEACTIVATE);
        $alpha->transformImageColorspace(\Imagick::COLORSPACE_GRAY);
        $max = \Imagick::getQuantumRange()['quantumRangeLong'];
        $alpha->levelImage(0.09 * $max, 1, 0.22 * $max);
        $logo->compositeImage($alpha, \Imagick::COMPOSITE_COPYOPACITY, 0, 0);
        $logo->resizeImage((int) round($side * 0.16), 0, \Imagick::FILTER_LANCZOS, 1);

        // Leave the dial at the same scale, with the crown fully visible.
        $crop = PushNotificationBannerComposer::DIAL_RADIUS * 3;
        $left = 556;
        $top = PushNotificationBannerComposer::DIAL_CENTER_Y - intdiv($crop, 2);
        $watch->cropImage($crop, $crop, $left, $top);
        $watch->setImagePage(0, 0, 0, 0);
        $watch->resizeImage($side, $side, \Imagick::FILTER_LANCZOS, 1);
        $margin = (int) round($side * 0.018);
        $watch->compositeImage($logo, \Imagick::COMPOSITE_OVER, $margin, $margin);
        $watch->setImageAlphaChannel(\Imagick::ALPHACHANNEL_SET);
        $cx = (int) round((PushNotificationBannerComposer::DIAL_CENTER_X - $left) * $side / $crop);
        $cy = intdiv($side, 2);
        $r = intdiv($diameter, 2);
        $mask = new \Imagick;
        $mask->newImage($side, $side, 'transparent');
        $circle = new \ImagickDraw;
        $circle->setFillColor('white');
        $circle->circle($cx - 0.5, $cy - 0.5, $cx - 0.5, $cy - $r);
        $mask->drawImage($circle);
        $watch->compositeImage($mask, \Imagick::COMPOSITE_DSTOUT, 0, 0);
        $watch->stripImage();
        $watch->writeImage('png32:'.$path);

        return [$cx - $r, $cy - $r];
    }
}
