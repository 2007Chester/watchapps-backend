<?php

namespace App\Console\Commands;

use App\Services\BroadcastIcon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Удаляет загрузки, на которые больше нет ссылок из рабочих таблиц
 * (старые нормализации, брошенные аплоады, файлы на диске без записи в БД).
 */
class PruneOrphanUploads extends Command
{
    protected $signature = 'watchapps:prune-orphan-uploads
                            {--days=14 : Удалять только записи/файлы старше N дней}
                            {--dry-run : Только посчитать, ничего не удалять}';

    protected $description = 'Удалить неиспользуемые файлы из storage/app/public/uploads (сироты без FK)';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subDays($days);

        $storedNames = $this->collectStoredUploadFilenames();
        $refs = $this->collectReferencedUploadIds($storedNames);
        $uploadsDir = Storage::disk('public')->path('uploads');

        $unref = DB::table('uploads')
            ->whereNotIn('id', $refs === [] ? [0] : $refs)
            ->where('created_at', '<', $cutoff)
            ->get(['id', 'filename', 'thumbnail_filename', 'small_thumbnail_filename', 'optimized_filename']);

        // Повторная нормализация WFF пишет файл с тем же именем и новой строкой uploads.
        // Старая строка становится сиротой, но файл ещё нужен актуальной записи.
        $survivingNames = $this->collectFilenamesExcept(
            $unref->pluck('id')->map(fn ($id) => (int) $id)->all()
        );

        $deletedFiles = 0;
        $deletedBytes = 0;
        $deletedRows = 0;
        $batchIds = [];

        foreach ($unref as $upload) {
            foreach (['filename', 'thumbnail_filename', 'small_thumbnail_filename', 'optimized_filename'] as $field) {
                $name = $upload->{$field} ?? null;
                if (! $name) {
                    continue;
                }
                if (isset($survivingNames[$name])) {
                    continue;
                }
                $path = $uploadsDir.'/'.$name;
                if (! is_file($path)) {
                    continue;
                }
                $deletedBytes += (int) filesize($path);
                if (! $dryRun) {
                    @unlink($path);
                }
                $deletedFiles++;
            }
            $batchIds[] = (int) $upload->id;
            if (count($batchIds) >= 500) {
                if (! $dryRun) {
                    DB::table('uploads')->whereIn('id', $batchIds)->delete();
                }
                $deletedRows += count($batchIds);
                $batchIds = [];
            }
        }
        if ($batchIds !== []) {
            if (! $dryRun) {
                DB::table('uploads')->whereIn('id', $batchIds)->delete();
            }
            $deletedRows += count($batchIds);
        }

        // Файлы на диске, которых нет ни в одной колонке uploads.*
        $known = $this->collectKnownFilenames() + $storedNames;
        $cutoffTs = $cutoff->getTimestamp();
        $orphanFiles = 0;
        $orphanBytes = 0;
        if (is_dir($uploadsDir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($uploadsDir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (! $file->isFile()) {
                    continue;
                }
                if ($file->getMTime() >= $cutoffTs) {
                    continue;
                }
                $name = $file->getFilename();
                if (isset($known[$name])) {
                    continue;
                }
                $orphanBytes += (int) $file->getSize();
                if (! $dryRun) {
                    @unlink($file->getPathname());
                }
                $orphanFiles++;
            }
        }

        $prefix = $dryRun ? '[dry-run] ' : '';
        $this->info($prefix.'Строк uploads удалено: '.$deletedRows);
        $this->info($prefix.'Файлов по строкам: '.$deletedFiles.' ('.$this->formatGb($deletedBytes).')');
        $this->info($prefix.'Сирот на диске: '.$orphanFiles.' ('.$this->formatGb($orphanBytes).')');
        $this->info($prefix.'Итого ≈ '.$this->formatGb($deletedBytes + $orphanBytes));

        return self::SUCCESS;
    }

    /**
     * @return list<int>
     */
    private function collectReferencedUploadIds(array $storedNames): array
    {
        $refs = [];
        $add = function ($ids) use (&$refs): void {
            foreach ($ids as $id) {
                if ($id) {
                    $refs[(int) $id] = true;
                }
            }
        };

        $pairs = [
            ['watchface_files', 'upload_id'],
            ['watchface_files', 'normalized_upload_id'],
            ['watchface_files', 'normalized_from_upload_id'],
            ['watchface_file_normalizations', 'normalized_upload_id'],
            ['watchface_file_normalizations', 'normalized_from_upload_id'],
            ['showcases', 'upload_id'],
            ['constructor_assets', 'upload_id'],
            ['constructor_works', 'compiled_upload_id'],
            ['developer_offer_documents', 'upload_id'],
            ['users', 'logo_upload_id'],
            ['users', 'contract_upload_id'],
        ];

        foreach ($pairs as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            $add(DB::table($table)->whereNotNull($column)->pluck($column));
        }

        // Баннеры и рассылки хранят картинку URL-ом, без upload_id.
        // Иначе очистка считает загрузку сиротой и стирает файл подборки.
        $add($this->collectUploadIdsByStoredFilenames(array_keys($storedNames)));

        return array_keys($refs);
    }

    /**
     * Имена файлов из URL, которые должны остаться на диске даже без строки uploads.
     *
     * @return array<string, true>
     */
    private function collectStoredUploadFilenames(): array
    {
        $names = [];
        foreach ([
            ['banners', 'image_url'],
            ['in_app_messages', 'image_url'],
            ['broadcast_campaigns', 'image_url'],
            ['constructor_assets', 'file_url'],
            ['constructor_assets', 'preview_url'],
            ['constructor_works', 'preview_url'],
        ] as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            foreach (DB::table($table)->whereNotNull($column)->pluck($column) as $url) {
                $name = $this->filenameFromStoredUrl(is_string($url) ? $url : null);
                if ($name) {
                    $names[$name] = true;
                }
            }
        }

        foreach ([['constructor_assets', 'meta'], ['constructor_works', 'design']] as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            foreach (DB::table($table)->whereNotNull($column)->select('id', $column)->lazyById() as $row) {
                $data = json_decode($row->{$column}, true);
                if (! is_array($data)) {
                    continue;
                }
                array_walk_recursive($data, function ($value) use (&$names) {
                    $name = $this->filenameFromStoredUrl(is_string($value) ? $value : null);
                    if ($name !== null) {
                        $names[$name] = true;
                    }
                });
            }
        }

        return $names;
    }

    /**
     * @return list<int>
     */
    private function collectUploadIdsByStoredFilenames(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $ids = [];
        foreach (['filename', 'thumbnail_filename', 'small_thumbnail_filename', 'optimized_filename'] as $column) {
            if (! Schema::hasColumn('uploads', $column)) {
                continue;
            }
            foreach (array_chunk($names, 500) as $chunk) {
                foreach (DB::table('uploads')->whereIn($column, $chunk)->pluck('id') as $id) {
                    $ids[] = (int) $id;
                }
            }
        }

        return $ids;
    }

    private function filenameFromStoredUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            $path = $url;
        }
        $path = rawurldecode($path);
        if (! str_contains($path, '/uploads/')) {
            return null;
        }
        $name = basename($path);

        return $name !== '' && $name !== '.' && $name !== '/' ? $name : null;
    }

    /**
     * Имена файлов, которые остаются у строк uploads вне списка на удаление.
     *
     * @param  list<int>  $exceptIds
     * @return array<string, true>
     */
    private function collectFilenamesExcept(array $exceptIds): array
    {
        $except = array_flip($exceptIds);
        $names = [];
        $rows = DB::table('uploads')->get([
            'id',
            'filename',
            'thumbnail_filename',
            'small_thumbnail_filename',
            'optimized_filename',
        ]);
        foreach ($rows as $row) {
            if (isset($except[(int) $row->id])) {
                continue;
            }
            foreach (['filename', 'thumbnail_filename', 'small_thumbnail_filename', 'optimized_filename'] as $field) {
                $name = $row->{$field} ?? null;
                if ($name) {
                    $names[$name] = true;
                }
            }
        }

        return $names;
    }

    /**
     * @return array<string, true>
     */
    private function collectKnownFilenames(): array
    {
        $known = [];
        foreach (DB::table('uploads')->pluck('filename') as $name) {
            if ($name) {
                $known[$name] = true;
            }
        }
        foreach (['thumbnail_filename', 'small_thumbnail_filename', 'optimized_filename'] as $col) {
            foreach (DB::table('uploads')->whereNotNull($col)->pluck($col) as $name) {
                if ($name) {
                    $known[$name] = true;
                }
            }
        }

        // Animated previews are isolated from generic uploads and have no Upload row.
        if (Schema::hasColumn('watchfaces', 'animated_icon')) {
            foreach (DB::table('watchfaces')->whereNotNull('animated_icon')->pluck('animated_icon') as $name) {
                $known[$name] = true;
                $known[$name.'.gif'] = true;
                $known[$name.'.mp4'] = true;
                $known[$name.'.watch-v2.gif'] = true;
                $known[$name.'.watch-v2.mp4'] = true;
                $known[$name.BroadcastIcon::SUFFIX.'gif'] = true;
                $known[$name.BroadcastIcon::SUFFIX.'mp4'] = true;
            }
        }

        return $known;
    }

    private function formatGb(int $bytes): string
    {
        return round($bytes / 1024 / 1024 / 1024, 2).'G';
    }
}
