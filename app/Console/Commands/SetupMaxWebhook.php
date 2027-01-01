<?php

namespace App\Console\Commands;

use App\Services\MaxBotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SetupMaxWebhook extends Command
{
    protected $signature = 'max:setup-webhook {url?}';
    protected $description = 'Настроить webhook для MAX бота';

    public function handle(): int
    {
        $botToken = config('services.max.bot_token');
        if (!$botToken) {
            $this->error('MAX_BOT_TOKEN не настроен в .env');
            return self::FAILURE;
        }

        // Определяем URL webhook
        $webhookUrl = $this->argument('url');
        if (!$webhookUrl) {
            $appUrl = config('app.url', 'https://watchapps.ru');
            $webhookUrl = rtrim($appUrl, '/') . '/api/max/webhook';
        }

        $this->info("Настройка webhook для MAX бота...");
        $this->info("Webhook URL: {$webhookUrl}");
        $this->info("Токен бота: " . substr($botToken, 0, 10) . "...");

        // Согласно документации MAX API: https://dev.max.ru/docs-api
        // API находится на platform-api.max.ru (без /v1)
        // Токен передается как Authorization: <token> (без Bearer)
        $baseUrl = 'https://platform-api.max.ru';
        
        $this->line("\nПопытка настройки через API...");
        
        try {
            // Согласно документации: POST /subscriptions
            $endpoint = "{$baseUrl}/subscriptions";
            
            // Пробуем разные варианты payload
            $payloads = [
                ['url' => $webhookUrl],
                ['url' => $webhookUrl, 'updateTypes' => ['message', 'chatMember']],
            ];
            
            $success = false;
            
            foreach ($payloads as $payload) {
                $this->line("Пробую: {$endpoint} с payload: " . json_encode($payload));
                
                try {
                    // Согласно документации: Authorization: <token> (без Bearer)
                    $response = Http::timeout(10)
                        ->withHeaders([
                            'Authorization' => $botToken, // Без "Bearer"
                            'Content-Type' => 'application/json',
                        ])
                        ->post($endpoint, $payload);
                    
                    if ($response->successful()) {
                        $this->info("✅ Webhook успешно настроен через API!");
                        $this->info('Ответ от MAX API:');
                        $this->line(json_encode($response->json(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                        $success = true;
                        break;
                    } else {
                        $error = $response->json();
                        $this->warn("Статус: {$response->status()}, Ответ: " . json_encode($error, JSON_UNESCAPED_UNICODE));
                        
                        // Если 401, возможно токен неверный
                        if ($response->status() === 401) {
                            $this->error("Ошибка авторизации. Проверьте правильность токена в .env");
                        }
                    }
                } catch (\Throwable $e) {
                    $this->warn("Ошибка: " . $e->getMessage());
                    continue;
                }
            }
            
            if ($success) {
                return self::SUCCESS;
            }
            
            // Если API не сработал, выводим инструкции для ручной настройки
            $this->warn("\n⚠️  Автоматическая настройка через API не удалась.");
            $this->info("\n📋 Инструкция для ручной настройки webhook:");
            $this->line("1. Зайдите на https://dev.max.ru");
            $this->line("2. Перейдите в раздел управления ботом");
            $this->line("3. Найдите раздел 'Webhook' или 'Подписки'");
            $this->line("4. Укажите следующий URL:");
            $this->newLine();
            $this->line("   " . $webhookUrl);
            $this->newLine();
            $this->line("5. Сохраните настройки");
            $this->newLine();
            $this->info("После настройки webhook бот будет получать обновления автоматически.");
            $this->info("Проверить работу webhook можно, добавив бота в группу или канал.");
            
            return self::SUCCESS; // Возвращаем SUCCESS, так как инструкции предоставлены
        } catch (\Throwable $e) {
            $this->error('❌ Исключение при настройке webhook:');
            $this->error($e->getMessage());
            
            Log::error('Exception while setting up MAX webhook', [
                'url' => $webhookUrl,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            
            $this->info("\n📋 Используйте инструкции выше для ручной настройки webhook.");
            
            return self::SUCCESS; // Возвращаем SUCCESS, так как инструкции предоставлены
        }
    }
}
