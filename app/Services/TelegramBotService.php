<?php

namespace App\Services;

use App\Models\BannerApplicationModerationMessage;
use App\Models\BannerWatchfaceApplication;
use App\Models\BonusLedger;
use App\Models\ReviewComplaintModerationMessage;
use App\Models\Showcase;
use App\Models\ShowcaseModerationMessage;
use App\Models\TelegramChat;
use App\Models\User;
use App\Models\UserRole;
use App\Models\VipSubscription;
use App\Models\WatchfaceRatingComplaint;
use App\Models\WatchfaceSale;
use App\Support\ReviewComplaintNotice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

use function e;

class TelegramBotService
{
    public function __construct(private string $botToken = '', private string $botType = 'sales')
    {
        $this->botToken = $botToken !== '' ? $botToken : (string) (config('services.telegram.bot_token') ?? '');
    }

    public function isEnabled(): bool
    {
        return ! empty($this->botToken);
    }

    public function registerChat(array $payload): ?TelegramChat
    {
        if (! $this->isEnabled() || empty($payload['chat']['id'])) {
            return null;
        }

        $chatData = $payload['chat'];
        $from = $payload['from'] ?? null;
        $username = $chatData['username'] ?? $from['username'] ?? null;

        return TelegramChat::updateOrCreate(
            ['chat_id' => $chatData['id'], 'bot_type' => $this->botType],
            [
                'bot_type' => $this->botType,
                'type' => $chatData['type'] ?? 'private',
                'title' => $chatData['title'] ?? ($chatData['first_name'] ?? null),
                'username' => $this->normalizeUsername($username),
                'is_active' => true,
                'meta' => [
                    'raw' => $chatData,
                    'from_id' => $from['id'] ?? null,
                ],
            ]
        );
    }

    public function deactivateChat(int $chatId): void
    {
        TelegramChat::where('chat_id', $chatId)
            ->where('bot_type', $this->botType)
            ->update(['is_active' => false]);
    }

    /**
     * Отправляет сообщение всем активным чатам
     */
    public function broadcastWatchface(
        string $watchfaceTitle,
        string $developerName,
        string $watchfaceSlug,
        int $developerId,
        ?string $imageUrl,
        string $type = 'new_watchface',
        ?int $discountPercent = null,
        bool $isFree = false,
        ?int $discountPriceRub = null,
        ?string $animationPath = null
    ): void {
        if (! $this->isEnabled()) {
            return;
        }

        $headline = $type === 'discount'
            ? '🔥 Скидка на циферблат в Watch Apps'
            : '🔥 Новый циферблат в Watch Apps';

        $mainLine = $type === 'discount'
            ? sprintf(
                'Скидка %s на циферблат %s от %s доступна в Watch Apps!',
                $discountPercent ? $discountPercent.'%' : 'на',
                e($watchfaceTitle),
                e($developerName)
            )
            : sprintf(
                $isFree
                    ? 'Новый бесплатный циферблат %s от %s доступен в Watch Apps!'
                    : 'Новый циферблат %s от %s доступен в Watch Apps!',
                e($watchfaceTitle),
                e($developerName)
            );

        $lines = [$headline, $mainLine];
        if ($type === 'discount' && ($discountPercent !== null || $discountPriceRub !== null)) {
            $priceLine = [];
            if ($discountPercent !== null) {
                $priceLine[] = "Скидка: {$discountPercent}%";
            }
            if ($discountPriceRub !== null) {
                $priceLine[] = "Цена со скидкой: {$discountPriceRub} ₽";
            }
            $lines[] = implode('. ', $priceLine);
        }

        $watchfaceUrl = $this->buildWatchfaceUrl($watchfaceSlug);
        $developerUrl = $this->buildDeveloperUrl($developerId);

        $text = implode("\n\n", $lines);

        $replyMarkup = [
            'inline_keyboard' => [
                [['text' => 'Скачать в Watch Apps', 'url' => $watchfaceUrl]],
                [['text' => 'Страница разработчика', 'url' => $developerUrl]],
            ],
        ];

        $chats = TelegramChat::where('is_active', true)
            ->where('bot_type', $this->botType)
            ->get();

        if ($chats->isEmpty()) {
            Log::warning('No active Telegram chats for broadcast', [
                'bot_type' => $this->botType,
                'type' => $type,
            ]);

            return;
        }

        Log::info('Broadcasting to Telegram chats', [
            'chats_count' => $chats->count(),
            'type' => $type,
            'has_image' => ! empty($imageUrl),
            'image_url' => $imageUrl,
        ]);

        $sentCount = 0;
        $fileId = null;
        $chats->each(function (TelegramChat $chat) use ($text, $imageUrl, $replyMarkup, $animationPath, &$fileId, &$sentCount) {
            if ($this->sendWatchface($chat, $text, $imageUrl, $replyMarkup, $animationPath, $fileId)) {
                $sentCount++;
            }
        });

        Log::info('Telegram broadcast completed', [
            'type' => $type,
            'chats_count' => $chats->count(),
            'sent_count' => $sentCount,
        ]);
    }

    /**
     * Рассылка «Лучший циферблат недели/месяца» во все активные чаты бота рассылки.
     */
    public function broadcastBestWatchface(
        string $watchfaceTitle,
        string $developerName,
        string $watchfaceSlug,
        int $developerId,
        ?string $imageUrl,
        string $periodLabel,
        string $periodType = 'weekly',
        ?string $animationPath = null
    ): void {
        if (! $this->isEnabled()) {
            return;
        }

        $headline = $periodType === 'monthly'
            ? '🏆 Лучший циферблат месяца'
            : '🏆 Лучший циферблат недели';

        $periodLine = $periodType === 'monthly'
            ? 'За '.$periodLabel
            : 'Период: '.$periodLabel;

        $text = implode("\n\n", [
            $headline,
            sprintf(
                '%s от %s',
                e($watchfaceTitle),
                e($developerName)
            ),
            $periodLine,
        ]);

        $watchfaceUrl = $this->buildWatchfaceUrl($watchfaceSlug);
        $developerUrl = $this->buildDeveloperUrl($developerId);

        $replyMarkup = [
            'inline_keyboard' => [
                [['text' => 'Скачать в Watch Apps', 'url' => $watchfaceUrl]],
                [['text' => 'Страница разработчика', 'url' => $developerUrl]],
            ],
        ];

        $chats = TelegramChat::where('is_active', true)
            ->where('bot_type', $this->botType)
            ->get();

        $fileId = null;
        $chats->each(function (TelegramChat $chat) use ($text, $imageUrl, $replyMarkup, $animationPath, &$fileId) {
            $this->sendWatchface($chat, $text, $imageUrl, $replyMarkup, $animationPath, $fileId);
        });
    }

    /**
     * Рассылка «Выбор редакции» во все активные чаты бота рассылки.
     */
    public function broadcastEditorChoice(
        string $watchfaceTitle,
        string $developerName,
        string $watchfaceSlug,
        int $developerId,
        ?string $imageUrl,
        ?int $campaignId = null,
        ?string $animationPath = null
    ): void {
        if (! $this->isEnabled()) {
            return;
        }

        $text = implode("\n\n", [
            '✨ Выбор редакции',
            sprintf(
                '%s от %s',
                e($watchfaceTitle),
                e($developerName)
            ),
        ]);

        $watchfaceUrl = $this->buildWatchfaceUrl($watchfaceSlug);
        if ($campaignId !== null) {
            $watchfaceUrl .= (str_contains($watchfaceUrl, '?') ? '&' : '?').'campaign_id='.$campaignId;
        }
        $developerUrl = $this->buildDeveloperUrl($developerId);

        $replyMarkup = [
            'inline_keyboard' => [
                [['text' => 'Скачать в Watch Apps', 'url' => $watchfaceUrl]],
                [['text' => 'Страница разработчика', 'url' => $developerUrl]],
            ],
        ];

        $chats = TelegramChat::where('is_active', true)
            ->where('bot_type', $this->botType)
            ->get();

        $fileId = null;
        $chats->each(function (TelegramChat $chat) use ($text, $imageUrl, $replyMarkup, $animationPath, &$fileId) {
            $this->sendWatchface($chat, $text, $imageUrl, $replyMarkup, $animationPath, $fileId);
        });
    }

    private function sendWatchface(TelegramChat $chat, string $text, ?string $imageUrl, array $keyboard, ?string $path, ?string &$fileId): bool
    {
        if ($path && is_file($path)) {
            $params = ['chat_id' => $chat->chat_id, 'caption' => $text, 'parse_mode' => 'HTML'];
            try {
                $response = $fileId
                    ? $this->callTelegram('sendAnimation', $params + ['animation' => $fileId, 'reply_markup' => $keyboard])
                    : $this->transport()->postMultipart($this->botToken, 'sendAnimation',
                        $params + ['reply_markup' => json_encode($keyboard)],
                        ['name' => 'animation', 'path' => $path, 'filename' => 'watchface.mp4']);
                $fileId = $response['result']['animation']['file_id'] ?? $fileId;

                return true;
            } catch (\Throwable $e) {
                Log::warning('Telegram watchface animation failed', ['exception' => $e::class]);
                // A timeout may mean Telegram accepted the first message.
                if ($this->transport()->isConnectionError($e)
                    || ! preg_match('/animation|file.id|media|wrong file|video|not enough rights to send/i', $e->getMessage())) {
                    return false;
                }
                $fileId = null;
            }
        }

        return $this->sendToChat($chat, $text, $imageUrl, true, $keyboard);
    }

    public function sendTestMessage(string $text, ?string $imageUrl = null): void
    {
        if (! $this->isEnabled()) {
            throw new \RuntimeException('Telegram bot token is not configured');
        }

        $chats = TelegramChat::where('is_active', true)
            ->where('bot_type', $this->botType)
            ->get();
        if ($chats->isEmpty()) {
            throw new \RuntimeException('Нет активных Telegram чатов');
        }

        $chats->each(fn (TelegramChat $chat) => $this->sendToChat($chat, $text, $imageUrl));
    }

    public function sendDirectMessage(
        TelegramChat $chat,
        string $text,
        ?string $imageUrl = null,
        bool $asHtml = true,
        ?array $replyMarkup = null
    ): bool {
        return $this->sendToChat($chat, $text, $imageUrl, $asHtml, $replyMarkup);
    }

    public function sendTypingAction(TelegramChat $chat, string $action = 'typing'): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        try {
            $this->callTelegram('sendChatAction', [
                'chat_id' => $chat->chat_id,
                'action' => $action,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to send chat action', [
                'chat_id' => $chat->chat_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function linkDeveloperByUsername(?string $username, TelegramChat $chat): ?User
    {
        $normalized = $this->normalizeUsername($username);
        if (! $normalized) {
            return null;
        }

        $developer = User::whereRaw('LOWER(telegram_username) = ?', [strtolower($normalized)])->first();
        if (! $developer) {
            return null;
        }

        $this->linkDeveloper($developer, $chat);

        return $developer;
    }

    public function linkDeveloper(User $developer, TelegramChat $chat): void
    {
        $chat->developer_id = $developer->id;
        $chat->developer_confirmed_at = now();
        $chat->sales_reports_enabled = true;
        $chat->is_active = true;
        $chat->save();

        TelegramChat::where('developer_id', $developer->id)
            ->where('bot_type', $this->botType)
            ->where('id', '!=', $chat->id)
            ->update(['sales_reports_enabled' => false]);
    }

    public function notifyDeveloperSale(WatchfaceSale $sale): bool
    {
        if (! $this->isEnabled() || ! $sale->developer_id) {
            return false;
        }

        $sale->loadMissing('watchface');
        if ($sale->watchface?->is_free || (float) $sale->price <= 0) {
            return false;
        }

        if ($sale->developer_notified_at) {
            return true;
        }

        if (! empty($sale->order_id)) {
            $alreadyNotified = WatchfaceSale::query()
                ->where('order_id', $sale->order_id)
                ->whereNotNull('developer_notified_at')
                ->where('id', '!=', $sale->id)
                ->exists();

            if ($alreadyNotified) {
                WatchfaceSale::query()
                    ->whereKey($sale->id)
                    ->whereNull('developer_notified_at')
                    ->update(['developer_notified_at' => now()]);
                $sale->developer_notified_at = now();

                return true;
            }
        }

        $chat = TelegramChat::where('developer_id', $sale->developer_id)
            ->where('bot_type', $this->botType)
            ->where('sales_reports_enabled', true)
            ->where('is_active', true)
            ->orderByDesc('developer_confirmed_at')
            ->first();

        if (! $chat) {
            return false;
        }

        $lock = Cache::lock('telegram_sale_notify_'.$sale->id, 120);
        if (! $lock->get()) {
            return false;
        }

        try {
            $fresh = WatchfaceSale::query()->with('watchface')->find($sale->id);
            if (! $fresh || $fresh->developer_notified_at) {
                return (bool) $fresh?->developer_notified_at;
            }

            $watchfaceTitle = $fresh->watchface?->title ?? 'циферблат';
            $price = $this->formatCurrency($fresh->price);

            $paymentAt = $fresh->resolvePaymentAt();
            $monthRevenue = $fresh->monthDeveloperBalanceAsOfSale();

            $balance = $this->formatCurrency($monthRevenue);
            $timestamp = $paymentAt->format('d.m.Y H:i');

            $bonusSpent = $fresh->bonus_spent_points;
            if ($bonusSpent === null && ! empty($fresh->order_id)) {
                $bonusSpent = (int) BonusLedger::query()
                    ->where('order_id', $fresh->order_id)
                    ->where('operation_type', BonusLedger::OPERATION_SPEND)
                    ->sum('amount');
            }
            $bonusSpent = (int) ($bonusSpent ?? 0);

            $lines = [
                sprintf('%s Новая покупка циферблата %s', $timestamp, $watchfaceTitle),
                sprintf('Цена: %s', $price),
                sprintf('Списано баллов: %s', number_format($bonusSpent, 0, '.', ' ')),
                sprintf('Баланс за месяц: %s', $balance),
            ];
            $text = implode("\n", $lines);

            $ok = $this->sendToChat($chat, $text, null, false);
            if (! $ok) {
                Log::warning('Telegram sale notify failed (no throw)', [
                    'sale_id' => $fresh->id,
                    'chat_id' => $chat->chat_id,
                ]);

                return false;
            }

            WatchfaceSale::query()
                ->whereKey($fresh->id)
                ->whereNull('developer_notified_at')
                ->update(['developer_notified_at' => now()]);
            $sale->developer_notified_at = now();

            return true;
        } catch (\Throwable $e) {
            Log::error('Telegram sale notify failed', [
                'sale_id' => $sale->id,
                'chat_id' => $chat->chat_id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * Уведомление разработчику о выплате дохода (sales-бот).
     */
    public function notifyDeveloperRevenuePayout(User $developer, string $monthKey): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $chat = TelegramChat::where('developer_id', $developer->id)
            ->where('bot_type', $this->botType)
            ->where('sales_reports_enabled', true)
            ->where('is_active', true)
            ->orderByDesc('developer_confirmed_at')
            ->first();

        if (! $chat) {
            return false;
        }

        $text = \App\Support\DeveloperRevenuePayoutMessage::build($monthKey);

        return $this->sendToChat($chat, $text, null, false);
    }

    /**
     * Текст разработчику в бот отчётов.
     */
    public function notifyDeveloperSalesMessage(User $developer, string $text): bool
    {
        if (! $this->isEnabled() || trim($text) === '') {
            return false;
        }

        $chat = TelegramChat::where('developer_id', $developer->id)
            ->where('bot_type', $this->botType)
            ->where('sales_reports_enabled', true)
            ->where('is_active', true)
            ->orderByDesc('developer_confirmed_at')
            ->first();

        if (! $chat) {
            return false;
        }

        return $this->sendToChat($chat, $text, null, false);
    }

    /**
     * Сообщение разработчикам в бот отчётов о наборе заявок в подборку.
     */
    public function notifyDevelopersBannerApplicationsOpen(string $text): int
    {
        if (! $this->isEnabled()) {
            return 0;
        }

        $developerIds = UserRole::query()
            ->where('role', 'developer')
            ->pluck('user_id');

        $chats = TelegramChat::query()
            ->where('bot_type', $this->botType)
            ->where('is_active', true)
            ->where('sales_reports_enabled', true)
            ->whereIn('developer_id', $developerIds)
            ->whereIn('developer_id', User::query()->whereNull('developer_banned_at')->select('id'))
            ->get();

        $sent = 0;
        foreach ($chats as $chat) {
            try {
                if ($this->sendToChat($chat, $text, null, false)) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                Log::warning('Banner applications open Telegram notify failed', [
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    /**
     * Уведомление админам о покупке/продлении VIP (sales-бот).
     */
    public function notifyVipPurchase(VipSubscription $sub, string $orderId, bool $isRenewal = false): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        if (! $sub->claimTelegramNotification($orderId)) {
            return;
        }

        $adminIds = UserRole::query()
            ->where('role', 'admin')
            ->pluck('user_id');

        if ($adminIds->isEmpty()) {
            Log::warning('VIP Telegram notify: no admin users');

            return;
        }

        $chats = TelegramChat::query()
            ->where('bot_type', $this->botType)
            ->where('is_active', true)
            ->where('sales_reports_enabled', true)
            ->whereIn('developer_id', $adminIds)
            ->get();

        if ($chats->isEmpty()) {
            Log::warning('VIP Telegram notify: no admin sales chats', [
                'admin_ids' => $adminIds->all(),
            ]);

            return;
        }

        $sub->loadMissing('user:id,name,email');
        $price = $this->formatCurrency(((int) $sub->amount_kopecks) / 100);
        $planLabel = $sub->isYearly() ? 'Год' : 'Месяц';
        $paymentAt = $sub->last_charge_at ?? now();
        $timestamp = $paymentAt->timezone(config('app.timezone'))->format('d.m.Y H:i');
        $buyer = $sub->user?->email
            ?: ($sub->user?->name ?: ('user #'.$sub->user_id));
        $headline = $isRenewal
            ? 'Продление VIP-подписки'
            : 'Новая покупка VIP-подписки';

        $lines = [
            sprintf('%s %s', $timestamp, $headline),
            sprintf('План: %s', $planLabel),
            sprintf('Цена: %s', $price),
            sprintf('Пользователь: %s', $buyer),
        ];
        $text = implode("\n", $lines);

        $chats->each(function (TelegramChat $chat) use ($text) {
            $this->sendDirectMessage($chat, $text, null, false);
        });
    }

    /**
     * Уведомление админам о новом обзоре на модерацию (фото/видео + кнопки).
     */
    public function notifyShowcaseModeration(Showcase $showcase): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $showcase->loadMissing(['user:id,name,email', 'watchface:id,title,slug', 'upload']);

        $chats = $this->adminSalesChats();
        if ($chats->isEmpty()) {
            Log::warning('Showcase Telegram notify: no admin sales chats', [
                'showcase_id' => $showcase->id,
            ]);

            return;
        }

        $author = $showcase->user?->email
            ?: ($showcase->user?->name ?: ('user #'.$showcase->user_id));
        $watchfaceTitle = $showcase->watchface?->title ?: ('#'.$showcase->watchface_id);
        $watchfaceUrl = $showcase->watchface?->slug
            ? $this->buildWatchfaceUrl($showcase->watchface->slug)
            : null;
        $showcaseUrl = $this->buildShowcaseUrl((int) $showcase->id);

        $lines = [
            'Новый обзор на модерацию #'.$showcase->id,
            'Автор: '.$author,
            'Циферблат: '.$watchfaceTitle,
        ];
        if ($watchfaceUrl) {
            $lines[] = 'Страница: '.$watchfaceUrl;
        }
        if ($showcase->caption) {
            $lines[] = 'Подпись: '.$showcase->caption;
        }
        $lines[] = 'Карточка: '.$showcaseUrl;
        $text = implode("\n", $lines);

        $replyMarkup = [
            'inline_keyboard' => [
                [
                    ['text' => 'Одобрить', 'callback_data' => 'showcase:approve:'.$showcase->id],
                    ['text' => 'Отклонить', 'callback_data' => 'showcase:reject:'.$showcase->id],
                ],
            ],
        ];

        $mediaUrl = $this->showcaseMediaPublicUrl($showcase);
        $isVideo = $showcase->isVideo();

        foreach ($chats as $chat) {
            try {
                $messageId = $isVideo
                    ? $this->sendShowcaseVideoForModeration($chat, $text, $mediaUrl, $replyMarkup)
                    : $this->sendShowcasePhotoForModeration($chat, $text, $mediaUrl, $replyMarkup);

                if ($messageId) {
                    ShowcaseModerationMessage::create([
                        'showcase_id' => $showcase->id,
                        'channel' => 'telegram',
                        'chat_id' => (string) $chat->chat_id,
                        'message_id' => (string) $messageId,
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Showcase Telegram notify failed for chat', [
                    'showcase_id' => $showcase->id,
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Обработка callback_query модерации обзоров.
     *
     * @return array{ok:bool,message:string}
     */
    public function handleShowcaseCallback(array $callbackQuery): array
    {
        $data = (string) ($callbackQuery['data'] ?? '');
        $callbackId = (string) ($callbackQuery['id'] ?? '');
        $message = is_array($callbackQuery['message'] ?? null) ? $callbackQuery['message'] : [];
        $chatPayload = is_array($message['chat'] ?? null) ? $message['chat'] : null;
        $from = is_array($callbackQuery['from'] ?? null) ? $callbackQuery['from'] : null;

        if (! preg_match('/^showcase:(approve|reject):(\d+)$/', $data, $m)) {
            return ['ok' => false, 'message' => 'Неизвестная команда'];
        }

        $action = $m[1];
        $showcaseId = (int) $m[2];

        $chat = null;
        if ($chatPayload) {
            $chat = $this->registerChat([
                'chat' => $chatPayload,
                'from' => $from,
            ]);
        }

        if (! $chat || ! $this->isAdminSalesChat($chat)) {
            Log::warning('Showcase callback: not admin sales chat', [
                'chat_id' => $chat?->chat_id,
                'developer_id' => $chat?->developer_id,
                'data' => $data,
            ]);
            $this->answerCallbackQuery($callbackId, 'Недостаточно прав', true);

            return ['ok' => false, 'message' => 'Недостаточно прав'];
        }

        Log::info('Showcase callback moderation', [
            'action' => $action,
            'showcase_id' => $showcaseId,
            'chat_id' => $chat->chat_id,
        ]);

        $showcase = Showcase::find($showcaseId);
        if (! $showcase) {
            $this->answerCallbackQuery($callbackId, 'Обзор не найден', true);

            return ['ok' => false, 'message' => 'Обзор не найден'];
        }

        $moderator = $chat->developer_id ? User::find($chat->developer_id) : null;
        $moderation = app(ShowcaseModerationService::class);

        $result = $action === 'approve'
            ? $moderation->approve($showcase, $moderator)
            : $moderation->reject($showcase, $moderator);

        $this->answerCallbackQuery($callbackId, $result['message'], ! $result['ok']);

        // Сообщение удаляется в ShowcaseModerationService; fallback по message_id из callback
        if ($result['ok'] && ! empty($message['message_id']) && $chat) {
            $this->deleteModerationMessage((string) $chat->chat_id, (string) $message['message_id']);
        }

        return $result;
    }

    /**
     * Уведомление админам о заявке циферблата в подборку.
     */
    public function notifyBannerApplicationModeration(BannerWatchfaceApplication $application): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $application->loadMissing([
            'developer:id,name,email,brand_name',
            'watchface:id,title,slug',
            'watchface.files.upload',
            'banner:id,title,slug,slot,is_active',
        ]);

        $chats = $this->adminSalesChats();
        if ($chats->isEmpty()) {
            Log::warning('Banner application Telegram notify: no admin sales chats', [
                'application_id' => $application->id,
            ]);

            return;
        }

        $developer = $application->developer;
        $author = $developer?->brand_name
            ?: ($developer?->email ?: ($developer?->name ?: ('developer #'.$application->developer_id)));
        $watchfaceTitle = $application->watchface?->title ?: ('#'.$application->watchface_id);
        $bannerTitle = $application->banner?->title ?: ('#'.$application->banner_id);
        $watchfaceUrl = $application->watchface?->slug
            ? $this->buildWatchfaceUrl($application->watchface->slug)
            : null;
        $bannerStatus = $application->banner?->is_active ? 'действующая' : 'запланированная';

        $lines = [
            'Заявка в подборку #'.$application->id,
            'Подборка: '.$bannerTitle.' ('.$bannerStatus.')',
            'Циферблат: '.$watchfaceTitle,
            'Разработчик: '.$author,
        ];
        if ($watchfaceUrl) {
            $lines[] = 'Страница: '.$watchfaceUrl;
        }
        if ($application->message) {
            $lines[] = 'Комментарий: '.$application->message;
        }
        $text = implode("\n", $lines);

        $replyMarkup = [
            'inline_keyboard' => [
                [
                    ['text' => 'Одобрить', 'callback_data' => 'banner_app:approve:'.$application->id],
                    ['text' => 'Отклонить', 'callback_data' => 'banner_app:reject:'.$application->id],
                ],
            ],
        ];

        $mediaUrl = $this->resolveWatchfacePreviewUrl($application);

        foreach ($chats as $chat) {
            try {
                $messageId = $this->sendShowcasePhotoForModeration($chat, $text, $mediaUrl, $replyMarkup);
                if ($messageId) {
                    BannerApplicationModerationMessage::create([
                        'application_id' => $application->id,
                        'channel' => 'telegram',
                        'chat_id' => (string) $chat->chat_id,
                        'message_id' => (string) $messageId,
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Banner application Telegram notify failed for chat', [
                    'application_id' => $application->id,
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array{ok:bool,message:string}
     */
    public function handleBannerApplicationCallback(array $callbackQuery): array
    {
        $data = (string) ($callbackQuery['data'] ?? '');
        $callbackId = (string) ($callbackQuery['id'] ?? '');
        $message = is_array($callbackQuery['message'] ?? null) ? $callbackQuery['message'] : [];
        $chatPayload = is_array($message['chat'] ?? null) ? $message['chat'] : null;
        $from = is_array($callbackQuery['from'] ?? null) ? $callbackQuery['from'] : null;

        if (! preg_match('/^banner_app:(approve|reject):(\d+)$/', $data, $m)) {
            return ['ok' => false, 'message' => 'Неизвестная команда'];
        }

        $action = $m[1];
        $applicationId = (int) $m[2];

        $chat = null;
        if ($chatPayload) {
            $chat = $this->registerChat([
                'chat' => $chatPayload,
                'from' => $from,
            ]);
        }

        if (! $chat || ! $this->isAdminSalesChat($chat)) {
            Log::warning('Banner application callback: not admin sales chat', [
                'chat_id' => $chat?->chat_id,
                'developer_id' => $chat?->developer_id,
                'data' => $data,
            ]);
            $this->answerCallbackQuery($callbackId, 'Недостаточно прав', true);

            return ['ok' => false, 'message' => 'Недостаточно прав'];
        }

        $application = BannerWatchfaceApplication::find($applicationId);
        if (! $application) {
            $this->answerCallbackQuery($callbackId, 'Заявка не найдена', true);

            return ['ok' => false, 'message' => 'Заявка не найдена'];
        }

        $moderator = $chat->developer_id ? User::find($chat->developer_id) : null;
        $moderation = app(BannerApplicationModerationService::class);

        $result = $action === 'approve'
            ? $moderation->approve($application, $moderator)
            : $moderation->reject($application, $moderator);

        $this->answerCallbackQuery($callbackId, $result['message'], ! $result['ok']);

        if ($result['ok'] && ! empty($message['message_id']) && $chat) {
            $this->deleteModerationMessage((string) $chat->chat_id, (string) $message['message_id']);
        }

        return $result;
    }

    /**
     * Уведомление админам о жалобе разработчика на отзыв.
     */
    public function notifyReviewComplaint(WatchfaceRatingComplaint $complaint): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $chats = $this->adminSalesChats();
        if ($chats->isEmpty()) {
            Log::warning('Review complaint Telegram notify: no admin sales chats', [
                'complaint_id' => $complaint->id,
            ]);

            return;
        }

        $text = ReviewComplaintNotice::adminText($complaint);
        $replyMarkup = [
            'inline_keyboard' => [
                [
                    ['text' => 'Удалить отзыв', 'callback_data' => 'review_complaint:approve:'.$complaint->id],
                    ['text' => 'Оставить отзыв', 'callback_data' => 'review_complaint:reject:'.$complaint->id],
                ],
            ],
        ];

        foreach ($chats as $chat) {
            try {
                $response = $this->callTelegram('sendMessage', [
                    'chat_id' => $chat->chat_id,
                    'text' => $text,
                    'disable_web_page_preview' => false,
                    'reply_markup' => json_encode($replyMarkup),
                ]);
                $messageId = $this->extractTelegramMessageId($response);
                if ($messageId) {
                    ReviewComplaintModerationMessage::create([
                        'complaint_id' => $complaint->id,
                        'channel' => 'telegram',
                        'chat_id' => (string) $chat->chat_id,
                        'message_id' => (string) $messageId,
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Review complaint Telegram notify failed for chat', [
                    'complaint_id' => $complaint->id,
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array{ok:bool,message:string}
     */
    public function handleReviewComplaintCallback(array $callbackQuery): array
    {
        $data = (string) ($callbackQuery['data'] ?? '');
        $callbackId = (string) ($callbackQuery['id'] ?? '');
        $message = is_array($callbackQuery['message'] ?? null) ? $callbackQuery['message'] : [];
        $chatPayload = is_array($message['chat'] ?? null) ? $message['chat'] : null;
        $from = is_array($callbackQuery['from'] ?? null) ? $callbackQuery['from'] : null;

        if (! preg_match('/^review_complaint:(approve|reject):(\d+)$/', $data, $m)) {
            return ['ok' => false, 'message' => 'Неизвестная команда'];
        }

        $chat = null;
        if ($chatPayload) {
            $chat = $this->registerChat([
                'chat' => $chatPayload,
                'from' => $from,
            ]);
        }

        if (! $chat || ! $this->isAdminSalesChat($chat)) {
            $this->answerCallbackQuery($callbackId, 'Недостаточно прав', true);

            return ['ok' => false, 'message' => 'Недостаточно прав'];
        }

        $complaint = WatchfaceRatingComplaint::find((int) $m[2]);
        if (! $complaint) {
            $this->answerCallbackQuery($callbackId, 'Жалоба не найдена', true);

            return ['ok' => false, 'message' => 'Жалоба не найдена'];
        }

        $moderator = $chat->developer_id ? User::find($chat->developer_id) : null;
        $moderation = app(ReviewComplaintModerationService::class);
        $result = $m[1] === 'approve'
            ? $moderation->approve($complaint, $moderator)
            : $moderation->reject($complaint, $moderator);

        $this->answerCallbackQuery($callbackId, $result['message'], ! $result['ok']);

        if ($result['ok'] && ! empty($message['message_id']) && $chat) {
            $this->deleteModerationMessage((string) $chat->chat_id, (string) $message['message_id']);
        }

        return $result;
    }

    private function resolveWatchfacePreviewUrl(BannerWatchfaceApplication $application): ?string
    {
        $watchface = $application->watchface;
        if (! $watchface) {
            return null;
        }

        $files = $watchface->files ?? collect();
        foreach (['icon', 'banner', 'screenshot', 'watch_screenshot'] as $type) {
            $file = $files->firstWhere('type', $type);
            $filename = $file?->upload?->filename ?? $file?->filename ?? null;
            if ($filename) {
                $base = rtrim((string) (config('app.url') ?: 'https://watchapps.ru'), '/');

                return $base.'/storage/uploads/'.$filename;
            }
        }

        return null;
    }

    public function deleteModerationMessage(string $chatId, string $messageId): void
    {
        if (! $this->isEnabled() || $chatId === '' || $messageId === '') {
            return;
        }

        try {
            $this->callTelegram('deleteMessage', [
                'chat_id' => $chatId,
                'message_id' => (int) $messageId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Telegram deleteMessage failed', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function answerCallbackQuery(string $callbackQueryId, string $text = '', bool $showAlert = false): void
    {
        if (! $this->isEnabled() || $callbackQueryId === '') {
            return;
        }

        try {
            $payload = [
                'callback_query_id' => $callbackQueryId,
            ];
            if ($text !== '') {
                $payload['text'] = mb_substr($text, 0, 200);
            }
            if ($showAlert) {
                $payload['show_alert'] = true;
            }
            $this->callTelegram('answerCallbackQuery', $payload);
        } catch (\Throwable $e) {
            Log::warning('Telegram answerCallbackQuery failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function adminSalesChats()
    {
        $adminIds = UserRole::query()
            ->where('role', 'admin')
            ->pluck('user_id');

        if ($adminIds->isEmpty()) {
            return collect();
        }

        return TelegramChat::query()
            ->where('bot_type', $this->botType)
            ->where('is_active', true)
            ->where('sales_reports_enabled', true)
            ->whereIn('developer_id', $adminIds)
            ->get();
    }

    private function isAdminSalesChat(TelegramChat $chat): bool
    {
        if (! $chat->is_active || ! $chat->sales_reports_enabled || ! $chat->developer_id) {
            return false;
        }

        return UserRole::query()
            ->where('user_id', $chat->developer_id)
            ->where('role', 'admin')
            ->exists();
    }

    private function showcaseMediaPublicUrl(Showcase $showcase): ?string
    {
        $upload = $showcase->upload;
        if (! $upload || ! $upload->filename) {
            return null;
        }

        $filename = $upload->optimized_filename ?: $upload->filename;
        $base = rtrim((string) (config('app.url') ?? 'https://watchapps.ru'), '/');
        if (str_contains($base, 'localhost') || str_contains($base, '127.0.0.1')) {
            $base = 'https://watchapps.ru';
        }

        return $base.'/storage/uploads/'.$filename;
    }

    /**
     * @return int|null message_id
     */
    private function sendShowcasePhotoForModeration(
        TelegramChat $chat,
        string $text,
        ?string $mediaUrl,
        array $replyMarkup
    ): ?int {
        if ($mediaUrl) {
            $localPath = $this->resolveLocalUploadPathFromUrl($mediaUrl);
            if ($localPath && is_file($localPath)) {
                $response = $this->transport()->postMultipart(
                    $this->botToken,
                    'sendPhoto',
                    [
                        'chat_id' => $chat->chat_id,
                        'caption' => $text,
                        'reply_markup' => json_encode($replyMarkup),
                    ],
                    [
                        'name' => 'photo',
                        'path' => $localPath,
                        'filename' => basename($localPath),
                    ],
                    30
                );

                return $this->extractTelegramMessageId($response);
            }

            try {
                $response = $this->callTelegram('sendPhoto', [
                    'chat_id' => $chat->chat_id,
                    'photo' => $mediaUrl,
                    'caption' => $text,
                    'reply_markup' => json_encode($replyMarkup),
                ]);

                return $this->extractTelegramMessageId($response);
            } catch (\Throwable $e) {
                Log::warning('Telegram showcase photo by URL failed', [
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $response = $this->callTelegram('sendMessage', [
            'chat_id' => $chat->chat_id,
            'text' => $text,
            'reply_markup' => json_encode($replyMarkup),
        ]);

        return $this->extractTelegramMessageId($response);
    }

    /**
     * @return int|null message_id
     */
    private function sendShowcaseVideoForModeration(
        TelegramChat $chat,
        string $text,
        ?string $mediaUrl,
        array $replyMarkup
    ): ?int {
        if ($mediaUrl) {
            $localPath = $this->resolveLocalUploadPathFromUrl($mediaUrl);
            if ($localPath && is_file($localPath)) {
                $response = $this->transport()->postMultipart(
                    $this->botToken,
                    'sendVideo',
                    [
                        'chat_id' => $chat->chat_id,
                        'caption' => $text,
                        'reply_markup' => json_encode($replyMarkup),
                    ],
                    [
                        'name' => 'video',
                        'path' => $localPath,
                        'filename' => basename($localPath),
                    ],
                    60
                );

                return $this->extractTelegramMessageId($response);
            }

            try {
                $response = $this->callTelegram('sendVideo', [
                    'chat_id' => $chat->chat_id,
                    'video' => $mediaUrl,
                    'caption' => $text,
                    'reply_markup' => json_encode($replyMarkup),
                ]);

                return $this->extractTelegramMessageId($response);
            } catch (\Throwable $e) {
                Log::warning('Telegram showcase video by URL failed', [
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $response = $this->callTelegram('sendMessage', [
            'chat_id' => $chat->chat_id,
            'text' => $text,
            'reply_markup' => json_encode($replyMarkup),
        ]);

        return $this->extractTelegramMessageId($response);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function extractTelegramMessageId(array $response): ?int
    {
        $id = $response['result']['message_id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    private function buildShowcaseUrl(int $id): string
    {
        $base = config('app.frontend_url') ?? config('app.url');
        $base = rtrim($base ?? 'https://watchapps.ru', '/');

        return $base.'/showcases/'.$id;
    }

    private function sendVideoToChat(
        TelegramChat $chat,
        string $text,
        ?string $videoUrl,
        bool $useHtml = true,
        ?array $replyMarkup = null
    ): bool {
        if (! $this->isEnabled()) {
            return false;
        }

        if ($videoUrl) {
            $localPath = $this->resolveLocalUploadPathFromUrl($videoUrl);
            if ($localPath && is_file($localPath)) {
                if ($this->sendVideoFromLocalFile($chat, $text, $videoUrl, $useHtml, $replyMarkup)) {
                    return true;
                }
            }

            try {
                $payload = [
                    'chat_id' => $chat->chat_id,
                    'video' => $videoUrl,
                    'caption' => $text,
                ];
                if ($useHtml) {
                    $payload['parse_mode'] = 'HTML';
                }
                if ($replyMarkup !== null) {
                    $payload['reply_markup'] = json_encode($replyMarkup);
                }
                $this->callTelegram('sendVideo', $payload);

                return true;
            } catch (\Throwable $e) {
                Log::warning('Telegram sendVideo by URL failed', [
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
                if ($this->sendVideoFromLocalFile($chat, $text, $videoUrl, $useHtml, $replyMarkup)) {
                    return true;
                }
            }
        }

        try {
            $this->sendTextOnly($chat, $text, $useHtml, $replyMarkup);

            return true;
        } catch (\Throwable $e) {
            Log::error('Failed to send Telegram video/text message', [
                'chat_id' => $chat->chat_id,
                'error' => $e->getMessage(),
            ]);
        }

        return false;
    }

    private function sendVideoFromLocalFile(
        TelegramChat $chat,
        string $caption,
        string $videoUrl,
        bool $useHtml,
        ?array $replyMarkup = null
    ): bool {
        $localPath = $this->resolveLocalUploadPathFromUrl($videoUrl);
        if (! $localPath || ! is_file($localPath)) {
            return false;
        }

        try {
            $payload = [
                'chat_id' => $chat->chat_id,
                'caption' => $caption,
            ];
            if ($useHtml) {
                $payload['parse_mode'] = 'HTML';
            }
            if ($replyMarkup !== null) {
                $payload['reply_markup'] = json_encode($replyMarkup);
            }

            $this->transport()->postMultipart(
                $this->botToken,
                'sendVideo',
                $payload,
                [
                    'name' => 'video',
                    'path' => $localPath,
                    'filename' => basename($localPath),
                ],
                60
            );

            return true;
        } catch (\Throwable $e) {
            Log::warning('Telegram local video send failed', [
                'chat_id' => $chat->chat_id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function appendModerationResultToMessage(
        TelegramChat $chat,
        int $messageId,
        array $message,
        string $statusLine
    ): void {
        try {
            $caption = (string) ($message['caption'] ?? $message['text'] ?? '');
            $newCaption = $caption.$statusLine;

            if (isset($message['caption']) || isset($message['photo']) || isset($message['video'])) {
                $this->callTelegram('editMessageCaption', [
                    'chat_id' => $chat->chat_id,
                    'message_id' => $messageId,
                    'caption' => mb_substr($newCaption, 0, 1024),
                    'reply_markup' => json_encode(['inline_keyboard' => []]),
                ]);
            } else {
                $this->callTelegram('editMessageText', [
                    'chat_id' => $chat->chat_id,
                    'message_id' => $messageId,
                    'text' => mb_substr($newCaption, 0, 4096),
                    'reply_markup' => json_encode(['inline_keyboard' => []]),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Telegram edit moderation message failed', [
                'chat_id' => $chat->chat_id,
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);
            try {
                $this->callTelegram('editMessageReplyMarkup', [
                    'chat_id' => $chat->chat_id,
                    'message_id' => $messageId,
                    'reply_markup' => json_encode(['inline_keyboard' => []]),
                ]);
            } catch (\Throwable $inner) {
                // ignore
            }
        }
    }

    /**
     * Отправка в чат по тому же принципу, что автопосты в VK:
     * 1) Сначала с локального файла (если URL ведёт на наш storage).
     * 2) Иначе отправка фото по URL.
     * Без картинки не отправляем — только полный пост с фото.
     */
    private function sendToChat(TelegramChat $chat, string $text, ?string $imageUrl = null, bool $useHtml = true, ?array $replyMarkup = null): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        if ($imageUrl) {
            // 1) Как в VK: сначала локальный файл (multipart) — Telegram часто не может скачать наш URL.
            $localPath = $this->resolveLocalUploadPathFromUrl($imageUrl);
            if ($localPath && is_file($localPath)) {
                for ($attempt = 1; $attempt <= 3; $attempt++) {
                    try {
                        if ($this->sendPhotoFromLocalFile($chat, $text, $imageUrl, $useHtml, $replyMarkup)) {
                            return true;
                        }
                    } catch (\Throwable $e) {
                        Log::warning('Telegram send from local file failed, retrying', [
                            'chat_id' => $chat->chat_id,
                            'attempt' => $attempt,
                            'error' => $e->getMessage(),
                        ]);
                        if ($attempt < 3 && $this->transport()->isConnectionError($e) && ! app()->environment('testing')) {
                            usleep(500_000 * $attempt);

                            continue;
                        }
                    }
                }
            }
            // 2) Отправка фото по URL (часто падает: failed to get HTTP URL content)
            try {
                $payload = [
                    'chat_id' => $chat->chat_id,
                    'photo' => $imageUrl,
                    'caption' => $text,
                ];
                if ($useHtml) {
                    $payload['parse_mode'] = 'HTML';
                }
                if ($replyMarkup !== null) {
                    $payload['reply_markup'] = json_encode($replyMarkup);
                }
                $this->callTelegram('sendPhoto', $payload);

                return true;
            } catch (\Throwable $e) {
                if ($this->isPhotoUrlContentError($e) && $this->sendPhotoFromLocalFile($chat, $text, $imageUrl, $useHtml, $replyMarkup)) {
                    return true;
                }
                Log::error('Failed to send Telegram message with photo', [
                    'chat_id' => $chat->chat_id,
                    'image_url' => $imageUrl,
                    'error' => $e->getMessage(),
                ]);
                if (str_contains($e->getMessage(), 'Forbidden')) {
                    $this->deactivateChat($chat->chat_id);
                }
                if ($this->isConnectionError($e)) {
                    throw $e;
                }
            }

            // Ещё одна попытка multipart перед text-only — иначе канал остаётся без картинки.
            if ($this->sendPhotoFromLocalFile($chat, $text, $imageUrl, $useHtml, $replyMarkup)) {
                return true;
            }

            Log::warning('Telegram photo send failed, falling back to text-only', [
                'chat_id' => $chat->chat_id,
                'image_url' => $imageUrl,
            ]);
        }

        try {
            $this->sendTextOnly($chat, $text, $useHtml, $replyMarkup);

            return true;
        } catch (\Throwable $e) {
            Log::error('Failed to send Telegram message', [
                'chat_id' => $chat->chat_id,
                'error' => $e->getMessage(),
            ]);
            if (str_contains($e->getMessage(), 'Forbidden')) {
                $this->deactivateChat($chat->chat_id);
            }
            if ($this->isConnectionError($e)) {
                throw $e;
            }
        }

        return false;
    }

    public function probe(): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        return $this->transport()->probe($this->botToken);
    }

    /**
     * Проверяет и при необходимости заново ставит webhook.
     *
     * @param  list<string>  $allowedUpdates
     */
    public function ensureWebhook(string $url, array $allowedUpdates = ['message']): bool
    {
        if (! $this->isEnabled() || $url === '') {
            return false;
        }

        $info = $this->callTelegram('getWebhookInfo', []);
        $result = is_array($info['result'] ?? null) ? $info['result'] : [];
        $current = (string) ($result['url'] ?? '');
        $pending = (int) ($result['pending_update_count'] ?? 0);

        if ($current === $url && $pending < 50) {
            return true;
        }

        $this->callTelegram('setWebhook', [
            'url' => $url,
            'allowed_updates' => json_encode(array_values($allowedUpdates)),
        ]);

        Log::info('Telegram webhook restored', [
            'bot_type' => $this->botType,
            'url' => $url,
            'previous_url' => $current,
            'pending_update_count' => $pending,
        ]);

        return true;
    }

    private function isConnectionError(\Throwable $e): bool
    {
        return $this->transport()->isConnectionError($e);
    }

    private function transport(): TelegramApiTransport
    {
        return app(TelegramApiTransport::class);
    }

    private function sendTextOnly(TelegramChat $chat, string $text, bool $useHtml = true, ?array $replyMarkup = null): void
    {
        $payload = [
            'chat_id' => $chat->chat_id,
            'text' => $text,
            'disable_web_page_preview' => false,
        ];
        if ($useHtml) {
            $payload['parse_mode'] = 'HTML';
        }
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = json_encode($replyMarkup);
        }
        $this->callTelegram('sendMessage', $payload);
    }

    private function isPhotoUrlContentError(\Throwable $e): bool
    {
        $message = mb_strtolower($e->getMessage());

        return str_contains($message, 'failed to get http url content')
            || str_contains($message, 'wrong type of the web page content');
    }

    private function sendPhotoFromLocalFile(
        TelegramChat $chat,
        string $caption,
        string $imageUrl,
        bool $useHtml,
        ?array $replyMarkup = null
    ): bool {
        $localPath = $this->resolveLocalUploadPathFromUrl($imageUrl);
        if (! $localPath || ! is_file($localPath)) {
            return false;
        }

        try {
            $payload = [
                'chat_id' => $chat->chat_id,
                'caption' => $caption,
            ];
            if ($useHtml) {
                $payload['parse_mode'] = 'HTML';
            }
            if ($replyMarkup !== null) {
                $payload['reply_markup'] = json_encode($replyMarkup);
            }

            $this->transport()->postMultipart(
                $this->botToken,
                'sendPhoto',
                $payload,
                [
                    'name' => 'photo',
                    'path' => $localPath,
                    'filename' => basename($localPath),
                ],
                30
            );

            Log::info('Telegram image sent from local file fallback', [
                'chat_id' => $chat->chat_id,
                'source_url' => $imageUrl,
                'local_file' => $localPath,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Telegram local image fallback failed', [
                'chat_id' => $chat->chat_id,
                'source_url' => $imageUrl,
                'local_file' => $localPath,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function resolveLocalUploadPathFromUrl(string $imageUrl): ?string
    {
        $path = parse_url($imageUrl, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return null;
        }

        $path = '/'.ltrim($path, '/');
        $prefix = '/storage/uploads/';
        if (! str_starts_with($path, $prefix)) {
            return null;
        }

        $relative = rawurldecode(substr($path, strlen($prefix)));
        if ($relative === '' || str_contains($relative, '..')) {
            return null;
        }

        $localPath = Storage::disk('public')->path('uploads/'.$relative);

        return is_file($localPath) ? $localPath : null;
    }

    private function getTelegramApiBaseUrl(): string
    {
        return rtrim(config('services.telegram.api_base_url', 'https://api.telegram.org'), '/');
    }

    /**
     * Публичный вызов Bot API (для polling getUpdates / deleteWebhook).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function callApi(string $method, array $payload = []): array
    {
        return $this->callTelegram($method, $payload);
    }

    private function callTelegram(string $method, array $payload): array
    {
        return $this->transport()->post($this->botToken, $method, $payload);
    }

    /**
     * Рассылка поста о новой подборке «Выбор редакции» во все активные чаты бота.
     * Пост: картинка баннера, текст о новой подборке, кнопка «Посмотреть».
     */
    public function broadcastBanner(string $title, string $bannerSlug, ?string $imageUrl): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $bannerUrl = $this->buildBannerUrl($bannerSlug);
        $text = "✨ Новая подборка добавлена\n\n".($title ?: 'Выбор редакции');
        $replyMarkup = [
            'inline_keyboard' => [
                [['text' => 'Посмотреть', 'url' => $bannerUrl]],
            ],
        ];

        $chats = TelegramChat::where('is_active', true)
            ->where('bot_type', $this->botType)
            ->get();
        $chats->each(function (TelegramChat $chat) use ($text, $imageUrl, $replyMarkup) {
            $this->sendToChat($chat, $text, $imageUrl, true, $replyMarkup);
        });
    }

    private function buildBannerUrl(string $slug): string
    {
        $base = config('app.frontend_url') ?? config('app.url');
        $base = rtrim($base ?? 'https://watchapps.ru', '/');

        return $base.'/banner/'.ltrim($slug, '/');
    }

    private function buildWatchfaceUrl(string $slug): string
    {
        $base = config('app.frontend_url') ?? config('app.url');
        $base = rtrim($base ?? 'https://watchapps.ru', '/');

        return $base.'/watchface/'.ltrim($slug, '/');
    }

    private function buildDeveloperUrl(int $developerId): string
    {
        $base = config('app.frontend_url') ?? config('app.url');
        $base = rtrim($base ?? 'https://watchapps.ru', '/');

        return $base.'/developer/'.$developerId;
    }

    private function normalizeUsername(?string $username): ?string
    {
        if (! $username) {
            return null;
        }

        $username = ltrim(trim($username), '@');
        if ($username === '') {
            return null;
        }

        return '@'.$username;
    }

    private function formatCurrency(float $amount): string
    {
        return number_format($amount, 2, '.', ' ').' ₽';
    }
}
