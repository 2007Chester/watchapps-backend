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
use Illuminate\Validation\ValidationException;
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
        } elseif (Tools::LIMITS[$kind] > 1) {
            $count = Bundle::counts($w)[$kind] ?? 0;
            Problem::check($count + count($args['files']) <= Tools::LIMITS[$kind], 'Gallery limit exceeded.');
        } else {
            Problem::check(! $w->files()->where('type', $kind)->exists(), 'Slot already populated. No files replaced.');
        }
        foreach ($args['files'] as $file) {
            Problem::check(trim($file['file_id']) !== '', 'Missing file ID.');
            Attachment::host($file['download_url']);
        }
    }

    private function status(string $state, ?string $error = null, array $result = []): void
    {
        Cache::put($this->key, $result + array_filter(['id' => $this->args['id'] ?? null, 'kind' => $this->args['kind'], 'state' => $state, 'error' => $error]), 86400);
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
        $import = $a['kind'] === 'bundle';
        $bundle = new Bundle($attachment);
        $lock = null;
        try {
            $this->status('processing');
            $catalog = new Catalog($this->owner());
            if ($import) {
                $lock = Cache::lock('mcp:package:'.$this->grant['uid'].':'.hash('sha256', $a['package_name']), 100);
                Problem::check($lock->get(), 'Another import is processing this package.');
                $catalog->checkPackage($a['package_name']);
            } else {
                self::checkSlot($catalog->draft($a['id']), $a);
            }
            $files = $bundle->prepare($a);
            $entries = [];
            $animated = null;
            foreach ($files as $kind => $group) {
                foreach ($group as $index => $file) {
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
            }

            $id = DB::transaction(function () use ($a, $entries, $animated, $import) {
                $user = $this->owner();
                $catalog = new Catalog($user);
                if ($import) {
                    $catalog->checkPackage($a['package_name']);
                    $w = $catalog->create($a);
                } else {
                    $w = $catalog->draft($a['id'], true);
                    self::checkSlot($w, $a);
                }
                if ($animated) {
                    $w->update(['animated_icon' => $animated]);
                }
                if ($entries) {
                    $offsets = ['icon' => 0, 'screenshot' => 0, 'push_notification' => 100, 'watch_screenshot' => 200, 'aod_screenshot' => 300, 'apk' => 999];
                    foreach ($w->files as $file) {
                        if (isset($offsets[$file->type])) {
                            $offsets[$file->type] = max($offsets[$file->type], $file->sort_order + 1);
                        }
                    }
                    foreach ($entries as $i => $entry) {
                        $entries[$i]['sort_order'] += $offsets[$entry['type']];
                    }
                    $res = app(WatchfaceController::class)->attachFiles(Catalog::request($user, ['files' => $entries]), $w->id);
                    Problem::check($res->isSuccessful(), 'Watch Apps rejected the attachment.');
                }
                if ($import || $a['kind'] === 'apk') {
                    Problem::check($w->fresh()->package_name === $a['package_name'], 'Could not confirm package on the draft.');
                }

                return $w->id;
            });
            $catalog = new Catalog($this->owner());
            $card = $catalog->detail($catalog->face($id));
            $this->status('attached', null, array_intersect_key($card, array_flip(['id', 'url', 'files', 'missing_required', 'missing_optional', 'wff_validated', 'package_name', 'version'])));
        } catch (Problem $e) {
            $this->status('failed', $e->getMessage());
        } catch (ValidationException $e) {
            $this->status('failed', $e->validator->errors()->first());
        } catch (Throwable $e) {
            $this->failed($e);
        } finally {
            $bundle->cleanup();
            $lock?->release();
        }
    }

    public function failed(?Throwable $e): void
    {
        logger()->warning('MCP upload failed', ['kind' => $this->args['kind'], 'exception' => $e ? get_class($e) : null, 'line' => $e?->getLine()]);
        $this->status('failed', 'Check the draft and file requirements before retrying.');
    }
}
