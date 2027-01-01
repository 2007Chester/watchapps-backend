<?php

namespace App\Console\Commands;

use App\Services\MaxBotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * Проверяет MAX sales-бот и досылает пропущенные уведомления о продажах.
 */
class HealMaxBots extends Command
{
    protected $signature = 'watchapps:heal-max
                            {--dry-run : Только проверить, ничего не менять}
                            {--skip-resend : Не досылать пропущенные продажи}';

    protected $description = 'Проверить MAX sales-бот, webhook и дослать уведомления о продажах';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $token = (string) (config('services.max.sales_bot_token') ?? '');

        if ($token === '') {
            $this->warn('Пропуск MAX sales: нет токена (MAX_SALES_BOT_TOKEN).');

            return self::SUCCESS;
        }

        $service = new MaxBotService('', 'sales');
        $appUrl = rtrim((string) (config('app.url') ?: 'https://watchapps.ru'), '/');
        $webhook = (string) (config('services.max.sales_webhook_url') ?: $appUrl.'/api/max/sales-webhook');

        $this->info('MAX sales: токен настроен.');

        if ($dryRun) {
            return self::SUCCESS;
        }

        try {
            if ($service->ensureWebhook($webhook, [
                'message_created',
                'bot_started',
                'bot_stopped',
                'bot_removed',
                'message_callback',
            ])) {
                $this->info("MAX sales: вебхук {$webhook} (включая message_callback)");
            } else {
                $this->warn('MAX sales: не удалось обновить вебхук через API (настройте вручную в dev.max.ru).');
            }
        } catch (\Throwable $e) {
            $this->error('MAX sales: ошибка вебхука: '.$e->getMessage());
            Log::error('MAX heal: webhook failed', ['error' => $e->getMessage()]);
        }

        if (! $this->option('skip-resend')) {
            $this->info('Досылаю пропущенные уведомления о продажах в MAX...');
            Artisan::call('watchapps:resend-sale-max');
            $this->output->write(Artisan::output());
        }

        return self::SUCCESS;
    }
}
