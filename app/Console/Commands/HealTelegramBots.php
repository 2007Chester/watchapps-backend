<?php

namespace App\Console\Commands;

use App\Services\TelegramApiTransport;
use App\Services\TelegramBotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * Проверяет Telegram-ботов и восстанавливает вебхук и доставку уведомлений о продажах.
 */
class HealTelegramBots extends Command
{
    protected $signature = 'watchapps:heal-telegram
                            {--dry-run : Только проверить, ничего не менять}
                            {--skip-resend : Не досылать пропущенные продажи}';

    protected $description = 'Проверить Telegram-ботов и автоматически восстановить вебхук и уведомления о продажах';

    public function handle(TelegramApiTransport $transport): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $salesOk = false;

        foreach ($this->bots() as $bot) {
            if ($bot['token'] === '') {
                $this->warn("Пропуск {$bot['name']}: нет токена.");

                continue;
            }

            $service = new TelegramBotService($bot['token'], $bot['type']);
            $ok = $transport->probe($bot['token']);
            if (! $ok) {
                $this->warn("{$bot['name']}: Bot API недоступен, повторяю прямой запрос.");
                if (! $dryRun) {
                    $transport->forgetWorkingTransport();
                    $ok = $transport->probe($bot['token']);
                }
            }

            if (! $ok) {
                $this->error("{$bot['name']}: Bot API всё ещё недоступен.");
                Log::error('Telegram heal: API still down', ['bot' => $bot['name']]);

                continue;
            }

            $this->info("{$bot['name']}: API отвечает (канал {$transport->workingTransport()}).");
            if ($bot['name'] === 'sales') {
                $salesOk = true;
            }

            if ($dryRun) {
                continue;
            }

            try {
                if ($bot['name'] === 'sales' && config('services.telegram.sales_use_polling', true)) {
                    app(\App\Services\TelegramSalesUpdateService::class)->ensurePollingMode();
                    $this->info("{$bot['name']}: режим polling (getUpdates)");
                } elseif ($service->ensureWebhook($bot['webhook'], $bot['allowed_updates'])) {
                    $this->info("{$bot['name']}: вебхук {$bot['webhook']}");
                }
            } catch (\Throwable $e) {
                $this->error("{$bot['name']}: не удалось обновить вебхук/polling: ".$e->getMessage());
                Log::error('Telegram heal: webhook/polling failed', [
                    'bot' => $bot['name'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (! $dryRun && ! $this->option('skip-resend') && $salesOk) {
            $this->info('Досылаю пропущенные уведомления о продажах...');
            Artisan::call('watchapps:resend-sale-telegram');
            $this->output->write(Artisan::output());
        }

        return $salesOk || $dryRun ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return list<array{name:string,type:string,token:string,webhook:string,allowed_updates:list<string>}>
     */
    private function bots(): array
    {
        $appUrl = rtrim((string) (config('app.url') ?: 'https://watchapps.ru'), '/');

        return [
            [
                'name' => 'sales',
                'type' => 'sales',
                'token' => (string) (config('services.telegram.bot_token') ?? ''),
                'webhook' => (string) (config('services.telegram.sales_webhook_url') ?: $appUrl.'/api/telegram/webhook'),
                'allowed_updates' => ['message', 'callback_query'],
            ],
            [
                'name' => 'broadcast',
                'type' => 'broadcast',
                'token' => (string) (config('services.telegram.broadcast_bot_token') ?? ''),
                'webhook' => (string) (config('services.telegram.broadcast_webhook_url') ?: $appUrl.'/api/telegram/broadcast-webhook'),
                'allowed_updates' => ['message', 'channel_post', 'my_chat_member'],
            ],
        ];
    }
}
