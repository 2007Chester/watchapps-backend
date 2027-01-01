<?php

namespace App\Console\Commands;

use App\Services\RestoreStubService;
use Illuminate\Console\Command;

class ReassignWatchfaceDeveloper extends Command
{
    protected $signature = 'watchapps:reassign-watchface-developer
                            {watchfaceId : ID циферблата}
                            {developerId : ID разработчика или "unknown" для служебного аккаунта}
                            {--apply : Записать изменения в БД (по умолчанию dry-run)}';

    protected $description = 'Переназначить developer_id у циферблата и его продаж';

    public function handle(RestoreStubService $restoreStubService): int
    {
        $watchfaceId = (int) $this->argument('watchfaceId');
        $developerArg = (string) $this->argument('developerId');
        $apply = (bool) $this->option('apply');

        if ($watchfaceId <= 0) {
            $this->error('Некорректный watchfaceId');

            return self::FAILURE;
        }

        $developerId = null;
        if ($developerArg === 'unknown') {
            if ($apply) {
                $developerId = $restoreStubService->ensureUnknownDeveloper();
            } else {
                $email = (string) config('restore.unknown_developer_email');
                $this->line("Будет: watchface #{$watchfaceId} → служебный разработчик ({$email})");

                return self::SUCCESS;
            }
        } else {
            $developerId = (int) $developerArg;
        }

        if ($developerId <= 0) {
            $this->error('Некорректный developerId');

            return self::FAILURE;
        }

        if (! $apply) {
            $this->warn('Dry-run. Добавьте --apply для записи в БД.');
            $this->line("Будет: watchface #{$watchfaceId} → developer #{$developerId}");

            return self::SUCCESS;
        }

        $result = $restoreStubService->reassignWatchfaceDeveloper($watchfaceId, $developerId);

        $this->info(sprintf(
            'Циферблат #%d: developer #%s → #%d, обновлено продаж: %d',
            $result['watchface_id'],
            $result['old_developer_id'] ?? '—',
            $result['new_developer_id'],
            $result['sales_updated'],
        ));

        return self::SUCCESS;
    }
}
