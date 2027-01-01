<?php

namespace App\Console\Commands;

use App\Services\TelegramBotService;
use App\Services\TelegramSalesUpdateService;
use Illuminate\Console\Command;

/**
 * Polling апдейтов sales-бота (когда Telegram не может достучаться до webhook).
 */
class PollTelegramSalesUpdates extends Command
{
    protected $signature = 'watchapps:poll-telegram-sales
                            {--once : Один проход без ожидания}';

    protected $description = 'Получить апдейты sales Telegram-бота через getUpdates (прокси)';

    public function handle(TelegramSalesUpdateService $poller, TelegramBotService $bot): int
    {
        if (! config('services.telegram.sales_use_polling', true)) {
            $this->info('Polling отключён (TELEGRAM_SALES_USE_POLLING=false).');

            return self::SUCCESS;
        }

        if (! $bot->isEnabled()) {
            $this->warn('Sales-бот выключен.');

            return self::SUCCESS;
        }

        $poller->ensurePollingMode();
        $n = $poller->pollOnce(50, 0);
        if ($n > 0) {
            $this->info("Обработано апдейтов: {$n}");
        }

        return self::SUCCESS;
    }
}
