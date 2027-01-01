<?php

namespace App\Jobs;

use App\Models\Upload;
use App\Services\AnimatedIcon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

final class RenderWffPreview implements ShouldQueue
{
    use Queueable;

    // Keep this below the database queue's 90-second retry interval.
    public int $timeout = 86;
    public int $tries = 1;

    public function __construct(
        public int $uploadId, public int $owner, public string $sha, public string $attempt
    ) {}

    public static function key(int $owner, string $sha): string
    {
        return 'wff-preview:'.config('wff_preview.version').':'.$owner.':'.$sha;
    }

    public static function source(Upload $upload): ?string
    {
        $name = $upload->filename;
        if (! $name || basename($name) !== $name || ! str_ends_with(strtolower($name), '.apk')) {
            return null;
        }
        $path = Storage::disk('public')->path('uploads/'.$name);

        return is_file($path) && ! is_link($path) && filesize($path) <= 48 * 1048576 ? $path : null;
    }

    private function active(string $key): bool
    {
        return (Cache::get($key)['attempt'] ?? '') === $this->attempt;
    }

    public function handle(): void
    {
        $key = self::key($this->owner, $this->sha);
        if (! $this->active($key)) {
            return;
        }
        $lock = Cache::lock('wff-preview:worker', 115);
        if (! $lock->get()) {
            $this->failed();

            return;
        }
        try {
            Cache::put($key, ['attempt' => $this->attempt, 'status' => 'running'], 125);
            $row = $this->render();
            if ($this->active($key)) {
                Cache::put($key, $row, $row['status'] === 'ready' ? 6 * 86400 : 1800);
            }
        } catch (\Throwable) {
            $this->failed();
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $exception = null): void
    {
        $key = self::key($this->owner, $this->sha);
        if ($this->active($key)) {
            Cache::put($key, ['status' => 'failed'], 300);
        }
    }

    private function render(): array
    {
        $upload = Upload::where('user_id', $this->owner)->findOrFail($this->uploadId);
        $path = self::source($upload);
        $binary = config('wff_preview.renderer');
        if (! $path || ! $binary || ! is_file($binary) || ! str_starts_with($binary, '/')) {
            return ['status' => 'failed'];
        }

        $job = storage_path('app/private/wff-'.bin2hex(random_bytes(16)));
        if (! mkdir($job, 0700, true)) {
            return ['status' => 'failed'];
        }
        $input = $job.'/source.apk';
        // Landlock grants write access to this directory only. Keep the APK outside it.
        $outDir = $job.'/out';
        $output = $outDir.'/icon.webp';
        try {
            if (! mkdir($outDir, 0700)) {
                return ['status' => 'failed'];
            }
            if (! copy($path, $input) || ! hash_equals($this->sha, hash_file('sha256', $input))) {
                return ['status' => 'invalid'];
            }
            $process = new Process(['/usr/bin/env', '-i', 'PATH=/usr/bin:/bin', 'WFF_REQUIRE_SANDBOX=1',
                '/usr/bin/python3', '-I', '-B', $binary, '--input', $input, '--output', $output], $job);
            $exit = $process->setTimeout(81)->run();
            $meta = json_decode($process->getOutput(), true);
            if (($meta['version'] ?? null) !== config('wff_preview.version')) {
                return ['status' => 'failed'];
            }
            if ($exit !== 0 || empty($meta['ok'])) {
                return ['status' => [2 => 'invalid', 3 => 'unsupported', 4 => 'limit'][$exit] ?? 'failed'];
            }
            if (($meta['status'] ?? '') !== 'ready' || ! is_file($output) || is_link($output) || filesize($output) > 1048576
                || ! hash_equals($this->sha, $meta['sha256']) || ! hash_equals($this->sha, hash_file('sha256', $path))
                || ! hash_equals($meta['output_sha256'], hash_file('sha256', $output))) {
                return ['status' => 'invalid'];
            }
            $name = AnimatedIcon::store(new UploadedFile($output, 'icon.webp', 'image/webp', null, true), $this->owner);

            return ['status' => 'ready', 'name' => $name];
        } finally {
            foreach ([$input, $output] as $file) {
                if (is_file($file) || is_link($file)) {
                    unlink($file);
                }
            }
            if (is_dir($outDir)) {
                rmdir($outDir);
            }
            rmdir($job);
        }
    }
}
