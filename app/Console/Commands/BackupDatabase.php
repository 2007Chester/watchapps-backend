<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

class BackupDatabase extends Command
{
    protected $signature = 'watchapps:backup-database
                            {--retention-days= : Сколько дней хранить копии (по умолчанию из config)}';

    protected $description = 'Создать сжатую резервную копию MySQL и удалить устаревшие архивы';

    public function handle(): int
    {
        $connection = (string) config('database.default');
        if ($connection !== 'mysql') {
            $this->error("Резервное копирование поддерживается только для MySQL (текущее: {$connection}).");

            return self::FAILURE;
        }

        $host = (string) config('database.connections.mysql.host', '127.0.0.1');
        $port = (int) config('database.connections.mysql.port', 3306);
        $database = (string) config('database.connections.mysql.database');
        $username = (string) config('database.connections.mysql.username');
        $password = (string) config('database.connections.mysql.password');

        if ($database === '' || $username === '') {
            $this->error('Не заданы параметры подключения к MySQL.');

            return self::FAILURE;
        }

        $backupDir = (string) config('backup.directory', '/var/backups/watchapps/db');
        $retentionDays = (int) ($this->option('retention-days') ?: config('backup.retention_days', 14));
        if ($retentionDays < 1) {
            $this->error('retention-days должен быть не меньше 1.');

            return self::FAILURE;
        }

        if (! File::isDirectory($backupDir)) {
            File::makeDirectory($backupDir, 0750, true);
        }

        $date = now(config('app.timezone'))->format('Y-m-d');
        $dest = rtrim($backupDir, '/')."/watchapps-{$date}.sql.gz";

        if (is_file($dest)) {
            $this->info("Копия за сегодня уже есть: {$dest}");
            $deleted = $this->purgeOldBackups($backupDir, $retentionDays);
            if ($deleted > 0) {
                $this->info("Удалено устаревших копий: {$deleted}");
            }

            return self::SUCCESS;
        }

        $this->info("Создание резервной копии {$database} → {$dest}");

        $dumpCommand = sprintf(
            'mysqldump -h %s -P %d -u %s --single-transaction --quick --routines --triggers %s 2>&1 | gzip -9 > %s',
            escapeshellarg($host),
            $port,
            escapeshellarg($username),
            escapeshellarg($database),
            escapeshellarg($dest)
        );

        $result = Process::timeout(3600)
            ->env(['MYSQL_PWD' => $password])
            ->run(['bash', '-c', $dumpCommand]);

        if (! $result->successful() || ! is_file($dest) || filesize($dest) < 1024) {
            if (is_file($dest)) {
                @unlink($dest);
            }

            $this->error('Не удалось создать резервную копию.');
            $output = trim($result->errorOutput()."\n".$result->output());
            if ($output !== '') {
                $this->line($output);
            }

            return self::FAILURE;
        }

        $sizeMb = round(filesize($dest) / 1024 / 1024, 2);
        $this->info("Сохранено: {$dest} ({$sizeMb} МБ)");

        $deleted = $this->purgeOldBackups($backupDir, $retentionDays);
        if ($deleted > 0) {
            $this->info("Удалено устаревших копий: {$deleted}");
        }

        return self::SUCCESS;
    }

    private function purgeOldBackups(string $backupDir, int $retentionDays): int
    {
        $cutoff = now(config('app.timezone'))->subDays($retentionDays)->startOfDay();
        $deleted = 0;

        foreach (glob(rtrim($backupDir, '/').'/watchapps-*.sql.gz') ?: [] as $path) {
            $basename = basename($path);
            if (! preg_match('/^watchapps-(\d{4}-\d{2}-\d{2})\.sql\.gz$/', $basename, $matches)) {
                continue;
            }

            try {
                $fileDate = Carbon::createFromFormat('Y-m-d', $matches[1], config('app.timezone'))->startOfDay();
            } catch (\Throwable) {
                continue;
            }

            if ($fileDate->lt($cutoff)) {
                @unlink($path);
                $deleted++;
                $this->line("Удалён старый архив: {$basename}");
            }
        }

        return $deleted;
    }
}
