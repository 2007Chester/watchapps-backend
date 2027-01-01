<?php

namespace App\Http\Controllers;

use App\Models\MaxChat;
use App\Services\MaxBotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MaxWebhookController extends Controller
{
    public function __construct(private MaxBotService $botService)
    {
    }

    public function handle(Request $request)
    {
        $payload = $request->all();

        if (!$this->botService->isEnabled()) {
            return response()->json(['ok' => true]);
        }

        try {
            // Согласно документации MAX API, обновления приходят в формате Update
            // Структура может быть разной в зависимости от типа события
            $update = $payload['update'] ?? $payload;
            
            // Обработка сообщений
            if (isset($update['message'])) {
                $this->handleMessage($update['message']);
            }
            
            // Обработка событий добавления/удаления бота из чата
            if (isset($update['chatMember'])) {
                $this->handleChatMemberUpdate($update['chatMember']);
            }
            
            // Обработка callback запросов (кнопки)
            if (isset($update['callbackQuery'])) {
                $this->handleCallbackQuery($update['callbackQuery']);
            }
            
            // Регистрация чата при любом событии, если есть информация о чате
            if (isset($update['chat'])) {
                $this->botService->registerChat(['chat' => $update['chat']]);
            }
        } catch (\Throwable $e) {
            Log::error('MAX webhook error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'payload' => $payload,
            ]);
        }

        return response()->json(['ok' => true]);
    }

    private function handleMessage(array $message): void
    {
        // Регистрируем чат при получении сообщения
        if (isset($message['chat'])) {
            $chatPayload = [
                'chat' => $message['chat'],
                'from' => $message['from'] ?? $message['user'] ?? null,
            ];
            $this->botService->registerChat($chatPayload);
        }
        
        // Обработка команд (если нужны в будущем)
        // Пока бот только отправляет сообщения, не обрабатывает команды
    }

    private function handleChatMemberUpdate(array $update): void
    {
        // Обработка событий добавления/удаления бота из чата
        $chatId = $update['chat']['id'] ?? $update['chatId'] ?? null;
        if (!$chatId) {
            return;
        }

        $newStatus = $update['status'] ?? $update['newStatus'] ?? null;
        
        // Если бот добавлен в чат
        if (in_array($newStatus, ['member', 'administrator', 'added'])) {
            $this->botService->registerChat([
                'chat' => $update['chat'] ?? ['id' => $chatId],
            ]);
        }
        
        // Если бот удален из чата
        if (in_array($newStatus, ['kicked', 'left', 'removed'])) {
            $this->botService->deactivateChat((string) $chatId);
        }
    }

    private function handleCallbackQuery(array $callback): void
    {
        // Обработка callback запросов от кнопок (если будут добавлены в будущем)
        // Пока не используется
    }
}
