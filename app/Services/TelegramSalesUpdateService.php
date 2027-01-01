<?php

namespace App\Services;

use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Обработка апдейтов sales-бота (webhook или polling).
 */
class TelegramSalesUpdateService
{
    public const OFFSET_CACHE_KEY = 'telegram.sales.poll.offset';

    public function __construct(private TelegramBotService $botService) {}

    /**
     * @param  array<string, mixed>  $update
     */
    public function processUpdate(array $update): void
    {
        // Переиспользуем контроллер без HTTP-обёртки
        $controller = app(TelegramWebhookController::class);
        $request = Request::create('/api/telegram/webhook', 'POST', $update);
        $controller->handle($request);
    }

    /**
     * Получить апдейты через Bot API.
     *
     * @return int Число обработанных апдейтов
     */
    public function pollOnce(int $limit = 50, int $timeout = 0): int
    {
        if (! $this->botService->isEnabled()) {
            return 0;
        }

        $offset = (int) Cache::get(self::OFFSET_CACHE_KEY, 0);
        $payload = [
            'offset' => $offset,
            'limit' => $limit,
            'timeout' => $timeout,
            'allowed_updates' => json_encode(['message', 'callback_query', 'channel_post', 'my_chat_member']),
        ];

        try {
            $response = $this->botService->callApi('getUpdates', $payload);
        } catch (\Throwable $e) {
            Log::warning('Telegram sales poll getUpdates failed', [
                'error' => $e->getMessage(),
            ]);

            return 0;
        }

        $updates = is_array($response['result'] ?? null) ? $response['result'] : [];
        $processed = 0;
        $maxId = $offset - 1;

        foreach ($updates as $update) {
            if (! is_array($update)) {
                continue;
            }
            $updateId = (int) ($update['update_id'] ?? 0);
            if ($updateId > $maxId) {
                $maxId = $updateId;
            }
            try {
                $this->processUpdate($update);
                $processed++;
            } catch (\Throwable $e) {
                Log::error('Telegram sales poll update failed', [
                    'update_id' => $updateId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($maxId >= $offset) {
            Cache::forever(self::OFFSET_CACHE_KEY, $maxId + 1);
        }

        return $processed;
    }

    /**
     * Снять webhook, чтобы getUpdates работал.
     */
    public function ensurePollingMode(): void
    {
        if (! $this->botService->isEnabled()) {
            return;
        }

        try {
            $info = $this->botService->callApi('getWebhookInfo', []);
            $url = (string) ($info['result']['url'] ?? '');
            if ($url !== '') {
                $this->botService->callApi('deleteWebhook', [
                    'drop_pending_updates' => false,
                ]);
                Log::info('Telegram sales: webhook удалён, включён polling', [
                    'previous_url' => $url,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Telegram sales ensurePollingMode failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
