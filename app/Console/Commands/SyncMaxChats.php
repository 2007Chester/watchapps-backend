<?php

namespace App\Console\Commands;

use App\Services\MaxBotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncMaxChats extends Command
{
    protected $signature = 'max:sync-chats';
    protected $description = 'Синхронизировать список чатов из MAX API с базой данных';

    public function handle(): int
    {
        $botToken = config('services.max.bot_token');
        if (!$botToken) {
            $this->error('MAX_BOT_TOKEN не настроен в .env');
            return self::FAILURE;
        }

        $this->info('Синхронизация чатов из MAX API...');

        try {
            $botService = new MaxBotService($botToken, 'broadcast');
            
            if (!$botService->isEnabled()) {
                $this->error('MAX бот не включен');
                return self::FAILURE;
            }

            $this->info('Получение списка чатов из MAX API...');
            $chats = $botService->getChats();
            
            $this->info('Найдено чатов в MAX API: ' . count($chats));
            
            if (empty($chats)) {
                $this->warn('Не найдено чатов в MAX API. Убедитесь, что бот добавлен в группы или каналы.');
                return self::SUCCESS;
            }

            $this->info('Синхронизация чатов...');
            $botService->syncChats();

            $this->info('✅ Синхронизация завершена!');
            
            // Показываем список синхронизированных чатов
            $syncedChats = \App\Models\MaxChat::where('bot_type', 'broadcast')
                ->where('is_active', true)
                ->get();
            
            if ($syncedChats->isEmpty()) {
                $this->warn('Нет активных чатов после синхронизации.');
            } else {
                $this->info('Активных чатов: ' . $syncedChats->count());
                foreach ($syncedChats as $chat) {
                    $this->line("  - {$chat->title} (ID: {$chat->chat_id}, Тип: {$chat->type})");
                }
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Ошибка синхронизации: ' . $e->getMessage());
            Log::error('Failed to sync MAX chats', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return self::FAILURE;
        }
    }
}
