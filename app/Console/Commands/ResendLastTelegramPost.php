<?php

namespace App\Console\Commands;

use App\Services\NotificationService;
use Illuminate\Console\Command;

class ResendLastTelegramPost extends Command
{
    protected $signature = 'telegram:resend-last';

    protected $description = 'Переотправить в Telegram пост о последнем опубликованном циферблате (с кнопками)';

    public function handle(NotificationService $notificationService): int
    {
        $this->info('Поиск последнего опубликованного циферблата...');

        $sent = $notificationService->resendLastWatchfaceToTelegram();

        if ($sent) {
            $this->info('Пост переотправлен в Telegram.');

            return Command::SUCCESS;
        }

        $this->warn('Не найден опубликованный циферблат или бот отключён.');

        return Command::FAILURE;
    }
}
