<?php

namespace App\Services;

use App\Models\Upload;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

/**
 * Нормализация медиа обзоров: единый формат и меньший вес.
 * Фото → WebP (длинная сторона ≤ 1080), видео → H.264 MP4 без звука.
 * Видео: по возможности remux (-c:v copy), иначе ultrafast encode ≤ 720p.
 */
class ShowcaseMediaOptimizeService
{
    public const MAX_EDGE = 1080;

    /** Для полного перекодирования — меньше сторона = быстрее. */
    public const VIDEO_ENCODE_EDGE = 720;

    public const THUMB_EDGE = 540;

    public const IMAGE_QUALITY = 72;

    public const VIDEO_CRF = 28;

    public const VIDEO_PRESET = 'ultrafast';

    /**
     * @return bool true если обработка успешна (или медиа уже не требует действий)
     */
    public function optimizeUpload(Upload $upload, ?float $trimStart = null, ?float $trimEnd = null): bool
    {
        $mime = (string) $upload->mime;
        if (str_starts_with($mime, 'video/')) {
            return $this->optimizeVideo($upload, $trimStart, $trimEnd);
        }
        if (str_starts_with($mime, 'image/')) {
            return $this->optimizeImage($upload);
        }

        return false;
    }

    /**
     * Обратная совместимость: mute = полная оптимизация видео.
     */
    public function muteUpload(Upload $upload): bool
    {
        if (! str_starts_with((string) $upload->mime, 'video/')) {
            return true;
        }

        return $this->optimizeVideo($upload);
    }

    private function optimizeImage(Upload $upload): bool
    {
        $disk = Storage::disk('public');
        $sourceName = $upload->optimized_filename ?: $upload->filename;
        if (! $sourceName) {
            return false;
        }

        $sourcePath = $disk->path('uploads/'.$sourceName);
        if (! is_file($sourcePath)) {
            Log::warning('ShowcaseMediaOptimize: image missing', ['upload_id' => $upload->id]);

            return false;
        }

        try {
            $manager = new ImageManager(new Driver);
            $image = $manager->read($sourcePath);
            $width = $image->width();
            $height = $image->height();
            $long = max($width, $height);
            $mimeIn = strtolower((string) $upload->mime);
            $alreadyReady = $long <= self::MAX_EDGE
                && in_array($mimeIn, ['image/jpeg', 'image/jpg', 'image/webp'], true)
                && filesize($sourcePath) <= 2 * 1024 * 1024;

            // Клиент уже нормализовал (Android/Web) — только превью, без повторного encode основного файла
            if ($alreadyReady) {
                $ext = str_contains($mimeIn, 'webp') ? 'webp' : 'jpg';
                $base = $this->baseName($upload->filename ?: $sourceName);
                $thumbName = $base.'_sc_thumb.'.$ext;
                $thumbPath = $disk->path('uploads/'.$thumbName);
                $thumb = $manager->read($sourcePath);
                $tw = $thumb->width();
                $th = $thumb->height();
                $tLong = max($tw, $th);
                if ($tLong > self::THUMB_EDGE) {
                    if ($tw >= $th) {
                        $thumb->scale(width: self::THUMB_EDGE);
                    } else {
                        $thumb->scale(height: self::THUMB_EDGE);
                    }
                }
                if ($ext === 'webp' && function_exists('imagewebp')) {
                    $thumb->toWebp(self::IMAGE_QUALITY)->save($thumbPath);
                } else {
                    $thumb->toJpeg(self::IMAGE_QUALITY)->save($thumbPath);
                }

                $oldThumb = $upload->thumbnail_filename;
                $upload->optimized_filename = null;
                $upload->thumbnail_filename = is_file($thumbPath) ? $thumbName : $sourceName;
                $upload->size = (int) filesize($sourcePath);
                $upload->save();
                $this->deleteIfUnused($disk, $oldThumb, [$sourceName, $thumbName]);
                Log::info('ShowcaseMediaOptimize: image client-ready, thumb only', [
                    'upload_id' => $upload->id,
                ]);

                return true;
            }

            if ($long > self::MAX_EDGE) {
                if ($width >= $height) {
                    $image->scale(width: self::MAX_EDGE);
                } else {
                    $image->scale(height: self::MAX_EDGE);
                }
            }

            $useWebp = function_exists('imagewebp');
            $ext = $useWebp ? 'webp' : 'jpg';
            $mime = $useWebp ? 'image/webp' : 'image/jpeg';
            $base = $this->baseName($upload->filename ?: $sourceName);
            $optimizedName = $base.'_sc.'.$ext;
            $optimizedPath = $disk->path('uploads/'.$optimizedName);

            if ($useWebp) {
                $image->toWebp(self::IMAGE_QUALITY)->save($optimizedPath);
            } else {
                $image->toJpeg(self::IMAGE_QUALITY)->save($optimizedPath);
            }

            if (! is_file($optimizedPath) || filesize($optimizedPath) < 1) {
                return false;
            }

            // Превью для ленты
            $thumb = $manager->read($optimizedPath);
            $tw = $thumb->width();
            $th = $thumb->height();
            $tLong = max($tw, $th);
            if ($tLong > self::THUMB_EDGE) {
                if ($tw >= $th) {
                    $thumb->scale(width: self::THUMB_EDGE);
                } else {
                    $thumb->scale(height: self::THUMB_EDGE);
                }
            }
            $thumbName = $base.'_sc_thumb.'.$ext;
            $thumbPath = $disk->path('uploads/'.$thumbName);
            if ($useWebp) {
                $thumb->toWebp(self::IMAGE_QUALITY)->save($thumbPath);
            } else {
                $thumb->toJpeg(self::IMAGE_QUALITY)->save($thumbPath);
            }

            $oldOptimized = $upload->optimized_filename;
            $oldThumb = $upload->thumbnail_filename;

            $upload->optimized_filename = $optimizedName;
            $upload->thumbnail_filename = is_file($thumbPath) ? $thumbName : $optimizedName;
            $upload->mime = $mime;
            $upload->size = (int) filesize($optimizedPath);
            $upload->save();

            $this->deleteIfUnused($disk, $oldOptimized, [$optimizedName, $upload->filename, $thumbName]);
            $this->deleteIfUnused($disk, $oldThumb, [$optimizedName, $upload->filename, $thumbName, $oldOptimized]);

            // Тяжёлый оригинал больше не нужен для обзора — оставляем лёгкий файл как основной
            if ($upload->filename && $upload->filename !== $optimizedName) {
                $origPath = $disk->path('uploads/'.$upload->filename);
                if (is_file($origPath) && filesize($origPath) > filesize($optimizedPath)) {
                    @unlink($origPath);
                    $upload->filename = $optimizedName;
                    $upload->save();
                }
            }

            return true;
        } catch (\Throwable $e) {
            Log::error('ShowcaseMediaOptimize: image failed', [
                'upload_id' => $upload->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function optimizeVideo(Upload $upload, ?float $trimStart = null, ?float $trimEnd = null): bool
    {
        $disk = Storage::disk('public');
        $path = $disk->path('uploads/'.$upload->filename);
        if (! is_file($path)) {
            Log::warning('ShowcaseMediaOptimize: video missing', ['upload_id' => $upload->id]);

            return false;
        }

        $ffmpeg = trim((string) shell_exec('command -v ffmpeg 2>/dev/null'));
        if ($ffmpeg === '') {
            Log::warning('ShowcaseMediaOptimize: ffmpeg not found', ['upload_id' => $upload->id]);

            return false;
        }

        $base = $this->baseName($upload->filename);
        $workPath = $path;
        $clipTmp = null;

        if ($trimStart !== null && $trimEnd !== null && $trimEnd > $trimStart) {
            $clipTmp = $disk->path('uploads/'.$base.'_clip.tmp.mp4');
            @unlink($clipTmp);
            if (! $this->extractClip($ffmpeg, $path, $clipTmp, $trimStart, $trimEnd)) {
                Log::error('ShowcaseMediaOptimize: trim failed', ['upload_id' => $upload->id]);

                return false;
            }
            $workPath = $clipTmp;
            Log::info('ShowcaseMediaOptimize: video trimmed', [
                'upload_id' => $upload->id,
                'start' => $trimStart,
                'end' => $trimEnd,
            ]);
        }

        $probe = $this->probeVideo($workPath);
        $finalName = $base.'.mp4';
        $finalPath = $disk->path('uploads/'.$finalName);

        // Уже с клиента: H.264, без звука, без trim, размер ок — только poster
        $clientReady = $trimStart === null
            && $trimEnd === null
            && $this->canRemuxCopy($probe)
            && empty($probe['has_audio']);

        $ok = false;
        if ($clientReady) {
            if (realpath($workPath) && realpath($workPath) === realpath($finalPath)) {
                $ok = true;
            } elseif (@rename($workPath, $finalPath) || (@copy($workPath, $finalPath) && @unlink($workPath))) {
                $ok = is_file($finalPath);
            }
            if ($ok) {
                Log::info('ShowcaseMediaOptimize: video client-ready, poster only', [
                    'upload_id' => $upload->id,
                ]);
            }
        }

        if (! $ok && $this->canRemuxCopy($probe)) {
            $ok = $this->remuxStripAudio($ffmpeg, $workPath, $finalPath, $probe['has_audio']);
            if ($ok) {
                Log::info('ShowcaseMediaOptimize: video remux/copy', ['upload_id' => $upload->id]);
            }
        }

        if (! $ok) {
            $ok = $this->encodeVideoFast($ffmpeg, $workPath, $finalPath);
            if ($ok) {
                Log::info('ShowcaseMediaOptimize: video re-encoded', ['upload_id' => $upload->id]);
            }
        }

        if ($clipTmp && is_file($clipTmp)) {
            @unlink($clipTmp);
        }

        if (! $ok) {
            return false;
        }

        if ($path !== $finalPath && is_file($path)) {
            @unlink($path);
        }

        $upload->filename = $finalName;
        $upload->mime = 'video/mp4';
        $upload->size = (int) filesize($finalPath);
        $upload->optimized_filename = null;

        $posterName = $this->makeVideoPoster($ffmpeg, $finalPath, $base);
        if ($posterName) {
            $oldThumb = $upload->thumbnail_filename;
            $upload->thumbnail_filename = $posterName;
            $this->deleteIfUnused($disk, $oldThumb, [$posterName, $finalName]);
        }

        $upload->save();

        return true;
    }

    private function extractClip(string $ffmpeg, string $src, string $dst, float $start, float $end): bool
    {
        $duration = max(0.1, $end - $start);
        // -ss до -i — быстрее seek; copy если получается, иначе encode
        $cmdCopy = sprintf(
            '%s -y -ss %s -i %s -t %s -map 0:v:0 -c:v copy -an -movflags +faststart %s 2>&1',
            escapeshellarg($ffmpeg),
            escapeshellarg(number_format($start, 3, '.', '')),
            escapeshellarg($src),
            escapeshellarg(number_format($duration, 3, '.', '')),
            escapeshellarg($dst)
        );
        $out = [];
        $code = 0;
        exec($cmdCopy, $out, $code);
        if ($code === 0 && is_file($dst) && filesize($dst) > 0) {
            return true;
        }
        @unlink($dst);

        $vf = $this->videoScaleFilter();
        $cmdEncode = sprintf(
            '%s -y -ss %s -i %s -t %s -map 0:v:0 -vf %s -c:v libx264 -preset %s -crf %d -pix_fmt yuv420p -an -movflags +faststart -threads 0 %s 2>&1',
            escapeshellarg($ffmpeg),
            escapeshellarg(number_format($start, 3, '.', '')),
            escapeshellarg($src),
            escapeshellarg(number_format($duration, 3, '.', '')),
            escapeshellarg($vf),
            escapeshellarg(self::VIDEO_PRESET),
            self::VIDEO_CRF,
            escapeshellarg($dst)
        );
        $out = [];
        $code = 0;
        exec($cmdEncode, $out, $code);
        if ($code !== 0 || ! is_file($dst) || filesize($dst) < 1) {
            @unlink($dst);
            Log::warning('ShowcaseMediaOptimize: extractClip failed', [
                'code' => $code,
                'out' => implode("\n", array_slice($out, -20)),
            ]);

            return false;
        }

        return true;
    }

    /**
     * @return array{codec: ?string, width: int, height: int, has_audio: bool}
     */
    private function probeVideo(string $path): array
    {
        $raw = trim((string) shell_exec(sprintf(
            'ffprobe -v error -select_streams v:0 -show_entries stream=codec_name,width,height -of csv=p=0 %s 2>/dev/null',
            escapeshellarg($path)
        )));
        $parts = $raw !== '' ? str_getcsv($raw) : [];
        $codec = isset($parts[0]) ? strtolower(trim((string) $parts[0])) : null;
        $width = isset($parts[1]) ? (int) $parts[1] : 0;
        $height = isset($parts[2]) ? (int) $parts[2] : 0;

        $audio = trim((string) shell_exec(sprintf(
            'ffprobe -v error -select_streams a -show_entries stream=index -of csv=p=0 %s 2>/dev/null',
            escapeshellarg($path)
        )));

        return [
            'codec' => $codec,
            'width' => $width,
            'height' => $height,
            'has_audio' => $audio !== '',
        ];
    }

    /**
     * @param  array{codec: ?string, width: int, height: int, has_audio: bool}  $probe
     */
    private function canRemuxCopy(array $probe): bool
    {
        if (($probe['codec'] ?? null) !== 'h264') {
            return false;
        }
        $long = max($probe['width'], $probe['height']);
        // Уже укладывается в лимит превью/экрана — scale не нужен
        if ($long <= 0 || $long > self::MAX_EDGE) {
            return false;
        }

        return true;
    }

    private function remuxStripAudio(string $ffmpeg, string $src, string $dst, bool $hasAudio): bool
    {
        $tmp = $dst.'.remux.tmp.mp4';
        @unlink($tmp);

        // Уже без звука и тот же путь — ничего не делаем
        if (! $hasAudio && realpath($src) && realpath($dst) && realpath($src) === realpath($dst)) {
            return true;
        }

        $cmd = sprintf(
            '%s -y -i %s -map 0:v:0 -c:v copy -an -movflags +faststart %s 2>&1',
            escapeshellarg($ffmpeg),
            escapeshellarg($src),
            escapeshellarg($tmp)
        );

        $out = [];
        $code = 0;
        exec($cmd, $out, $code);
        if ($code !== 0 || ! is_file($tmp) || filesize($tmp) < 1) {
            @unlink($tmp);
            Log::warning('ShowcaseMediaOptimize: remux failed, will re-encode', [
                'code' => $code,
                'out' => implode("\n", array_slice($out, -15)),
            ]);

            return false;
        }

        if (! @rename($tmp, $dst)) {
            if (@copy($tmp, $dst)) {
                @unlink($tmp);

                return is_file($dst);
            }
            @unlink($tmp);

            return false;
        }

        return true;
    }

    private function encodeVideoFast(string $ffmpeg, string $src, string $dst): bool
    {
        $tmp = $dst.'.opt.tmp.mp4';
        @unlink($tmp);

        $vf = $this->videoScaleFilter();
        $cmd = sprintf(
            '%s -y -i %s -map 0:v:0 -vf %s -c:v libx264 -preset %s -crf %d -pix_fmt yuv420p -an -movflags +faststart -threads 0 %s 2>&1',
            escapeshellarg($ffmpeg),
            escapeshellarg($src),
            escapeshellarg($vf),
            escapeshellarg(self::VIDEO_PRESET),
            self::VIDEO_CRF,
            escapeshellarg($tmp)
        );
        $out = [];
        $code = 0;
        exec($cmd, $out, $code);

        if ($code !== 0 || ! is_file($tmp) || filesize($tmp) < 1) {
            Log::error('ShowcaseMediaOptimize: video encode failed', [
                'code' => $code,
                'out' => implode("\n", array_slice($out, -30)),
            ]);
            @unlink($tmp);

            return false;
        }

        if (! @rename($tmp, $dst)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /**
     * Scale ≤ EDGE с чётными сторонами (иначе libx264 падает на портретных 1920×1080 → 405×720).
     */
    private function videoScaleFilter(int $edge = self::VIDEO_ENCODE_EDGE): string
    {
        return sprintf(
            'scale=%d:%d:force_original_aspect_ratio=decrease,scale=trunc(iw/2)*2:trunc(ih/2)*2,setsar=1',
            $edge,
            $edge
        );
    }

    private function makeVideoPoster(string $ffmpeg, string $videoPath, string $base): ?string
    {
        $disk = Storage::disk('public');
        // JPEG: Telegram/VK не показывают WebP в link preview
        $posterName = $base.'_sc_poster.jpg';
        $posterPath = $disk->path('uploads/'.$posterName);
        @unlink($posterPath);
        // Удаляем старый webp-постер, если был
        $legacyWebp = $disk->path('uploads/'.$base.'_sc_poster.webp');
        if (is_file($legacyWebp)) {
            @unlink($legacyWebp);
        }

        $vf = $this->videoScaleFilter(self::THUMB_EDGE);
        // -ss до -i: быстрее seek к первому кадру; сразу JPEG
        $cmd = sprintf(
            '%s -y -ss 0 -i %s -frames:v 1 -vf %s -q:v 3 %s 2>&1',
            escapeshellarg($ffmpeg),
            escapeshellarg($videoPath),
            escapeshellarg($vf),
            escapeshellarg($posterPath)
        );
        exec($cmd, $out, $code);
        if ($code !== 0 || ! is_file($posterPath) || filesize($posterPath) < 1) {
            @unlink($posterPath);
            Log::warning('ShowcaseMediaOptimize: poster failed', [
                'code' => $code,
                'out' => implode("\n", array_slice($out, -15)),
            ]);

            return null;
        }

        return $posterName;
    }

    /**
     * JPEG для Open Graph: минимум крупный кадр 1200×630 (Telegram капризен к мелким постерам
     * и к twitter:card=player / og:type=video.other — MAX при этом может показывать превью).
     */
    public function ensureOgJpegPath(?string $sourceFilename): ?string
    {
        if (! $sourceFilename) {
            return null;
        }

        $disk = Storage::disk('public');
        $srcPath = $disk->path('uploads/'.$sourceFilename);
        if (! is_file($srcPath) || filesize($srcPath) < 1) {
            return null;
        }

        $base = pathinfo($sourceFilename, PATHINFO_FILENAME);
        // Новое имя — сброс кэша Telegram, где залипло пустое превью
        $shareName = $base.'_tg_share.jpg';
        $sharePath = $disk->path('uploads/'.$shareName);
        if (is_file($sharePath) && filesize($sharePath) > 1000) {
            return $sharePath;
        }

        $workPath = $srcPath;
        $ext = strtolower((string) pathinfo($sourceFilename, PATHINFO_EXTENSION));
        $tmpConverted = null;
        if (! in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
            $tmpConverted = $sharePath.'.src.jpg';
            try {
                $manager = new ImageManager(new Driver);
                $manager->read($srcPath)->toJpeg(90)->save($tmpConverted);
                $workPath = $tmpConverted;
            } catch (\Throwable $e) {
                Log::warning('ShowcaseMediaOptimize: og source convert failed', [
                    'source' => $sourceFilename,
                    'error' => $e->getMessage(),
                ]);

                return null;
            }
        }

        try {
            $manager = new ImageManager(new Driver);
            $src = $manager->read($workPath);
            $sw = max(1, $src->width());
            $sh = max(1, $src->height());

            $canvasW = 1200;
            $canvasH = 630;
            $scale = min($canvasW / $sw, $canvasH / $sh);
            $dw = max(1, (int) round($sw * $scale));
            $dh = max(1, (int) round($sh * $scale));
            $src->scale(width: $dw, height: $dh);

            $canvas = $manager->create($canvasW, $canvasH)->fill('000000');
            $canvas->place($src, 'center');
            $canvas->toJpeg(85)->save($sharePath);
        } catch (\Throwable $e) {
            Log::warning('ShowcaseMediaOptimize: tg share jpeg failed', [
                'source' => $sourceFilename,
                'error' => $e->getMessage(),
            ]);
            if ($tmpConverted) {
                @unlink($tmpConverted);
            }

            return null;
        }

        if ($tmpConverted) {
            @unlink($tmpConverted);
        }

        return is_file($sharePath) && filesize($sharePath) > 1000 ? $sharePath : null;
    }

    private function baseName(string $filename): string
    {
        $name = pathinfo($filename, PATHINFO_FILENAME);
        $name = preg_replace('/(_optimized|_sc|_sc_thumb|_sc_poster|_thumb64|_thumb)$/', '', $name) ?: $name;

        return $name !== '' ? $name : ('showcase_'.uniqid());
    }

    private function deleteIfUnused($disk, ?string $name, array $keep): void
    {
        if (! $name || in_array($name, $keep, true)) {
            return;
        }
        $path = $disk->path('uploads/'.$name);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
