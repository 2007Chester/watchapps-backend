<?php

namespace App\Console\Commands;

use App\Services\InAppNotificationService;
use Illuminate\Console\Command;

class PruneUserNotifications extends Command
{
    protected $signature = 'watchapps:prune-user-notifications';

    protected $description = 'Очистить in-app уведомления: непрочитанные >30д, прочитанные >7д после чтения, сверх лимита 100/пользователь';

    public function handle(InAppNotificationService $service): int
    {
        $deleted = $service->pruneExpired();
        $this->info("Удалено уведомлений: {$deleted}");

        return self::SUCCESS;
    }
}
