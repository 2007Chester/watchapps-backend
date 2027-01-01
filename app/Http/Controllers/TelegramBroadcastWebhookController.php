<?php

namespace App\Http\Controllers;

use App\Services\TelegramBotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class TelegramBroadcastWebhookController extends Controller
{
    private TelegramBotService $botService;

    public function __construct()
    {
        $this->botService = new TelegramBotService(
            config('services.telegram.broadcast_bot_token', ''),
            'broadcast'
        );
    }

    public function handle(Request $request)
    {
        $payload = $request->all();

        if (!$this->botService->isEnabled()) {
            return response()->json(['ok' => true]);
        }

        try {
            if (isset($payload['message'])) {
                $this->handleMessage($payload['message']);
            } elseif (isset($payload['channel_post'])) {
                $this->handleMessage($payload['channel_post']);
            } elseif (isset($payload['my_chat_member'])) {
                $this->handleChatMemberUpdate($payload['my_chat_member']);
            }
        } catch (\Throwable $e) {
            Log::error('Telegram broadcast webhook error', [
                'error' => $e->getMessage(),
                'payload' => $payload,
            ]);
        }

        return response()->json(['ok' => true]);
    }

    private function handleMessage(array $message): void
    {
        if (!isset($message['chat'])) {
            return;
        }

        $chatPayload = [
            'chat' => $message['chat'],
            'from' => $message['from'] ?? null,
        ];

        $chat = $this->botService->registerChat($chatPayload);
        if (!$chat) {
            return;
        }

        $text = trim($message['text'] ?? '');
        if (!$text) {
            return;
        }

        if (($message['chat']['type'] ?? '') !== 'private') {
            return;
        }

        if (str_starts_with($text, '/stop')) {
            $this->botService->deactivateChat($message['chat']['id']);
            $this->botService->sendDirectMessage(
                $chat,
                "Рассылка отключена. Отправьте /start, чтобы включить снова.",
                null,
                false
            );
            return;
        }

        if (str_starts_with($text, '/start')) {
            $this->botService->sendDirectMessage(
                $chat,
                "Рассылка включена. Добавьте бота в канал или группу, чтобы получать посты о новинках и скидках.",
                null,
                false
            );
            return;
        }
    }

    private function handleChatMemberUpdate(array $update): void
    {
        if (!isset($update['chat']['id'])) {
            return;
        }

        $newStatus = $update['new_chat_member']['status'] ?? null;
        $chatId = $update['chat']['id'];

        if (in_array($newStatus, ['member', 'administrator'])) {
            $this->botService->registerChat(['chat' => $update['chat']]);
        } elseif (in_array($newStatus, ['kicked', 'left'])) {
            $this->botService->deactivateChat($chatId);
        }
    }
}
