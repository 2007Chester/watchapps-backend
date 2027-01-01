<?php

namespace App\Http\Controllers;

use App\Models\MaxChat;
use App\Models\User;
use App\Services\MaxBotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MaxSalesWebhookController extends Controller
{
    private MaxBotService $botService;

    public function __construct()
    {
        $this->botService = new MaxBotService('', 'sales');
    }

    public function handle(Request $request)
    {
        $payload = $request->all();

        if (! $this->botService->isEnabled()) {
            return response()->json(['ok' => true]);
        }

        try {
            $update = $payload['update'] ?? $payload;
            $updateType = $update['update_type'] ?? null;

            Log::info('MAX sales webhook received', [
                'update_type' => $updateType,
                'keys' => array_keys($update),
                'chat_id' => $update['chat_id'] ?? $update['chat']['id'] ?? null,
                'has_payload' => array_key_exists('payload', $update) || (isset($update['bot_started']) && array_key_exists('payload', $update['bot_started'])),
                'payload_preview' => isset($update['payload'])
                    ? substr((string) $update['payload'], 0, 32)
                    : null,
            ]);

            // Официальный формат MAX: { update_type: "bot_started", chat_id, user, payload }
            if ($updateType === 'bot_started' || isset($update['bot_started'])) {
                $this->handleBotStarted($update['bot_started'] ?? $update);
            }

            if ($updateType === 'message_created' || isset($update['message'])) {
                // Не путать обычные сообщения с callback: у message_callback тоже есть message
                if ($updateType !== 'message_callback' && ! isset($update['callback'])) {
                    $message = $update['message'] ?? null;
                    if (is_array($message)) {
                        $this->handleMessage($message);
                    }
                }
            }

            if ($updateType === 'message_callback' || isset($update['callback'])) {
                $this->handleMessageCallback($update);
            }

            if ($updateType === 'bot_removed' || $updateType === 'bot_stopped' || isset($update['chatMember'])) {
                if (isset($update['chatMember'])) {
                    $this->handleChatMemberUpdate($update['chatMember']);
                } elseif (in_array($updateType, ['bot_removed', 'bot_stopped'], true)) {
                    $chatId = $update['chat_id'] ?? null;
                    if ($chatId) {
                        $this->botService->deactivateChat((string) $chatId);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('MAX sales webhook error', [
                'error' => $e->getMessage(),
                'payload' => $payload,
            ]);
        }

        return response()->json(['ok' => true]);
    }

    private function handleMessageCallback(array $update): void
    {
        $callback = is_array($update['callback'] ?? null) ? $update['callback'] : [];
        $payload = (string) ($callback['payload'] ?? '');

        if (str_starts_with($payload, 'showcase:')) {
            $result = $this->botService->handleShowcaseCallback($update);
            Log::info('MAX showcase callback handled', [
                'payload' => $payload,
                'ok' => $result['ok'],
                'message' => $result['message'],
            ]);

            return;
        }

        if (str_starts_with($payload, 'banner_app:')) {
            $result = $this->botService->handleBannerApplicationCallback($update);
            Log::info('MAX banner application callback handled', [
                'payload' => $payload,
                'ok' => $result['ok'],
                'message' => $result['message'],
            ]);

            return;
        }

        if (str_starts_with($payload, 'review_complaint:')) {
            $result = $this->botService->handleReviewComplaintCallback($update);
            Log::info('MAX review complaint callback handled', [
                'payload' => $payload,
                'ok' => $result['ok'],
                'message' => $result['message'],
            ]);

            return;
        }

        Log::info('MAX sales message_callback ignored', [
            'payload' => $payload !== '' ? substr($payload, 0, 64) : null,
        ]);
    }

    private function handleBotStarted(array $event): void
    {
        $chatPayload = $this->extractChatPayload($event);
        if (! $chatPayload) {
            Log::warning('MAX sales bot_started: no chat payload', ['event_keys' => array_keys($event)]);

            return;
        }

        $chat = $this->botService->registerChat($chatPayload);
        if (! $chat) {
            return;
        }

        $payload = trim((string) ($event['payload'] ?? $event['startPayload'] ?? ''));
        $this->processStartPayload($chat, $payload !== '' ? $payload : null);
    }

    private function handleMessage(array $message): void
    {
        $chatPayload = $this->extractChatPayload($message);
        if (! $chatPayload) {
            // Иногда chat_id лежит рядом с message в update — уже обработано в bot_started
            return;
        }

        $chat = $this->botService->registerChat($chatPayload);
        if (! $chat) {
            return;
        }

        $text = trim((string) ($message['text'] ?? $message['body'] ?? ''));
        if (! $this->isStartLikeCommand($chat, $text)) {
            if ($text !== '') {
                $this->sendInstructionMessage($chat);
            }

            return;
        }

        $commandData = $this->parseCommand($text);
        if ($commandData['command'] !== 'start') {
            if ($text !== '') {
                $this->sendInstructionMessage($chat);
            }

            return;
        }

        $this->processStartPayload($chat, $commandData['payload'] ?? '');
    }

    private function processStartPayload(MaxChat $chat, ?string $payload): void
    {
        $previousDeveloperId = $chat->developer_id;
        $payloadData = $this->extractTokenFromPayload($payload);
        $shouldLink = $payloadData['should_link'];

        if (! $shouldLink) {
            if ($chat->sales_reports_enabled && $chat->developer_id) {
                $this->botService->sendDirectMessage($chat, $this->welcomeAlreadyLinkedMessage());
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
        $this->clearMaxLinkToken($developer);

        $developerName = $developer->brand_name ?? $developer->name ?? 'разработчик';
        $this->botService->sendDirectMessage(
            $chat,
            $previousDeveloperId === $developer->id
                ? $this->welcomeAlreadyLinkedMessage($developerName)
                : $this->welcomeLinkedMessage($developerName)
        );
    }

    private function welcomeLinkedMessage(string $developerName): string
    {
        return implode("\n\n", [
            '👋 Привет! Я бот отчётов Watch Apps.',
            "Готово! Аккаунт «{$developerName}» подключён.",
            'Теперь уведомления о продажах и выплатах будут приходить и в MAX — так же, как в Telegram.',
        ]);
    }

    private function welcomeAlreadyLinkedMessage(?string $developerName = null): string
    {
        $accountLine = $developerName
            ? "Вы уже подписаны на отчёты для «{$developerName}»."
            : 'Вы уже подписаны на отчёты Watch Apps.';

        return implode("\n\n", [
            '👋 С возвращением!',
            $accountLine,
            'Уведомления о продажах и выплатах продолжат приходить сюда, в MAX.',
        ]);
    }

    private function extractChatPayload(array $event): ?array
    {
        $chat = $event['chat'] ?? null;
        $chatId = null;

        if (is_array($chat)) {
            $chatId = $chat['id'] ?? $chat['chat_id'] ?? null;
        }

        $chatId = $chatId ?? $event['chat_id'] ?? $event['chatId'] ?? null;
        if (! $chatId && isset($event['user']['user_id'])) {
            // В личном диалоге chat_id часто совпадает с user_id
            $chatId = $event['user']['user_id'];
        }
        if (! $chatId && isset($event['user']['id'])) {
            $chatId = $event['user']['id'];
        }
        if (! $chatId && isset($event['recipient']['chat_id'])) {
            $chatId = $event['recipient']['chat_id'];
        }

        if (! $chatId) {
            return null;
        }

        if (! is_array($chat)) {
            $chat = [
                'id' => $chatId,
                'type' => 'private',
            ];
        } else {
            $chat['id'] = $chat['id'] ?? $chatId;
            $chat['type'] = $chat['type'] ?? 'private';
        }

        return [
            'chat' => $chat,
            'from' => $event['from'] ?? $event['user'] ?? $event['sender'] ?? null,
        ];
    }

    private function isStartLikeCommand(MaxChat $chat, ?string $text): bool
    {
        if (! $chat || ($chat->type !== 'private' && $chat->type !== 'dialog') || ! $text) {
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

        $expected = config('services.max.bot_start_payload', 'verify');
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

        // Иногда MAX передаёт только токен без префикса verify_
        if (preg_match('/^[A-Za-z0-9]{20,}$/', $payload)) {
            $result['should_link'] = true;
            $result['token'] = $payload;

            return $result;
        }

        return $result;
    }

    private function findDeveloperByToken(?string $token): ?User
    {
        if (! $token) {
            return null;
        }

        $hash = hash('sha256', $token);

        return User::where('max_link_token_hash', $hash)
            ->whereNotNull('max_link_token_expires_at')
            ->where('max_link_token_expires_at', '>=', now())
            ->first();
    }

    private function clearMaxLinkToken(User $developer): void
    {
        $developer->forceFill([
            'max_link_token_hash' => null,
            'max_link_token_expires_at' => null,
        ])->save();
    }

    private function sendStartGreeting(MaxChat $chat): void
    {
        $this->botService->sendDirectMessage(
            $chat,
            implode("\n\n", [
                '👋 Привет! Я бот отчётов Watch Apps.',
                'Здесь вы будете получать уведомления о продажах и выплатах — так же, как в Telegram.',
                "Чтобы подключить аккаунт:\n1. Откройте «Статистика» в консоли разработчика Watch Apps\n2. В блоке «MAX-отчёты» нажмите «Подключить»\n3. Вернитесь в этот чат по открывшейся ссылке",
            ])
        );
    }

    private function sendInstructionMessage(MaxChat $chat): void
    {
        $this->botService->sendDirectMessage(
            $chat,
            'Чтобы управлять подпиской, используйте кнопку «Подключить» в разделе «Статистика» консоли разработчика Watch Apps.'
        );
    }

    private function sendInvalidTokenMessage(MaxChat $chat): void
    {
        $this->botService->sendDirectMessage(
            $chat,
            'Ссылка на подключение устарела или недействительна. Вернитесь в консоль разработчика и нажмите «Подключить» ещё раз.'
        );
    }

    private function handleChatMemberUpdate(array $update): void
    {
        $chatId = $update['chat']['id'] ?? $update['chatId'] ?? null;
        if (! $chatId) {
            return;
        }

        $newStatus = $update['status'] ?? $update['newStatus'] ?? null;

        if (in_array($newStatus, ['member', 'administrator', 'added'])) {
            $this->botService->registerChat([
                'chat' => $update['chat'] ?? ['id' => $chatId],
            ]);
        }

        if (in_array($newStatus, ['kicked', 'left', 'removed'])) {
            $this->botService->deactivateChat((string) $chatId);
        }
    }
}
