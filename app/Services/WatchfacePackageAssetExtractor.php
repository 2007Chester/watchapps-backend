<?php

namespace App\Services;

use App\Models\Upload;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

/**
 * Извлекает иконку (preview) и скриншот AOD из WFF/APK-пакета циферблата.
 */
class WatchfacePackageAssetExtractor
{
    public const ICON_SIZE = 512;

    public const AOD_SIZE = 450;

    /**
     * @return array{icon: ?array{upload_id: int, url: string, source: string}, aod: ?array{upload_id: int, url: string, source: string}}
     */
    public function extractAndStore(
        string $packagePath,
        int $userId,
        callable $urlResolver,
        bool $extractIcon = true,
        bool $extractAod = true
    ): array {
        $result = ['icon' => null, 'aod' => null];

        if (! is_file($packagePath) || (! $extractIcon && ! $extractAod)) {
            return $result;
        }

        $zip = new \ZipArchive;
        if ($zip->open($packagePath) !== true) {
            return $result;
        }

        try {
            $entries = $this->collectImageEntries($zip);
            $iconEntry = $extractIcon ? $this->pickIconEntry($entries) : null;

            if ($iconEntry !== null) {
                $binary = $zip->getFromIndex($iconEntry['index']);
                if (is_string($binary) && $binary !== '') {
                    $normalized = $this->normalizeSquarePng($binary, self::ICON_SIZE);
                    if ($normalized !== null) {
                        $upload = $this->storePngUpload(
                            $normalized,
                            $userId,
                            'icon_from_package.png',
                            'pkg_icon_'
                        );
                        $result['icon'] = [
                            'upload_id' => $upload->id,
                            'url' => $urlResolver($upload->filename),
                            'source' => $iconEntry['name'],
                        ];
                    }
                }
            }
        } finally {
            $zip->close();
        }

        if ($extractAod) {
            $png = $this->renderAmbient($packagePath);
            if ($png !== null) {
                $upload = $this->storePngUpload($png, $userId, 'aod_from_package.png', 'pkg_aod_');
                $result['aod'] = [
                    'upload_id' => $upload->id,
                    'url' => $urlResolver($upload->filename),
                    'source' => 'WFF_AMBIENT',
                ];
            }
        }

        return $result;
    }

    /**
     * @return list<array{index: int, name: string, basename: string, size: int}>
     */
    private function collectImageEntries(\ZipArchive $zip): array
    {
        $entries = [];
        if ($zip->numFiles > 4096) {
            return [];
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (! $stat || empty($stat['name']) || $stat['size'] > 8388608
                || $stat['size'] > max(8192, 150 * $stat['comp_size'])) {
                continue;
            }
            $name = (string) $stat['name'];
            if (str_ends_with($name, '/')) {
                continue;
            }
            $lower = strtolower($name);
            if (! preg_match('/\.(png|webp|jpe?g)$/', $lower)) {
                continue;
            }
            $basename = strtolower(basename($name));
            $entries[] = [
                'index' => $i,
                'name' => $name,
                'basename' => $basename,
                'size' => (int) ($stat['size'] ?? 0),
            ];
        }

        return $entries;
    }

    /**
     * @param  list<array{index: int, name: string, basename: string, size: int}>  $entries
     * @return array{index: int, name: string, basename: string, size: int}|null
     */
    private function pickIconEntry(array $entries): ?array
    {
        $priorities = [
            'preview_circular.png',
            'preview.png',
            'screenshot.png',
        ];

        foreach ($priorities as $wanted) {
            foreach ($entries as $entry) {
                if ($entry['basename'] === $wanted) {
                    return $entry;
                }
            }
        }

        return null;
    }

    // A named drawable may be a digit, overlay or hand. Only accept a verified
    // full AMBIENT scene. The optional lookup must never break icon extraction.
    private function renderAmbient(string $path): ?string
    {
        $cli = config('wff_preview.renderer');
        if (! $cli || ! is_file($cli) || is_link($path) || filesize($path) > 48 * 1048576) {
            return null;
        }
        try {
            $sha = hash_file('sha256', $path);
            $key = 'wff-aod:'.config('wff_preview.version').':'.$sha;
            $png = Cache::get($key);
            if (is_string($png)) {
                return $png ?: null;
            }

            return Cache::lock('wff-aod:worker', 18)->get(function () use ($path, $cli, $sha, $key) {
                $dir = storage_path('app/private/aod-'.bin2hex(random_bytes(16)));
                if (! mkdir($dir, 0700, true)) {
                    return null;
                }
                $out = $dir.'/ambient.png';
                try {
                    $process = new Process(['/usr/bin/env', '-i', 'PATH=/usr/bin:/bin', 'WFF_REQUIRE_SANDBOX=1',
                        '/usr/bin/python3', '-I', '-B', $cli, '--ambient', '--input', $path, '--output', $out], $dir);
                    $exit = $process->setTimeout(12)->run();
                    $meta = json_decode($process->getOutput(), true);
                    if ($exit !== 0 || ($meta['mode'] ?? '') !== 'ambient'
                        || ($meta['version'] ?? '') !== config('wff_preview.version')
                        || ($meta['sha256'] ?? '') !== $sha || ! is_file($out) || is_link($out)
                        || filesize($out) > 1048576 || hash_file('sha256', $out) !== ($meta['output_sha256'] ?? '')) {
                        if (in_array($exit, [2, 3, 4], true)) {
                            Cache::put($key, '', 300);
                        }

                        return null;
                    }
                    $info = getimagesize($out);
                    if (! $info || $info[0] !== self::AOD_SIZE || $info[1] !== self::AOD_SIZE || $info[2] !== IMAGETYPE_PNG) {
                        return null;
                    }
                    $png = file_get_contents($out);
                    Cache::put($key, $png, 600);

                    return $png;
                } finally {
                    if (is_file($out)) {
                        unlink($out);
                    }
                    rmdir($dir);
                }
            }) ?: null;
        } catch (\Throwable $e) {
            \Log::warning('Ambient preview unavailable', ['exception' => $e::class]);

            return null;
        }
    }

    private function normalizeSquarePng(string $binary, int $size): ?string
    {
        $info = @getimagesizefromstring($binary);
        if (! $info || $info[0] > 4096 || $info[1] > 4096 || $info[0] * $info[1] > 8388608
            || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            return null;
        }
        try {
            $manager = new ImageManager(new Driver);
            $image = $manager->read($binary);
            $image->cover($size, $size);

            return $image->toPng()->toString();
        } catch (\Throwable $e) {
            \Log::warning('WatchfacePackageAssetExtractor: normalize failed', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function storePngUpload(string $pngBinary, int $userId, string $originalName, string $prefix): Upload
    {
        $filename = $prefix.time().'_'.substr(sha1($pngBinary.microtime(true)), 0, 10).'.png';
        Storage::disk('public')->put('uploads/'.$filename, $pngBinary);

        return Upload::create([
            'filename' => $filename,
            'original_name' => $originalName,
            'mime' => 'image/png',
            'size' => strlen($pngBinary),
            'user_id' => $userId,
        ]);
    }
}
