<?php

namespace App\Mcp;

use App\Http\Controllers\UploadController;
use App\Http\Controllers\WatchfaceController;
use App\Models\Watchface;
use App\Services\AnimatedIcon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class UploadJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public bool $failOnTimeout = true;

    public function __construct(private array $grant, private array $args, private string $key) {}

    public static function checkSlot(Watchface $w, array $args): void
    {
        $kind = $args['kind'];
        Problem::check(count($args['files']) <= Tools::LIMITS[$kind], 'Too many files for this slot.');
        if ($kind === 'apk') {
            Problem::check(preg_match('/^[a-zA-Z]\w*(?:\.[a-zA-Z]\w*)+$/D', $args['package_name'] ?? '') === 1, 'Expected package_name required.');
            Problem::check(! $w->package_name && ! $w->files()->whereIn('type', ['apk', 'wff'])->exists(), 'Use the console to replace a build.');
        } elseif ($kind === 'animated_icon') {
            Problem::check(! $w->animated_icon, 'Animated icon already present.');
        } else {
            Problem::check(! $w->files()->where('type', $kind)->exists(), 'Slot already populated. No files replaced.');
        }
        foreach ($args['files'] as $file) {
            Problem::check(trim($file['file_id']) !== '', 'Missing file ID.');
            Attachment::host($file['download_url']);
        }
    }

    private function status(string $state, ?string $error = null): void
    {
        Cache::put($this->key, array_filter(['id' => $this->args['id'], 'kind' => $this->args['kind'], 'state' => $state, 'error' => $error]), 86400);
    }

    private function owner()
    {
        return OAuth::owner($this->grant) ?? throw new Problem('Access expired or revoked.');
    }

    public function handle(Attachment $attachment): void
    {
        if ((Cache::get($this->key)['state'] ?? null) !== 'queued') {
            return;
        }
        $a = $this->args;
        $kind = $a['kind'];
        $paths = [];
        $deadline = time() + 35;
        try {
            $this->status('processing');
            $catalog = new Catalog($this->owner());
            self::checkSlot($catalog->draft($a['id']), $a);
            $limit = match ($kind) {
                'apk' => 64,'animated_icon' => 1,'watch_screenshot','aod_screenshot' => 2,default => 5
            };
            $files = [];
            foreach ($a['files'] as $file) {
                Problem::check(time() < $deadline, 'Download time exceeded.');
                $path = tempnam(sys_get_temp_dir(), 'wa-mcp-');
                $paths[] = $path;
                $attachment->download($file['download_url'], $path, $limit * 1024 * 1024, max(1, $deadline - time()));
                $files[] = $attachment->verify($path, $kind, $a['package_name'] ?? null);
            }
            $entries = [];
            $animated = null;
            foreach ($files as $index => $file) {
                $user = $this->owner();
                if ($kind === 'animated_icon') {
                    $animated = AnimatedIcon::store($file, $user->id);

                    continue;
                }
                $res = app(UploadController::class)->store(Catalog::request($user, ['type' => $kind], ['file' => $file]));
                Problem::check($res->isSuccessful(), 'Upload rejected by Watch Apps.');
                $entries[] = ['type' => $kind, 'sort_order' => $index, 'upload_id' => $res->getData(true)['id'],
                    'locale' => in_array($kind, ['screenshot', 'push_notification'], true) ? 'ru' : null];
            }
            DB::transaction(function () use ($a, $entries, $animated) {
                $user = $this->owner();
                $w = (new Catalog($user))->draft($a['id'], true);
                self::checkSlot($w, $a);
                if ($animated) {
                    $w->update(['animated_icon' => $animated]);

                    return;
                }
                $res = app(WatchfaceController::class)->attachFiles(Catalog::request($user, ['files' => $entries]), $w->id);
                Problem::check($res->isSuccessful(), 'Watch Apps rejected the attachment.');
                if ($a['kind'] === 'apk') {
                    Problem::check($w->fresh()->package_name === $a['package_name'], 'Could not confirm package on the draft.');
                }
            });
            $this->status('attached');
        } catch (Problem $e) {
            $this->status('failed', $e->getMessage());
        } catch (Throwable $e) {
            $this->failed($e);
        } finally {
            foreach ($paths as $path) {
                if ($path && is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    public function failed(?Throwable $e): void
    {
        logger()->warning('MCP upload failed', ['kind' => $this->args['kind'], 'exception' => $e ? get_class($e) : null, 'line' => $e?->getLine()]);
        $this->status('failed', 'Check the draft and file requirements before retrying.');
    }
}
