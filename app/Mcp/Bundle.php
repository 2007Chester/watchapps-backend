<?php

namespace App\Mcp;

use App\Models\Watchface;
use ZipArchive;

/** Files from ChatGPT are untrusted. Never extract archive paths to the filesystem. */
final class Bundle
{
    private array $temporary = [];

    public function __construct(private Attachment $attachment) {}

    public static function counts(Watchface $w): array
    {
        // A WFF-provided screenshot at index -1 is not one of the developer's promo images.
        $counts = $w->files->reject(fn ($f) => $f->type === 'screenshot' && $f->sort_order < 0)
            ->countBy('type')->all();
        if ($w->animated_icon) {
            $counts['animated_icon'] = 1;
        }

        return $counts;
    }

    private static function role(string $role): string
    {
        return $role === 'promo' ? 'screenshot' : $role;
    }

    private static function validateCounts(array $roles): void
    {
        $counts = array_count_values($roles);
        foreach (Tools::LIMITS as $kind => $max) {
            $min = match ($kind) {
                'apk','icon','watch_screenshot' => 1,'screenshot' => 2,default => 0
            };
            $count = $counts[$kind] ?? 0;
            Problem::check($count >= $min && $count <= $max, "$kind requires {$min}–{$max} file(s), got $count.");
        }
    }

    public static function validateRequest(array $a): void
    {
        foreach ($a['files'] as $file) {
            Problem::check(trim($file['file_id']) !== '', 'Missing file ID.');
            Attachment::host($file['download_url']);
        }
        if (isset($a['roles'])) {
            Problem::check(count($a['roles']) === count($a['files']), 'Each file needs one matching role.');
            self::validateCounts(array_map(self::role(...), $a['roles']));
        } else {
            Problem::check(count($a['files']) === 1, 'Send one ZIP or specify roles for individual files.');
        }
    }

    private static function limit(string $kind): int
    {
        return 1024 * 1024 * match ($kind) {
            'archive' => 144,'apk' => 64,'animated_icon' => 1,'watch_screenshot','aod_screenshot' => 2,default => 5,
        };
    }

    private function temp(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'wa-mcp-');
        Problem::check($path !== false, 'No space for temporary files.');

        return $this->temporary[] = $path;
    }

    public function cleanup(): void
    {
        foreach ($this->temporary as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function prepare(array $args): array
    {
        $full = $args['kind'] === 'bundle';
        $deadline = time() + 35;
        $groups = [];
        foreach ($args['files'] as $index => $file) {
            $kind = $full ? self::role($args['roles'][$index] ?? 'archive') : $args['kind'];
            Problem::check(time() < $deadline, 'Download time exceeded. Try a single ZIP.');
            $path = $this->temp();
            $this->attachment->download($file['download_url'], $path, self::limit($kind), max(1, $deadline - time()));
            if ($kind === 'archive') {
                $groups = $this->unpack($path);
            } else {
                $groups[$kind][] = $path;
            }
        }

        $verified = [];
        foreach ($groups as $kind => $items) {
            foreach ($items as $index => $path) {
                try {
                    $verified[$kind][] = $this->attachment->verify($path, $kind, $args['package_name'] ?? null);
                } catch (Problem $e) {
                    throw new Problem($kind.' #'.($index + 1).': '.$e->getMessage());
                }
            }
        }

        return $verified;
    }

    private static function identify(string $name): string
    {
        $path = strtolower($name);

        return match (true) {
            (bool) preg_match('~^[^/]+\.apk$~D', $path) => 'apk',
            (bool) preg_match('~^icon\.(png|jpe?g|webp)$~D', $path) => 'icon',
            in_array($path, ['animated-icon.webp', 'animated_icon.webp'], true) => 'animated_icon',
            (bool) preg_match('~^push\.(png|jpe?g|webp)$~D', $path) => 'push_notification',
            (bool) preg_match('~^(gallery|promo|screenshots)/[^/]+\.(png|jpe?g)$~D', $path) => 'screenshot',
            (bool) preg_match('~^watch/[^/]+\.(png|jpe?g)$~D', $path) => 'watch_screenshot',
            (bool) preg_match('~^aod/[^/]+\.(png|jpe?g)$~D', $path) => 'aod_screenshot',
            default => throw new Problem('Unexpected ZIP file. Use only APK, icon.png, animated-icon.webp, push.png, gallery/, watch/, aod/.'),
        };
    }

    private function unpack(string $path): array
    {
        $zip = new ZipArchive;
        Problem::check($zip->open($path) === true, 'Cannot read ZIP.');
        try {
            Problem::check($zip->numFiles <= 80, 'Too many ZIP entries.');
            $entries = [];
            $size = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'];
                Problem::check(strlen($name) <= 300 && ! preg_match('~(^/|\\\\|(?:^|/)\.\.?(?:/|$)|[\x00-\x1f])~', $name), 'Unsafe ZIP path.');
                if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || basename($name) === '.DS_Store' || str_starts_with(basename($name), '._')) {
                    continue;
                }
                $zip->getExternalAttributesIndex($i, $system, $attr);
                Problem::check((($attr >> 16) & 0170000) !== 0120000 && empty($stat['encryption_method']), 'Links and encrypted files are unsupported.');
                $size += $stat['size'];
                Problem::check($size <= self::limit('archive') && ! isset($entries[strtolower($name)]), 'Duplicate ZIP name or excessive size.');
                $entries[strtolower($name)] = [$i, $stat];
            }
            $roots = array_unique(array_map(fn ($name) => explode('/', $name, 2)[0], array_keys($entries)));
            $wrapper = count($roots) === 1 && str_contains((string) array_key_first($entries), '/');
            ksort($entries, SORT_NATURAL | SORT_FLAG_CASE);
            $plan = [];
            foreach ($entries as $name => [$i,$stat]) {
                $kind = self::identify($wrapper ? explode('/', $name, 2)[1] : $name);
                Problem::check($stat['size'] > 0 && $stat['size'] <= self::limit($kind), "Invalid $kind file size.");
                $plan[] = [$kind, $i, $stat];
            }
            self::validateCounts(array_column($plan, 0));
            $groups = [];
            foreach ($plan as [$kind,$i,$stat]) {
                $target = $this->temp();
                $in = $zip->getStreamIndex($i);
                Problem::check(is_resource($in), 'Cannot read ZIP entry.');
                $out = fopen($target, 'wb');
                try {
                    $written = stream_copy_to_stream($in, $out, $stat['size'] + 1);
                } finally {
                    fclose($in);
                    fclose($out);
                }
                Problem::check($written === $stat['size'] && hash_file('crc32b', $target) === sprintf('%08x', $stat['crc']), 'Corrupt ZIP entry.');
                $groups[$kind][] = $target;
            }

            return $groups;
        } finally {
            $zip->close();
        }
    }
}
