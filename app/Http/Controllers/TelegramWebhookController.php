<?php

namespace App\Http\Controllers;

use App\Models\TelegramChat;
use App\Models\User;
use App\Services\TelegramBotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class TelegramWebhookController extends Controller
{
    public function __construct(private TelegramBotService $botService) {}

    public function handle(Request $request)
    {
        $payload = $request->all();

        if (! $this->botService->isEnabled()) {
            return response()->json(['ok' => true]);
        }

        try {
            if (isset($payload['callback_query'])) {
                Log::info('Telegram webhook callback_query', [
                    'data' => $payload['callback_query']['data'] ?? null,
                    'from' => $payload['callback_query']['from']['id'] ?? null,
                ]);
                $this->handleCallbackQuery($payload['callback_query']);
            } elseif (isset($payload['message'])) {
                $this->handleMessage($payload['message']);
            } elseif (isset($payload['channel_post'])) {
                $this->handleMessage($payload['channel_post']);
            } elseif (isset($payload['my_chat_member'])) {
                $this->handleChatMemberUpdate($payload['my_chat_member']);
            }
        } catch (\Throwable $e) {
            Log::error('Telegram webhook error', [
                'error' => $e->getMessage(),
                'payload' => $payload,
            ]);
        }

        return response()->json(['ok' => true]);
    }

    private function handleCallbackQuery(array $callbackQuery): void
    {
        $data = (string) ($callbackQuery['data'] ?? '');

        if (str_starts_with($data, 'showcase:')) {
            $this->botService->handleShowcaseCallback($callbackQuery);

            return;
        }

        if (str_starts_with($data, 'banner_app:')) {
            $this->botService->handleBannerApplicationCallback($callbackQuery);

            return;
        }

        if (str_starts_with($data, 'review_complaint:')) {
            $this->botService->handleReviewComplaintCallback($callbackQuery);

            return;
        }

        $callbackId = (string) ($callbackQuery['id'] ?? '');
        if ($callbackId !== '') {
            $this->botService->answerCallbackQuery($callbackId);
        }
    }

    private function handleMessage(array $message): void
    {
        if (! isset($message['chat'])) {
            return;
        }

        $chatPayload = [
            'chat' => $message['chat'],
            'from' => $message['from'] ?? null,
        ];

        $chat = $this->botService->registerChat($chatPayload);

        if (! $chat) {
            return;
        }

        $text = trim($message['text'] ?? '');

        if ($this->isStartLikeCommand($chat, $text)) {
            $previousDeveloperId = $chat->developer_id;
            $this->botService->sendTypingAction($chat);

            $commandData = $this->parseCommand($text);

            if ($commandData['command'] !== 'start') {
                if ($text) {
                    $this->sendInstructionMessage($chat);
                }

                return;
            }

            $payloadData = $this->extractTokenFromPayload($commandData['payload']);
            $shouldLink = $payloadData['should_link'];

            if (! $shouldLink) {
                if ($chat->sales_reports_enabled) {
                    $this->botService->sendDirectMessage(
                        $chat,
                        'Вы уже подписаны на отчёты. Новые уведомления продолжат приходить сюда.',
                        null,
                        false
                    );
                } else {
                    $this->sendStartGreeting($chat);
                }

                return;
            }

            $developer = $this->findDeveloperByToken($payloadData['token']);
            if (! $developer) {
                $this->sendInvalidTokenMessage($chat);

                return;
            }

            $this->botService->linkDeveloper($developer, $chat);
            $this->clearTelegramLinkToken($developer);

            $developerName = $developer->brand_name ?? $developer->name ?? 'разработчик';
            if ($previousDeveloperId === $developer->id) {
                $this->botService->sendDirectMessage(
                    $chat,
                    "Вы уже подписаны на уведомления для {$developerName}. Новые отчёты будут приходить сюда.",
                    null,
                    false
                );
            } else {
                $this->botService->sendDirectMessage(
                    $chat,
                    "Готово! Мы нашли аккаунт {$developerName}. Теперь сюда будут приходить отчёты о продажах.",
                    null,
                    false
                );
            }
        } elseif ($text) {
            $this->sendInstructionMessage($chat);
        }
    }

    private function isStartLikeCommand($chat, ?string $text): bool
    {
        if (! $chat || $chat['type'] !== 'private' || ! $text) {
            return false;
        }

        return str_starts_with($text, '/start');
    }

    private function parseCommand(?string $text): array
    {
        $result = ['command' => null, 'payload' => null];
        if (! $text) {
            return $result;
        }

        $trimmed = trim($text);
        if ($trimmed === '') {
            return $result;
        }

        $parts = preg_split('/\s+/', $trimmed, 2);
        $command = $parts[0] ?? '';
        $payload = $parts[1] ?? null;

        $command = ltrim($command, '/');
        if (str_contains($command, '@')) {
            $command = explode('@', $command, 2)[0];
        }

        $result['command'] = strtolower($command);
        $result['payload'] = $payload ? trim($payload) : null;

        return $result;
    }

    private function extractTokenFromPayload(?string $payload): array
    {
        $result = [
            'should_link' => false,
            'token' => null,
        ];

        if (! $payload) {
            return $result;
        }

        $expected = config('services.telegram.bot_start_payload', 'verify');
        if (strcasecmp($payload, $expected) === 0) {
            return $result;
        }

        $prefixes = [
            strtolower($expected).'_',
            strtolower($expected).':',
        ];

        foreach ($prefixes as $prefix) {
            if (str_starts_with(strtolower($payload), $prefix)) {
                $result['should_link'] = true;
                $result['token'] = substr($payload, strlen($prefix));

                return $result;
            }
        }

        return $result;
    }

    private function findDeveloperByToken(?string $token): ?User
    {
        if (! $token) {
            return null;
        }

        $hash = hash('sha256', $token);

        return User::where('telegram_link_token_hash', $hash)
            ->whereNotNull('telegram_link_token_expires_at')
            ->where('telegram_link_token_expires_at', '>=', now())
            ->first();
    }

    private function clearTelegramLinkToken(User $developer): void
    {
        $developer->forceFill([
            'telegram_link_token_hash' => null,
            'telegram_link_token_expires_at' => null,
        ])->save();
    }

    private function sendStartGreeting(TelegramChat $chat): void
    {
        $this->botService->sendDirectMessage(
            $chat,
            "👋 Привет! Я бот Watch Apps.\n\n".
            "Вы ещё не подписаны на отчёты. Чтобы начать получать уведомления:\n".
            "1. Укажите свой логин Telegram в разделе «Личная информация» консоли разработчика.\n".
            "2. Откройте раздел «Статистика» и нажмите кнопку «Подключить».\n\n".
            'После подтверждения мы подключим уведомления автоматически.',
            null,
            false
        );
    }

    private function sendNotFoundMessage(TelegramChat $chat, ?string $username): void
    {
        $reply = $username
            ? 'Мы не нашли разработчика с логином @'.$username.'. Откройте раздел «Личная информация» и убедитесь, что указали именно этот логин перед нажатием «Получать отчёты».'
            : 'У вас не задан username в Telegram. Добавьте логин в настройках Telegram, затем укажите его в консоли разработчика Watch Apps и повторите попытку.';

        $this->botService->sendDirectMessage($chat, $reply, null, false);
    }

    private function sendInstructionMessage(TelegramChat $chat): void
    {
        $this->botService->sendDirectMessage(
            $chat,
            'Чтобы управлять подпиской, используйте кнопку «Подключить» в разделе «Статистика» консоли разработчика Watch Apps. Мы реагируем только на команду /start, отправленную после нажатия кнопки.',
            null,
            false
        );
    }

    private function sendInvalidTokenMessage(TelegramChat $chat): void
    {
        $this->botService->sendDirectMessage(
            $chat,
            'Ссылка на подключение устарела или недействительна. Вернитесь в консоль разработчика и нажмите «Подключить» ещё раз.',
            null,
            false
        );
    }

    private function handleChatMemberUpdate(array $update): void
    {
        if (! isset($update['chat']['id'])) {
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
