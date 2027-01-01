<?php

namespace App\Services;

use App\Models\BannerApplicationModerationMessage;
use App\Models\BannerWatchfaceApplication;
use App\Models\BonusLedger;
use App\Models\MaxChat;
use App\Models\ReviewComplaintModerationMessage;
use App\Models\Showcase;
use App\Models\ShowcaseModerationMessage;
use App\Models\User;
use App\Models\UserRole;
use App\Models\VipSubscription;
use App\Models\WatchfaceRatingComplaint;
use App\Models\WatchfaceSale;
use App\Support\ReviewComplaintNotice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

use function e;

class MaxBotService
{
    public function __construct(private string $botToken = '', private string $botType = 'broadcast')
    {
        if ($botToken !== '') {
            $this->botToken = $botToken;

            return;
        }

        $this->botToken = $botType === 'sales'
            ? (string) (config('services.max.sales_bot_token') ?? '')
            : (string) (config('services.max.bot_token') ?? '');
    }

    public function isEnabled(): bool
    {
        return ! empty($this->botToken);
    }

    public function registerChat(array $payload): ?MaxChat
    {
        if (! $this->isEnabled()) {
            return null;
        }

        // Структура может отличаться в зависимости от типа события
        // Для MAX: chatId может быть в payload['chat']['id'] или payload['chatId']
        $chatId = $payload['chat']['id'] ?? $payload['chatId'] ?? null;
        if (! $chatId) {
            return null;
        }

        $chatData = $payload['chat'] ?? [];
        $from = $payload['from'] ?? $payload['user'] ?? null;
        $username = $chatData['username'] ?? $from['username'] ?? null;
        $title = $chatData['title'] ?? $chatData['name'] ?? ($chatData['first_name'] ?? null);
        $type = $chatData['type'] ?? ($chatData['isChannel'] ? 'channel' : 'group');

        return MaxChat::updateOrCreate(
            ['chat_id' => (string) $chatId, 'bot_type' => $this->botType],
            [
                'bot_type' => $this->botType,
                'type' => $type,
                'title' => $title,
                'username' => $this->normalizeUsername($username),
                'is_active' => true,
                'meta' => [
                    'raw' => $chatData,
                    'from_id' => $from['id'] ?? null,
                ],
            ]
        );
    }

    /**
     * Получить список всех групповых чатов, в которые добавлен бот
     * Согласно документации: GET /chats
     */
    public function getChats(): array
    {
        if (! $this->isEnabled()) {
            return [];
        }

        try {
            $response = $this->callMaxApi('GET', '/chats');

            return $response['chats'] ?? $response['data'] ?? [];
        } catch (\Throwable $e) {
            Log::error('Failed to get MAX chats', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Синхронизировать список чатов из MAX API с базой данных
     */
    public function syncChats(): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $chats = $this->getChats();
        $activeChatIds = [];

        foreach ($chats as $chatData) {
            // MAX API возвращает чаты в формате: ['chat_id' => ..., 'type' => ..., 'title' => ...]
            // Нужно преобразовать в формат, который ожидает registerChat
            $chatId = $chatData['chat_id'] ?? $chatData['id'] ?? null;
            if (! $chatId) {
                continue;
            }

            $activeChatIds[] = (string) $chatId;

            // Преобразуем структуру для registerChat
            $payload = [
                'chat' => [
                    'id' => $chatId,
                    'type' => $chatData['type'] ?? 'group',
                    'title' => $chatData['title'] ?? null,
                    'username' => $chatData['username'] ?? null,
                ],
            ];

            $this->registerChat($payload);
        }

        // Деактивируем чаты, которые больше не существуют в MAX
        MaxChat::where('bot_type', $this->botType)
            ->whereNotIn('chat_id', $activeChatIds)
            ->update(['is_active' => false]);

        Log::info('MAX chats synced', [
            'active_chats' => count($activeChatIds),
            'bot_type' => $this->botType,
        ]);
    }

    public function deactivateChat(string $chatId): void
    {
        MaxChat::where('chat_id', $chatId)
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

        $chats = MaxChat::where('is_active', true)
            ->where('bot_type', $this->botType)
            ->get();

        if ($chats->isEmpty()) {
            Log::warning('No active MAX chats for broadcast', [
                'bot_type' => $this->botType,
                'type' => $type,
            ]);

            return;
        }

        Log::info('Broadcasting to MAX chats', [
            'chats_count' => $chats->count(),
            'type' => $type,
            'has_image' => ! empty($imageUrl),
            'image_url' => $imageUrl,
        ]);

        $videoToken = $animationPath ? $this->uploadVideoTokenFromLocal($animationPath) : null;
        $imageToken = null;
        if (! $videoToken && $imageUrl) {
            $imageToken = $this->uploadImageTokenFromUrl($imageUrl);
            if (! $imageToken) {
                Log::warning('MAX image upload failed before broadcast, chats will get text-only', [
                    'type' => $type,
                    'image_url' => $imageUrl,
                ]);
            }
        }

        $sentCount = 0;
        $chats->each(function (MaxChat $chat) use ($text, $imageUrl, $watchfaceUrl, $developerUrl, $imageToken, $videoToken, &$sentCount) {
            try {
                if ($this->sendToChat($chat, $text, $imageUrl, $watchfaceUrl, $developerUrl, $imageToken, $videoToken)) {
                    $sentCount++;
                }
            } catch (\Throwable $e) {
                Log::error('MAX broadcast skipped chat after error', [
                    'chat_id' => $chat->chat_id,
                    'type' => $type,
                    'error' => $e->getMessage(),
                ]);
            }
        });

        Log::info('MAX broadcast completed', [
            'type' => $type,
            'chats_count' => $chats->count(),
            'sent_count' => $sentCount,
        ]);
    }

    /**
     * Рассылка поста о новой подборке «Выбор редакции» во все активные чаты.
     * Пост: картинка баннера, текст о новой подборке, кнопка «Посмотреть».
     */
    public function broadcastBanner(string $title, string $bannerSlug, ?string $imageUrl): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $bannerUrl = $this->buildBannerUrl($bannerSlug);
        $text = "✨ Новая подборка добавлена\n\n".($title ?: 'Выбор редакции');

        $chats = MaxChat::where('is_active', true)
            ->where('bot_type', $this->botType)
            ->get();

        if ($chats->isEmpty()) {
            Log::warning('No active MAX chats for banner broadcast', ['bot_type' => $this->botType]);

            return;
        }

        Log::info('Broadcasting banner to MAX chats', ['chats_count' => $chats->count()]);

        $chats->each(function (MaxChat $chat) use ($text, $imageUrl, $bannerUrl) {
            $this->sendToChatWithSingleLinkButton($chat, $text, $imageUrl, 'Посмотреть', $bannerUrl);
        });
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

        $chats = MaxChat::where('is_active', true)
            ->where('bot_type', $this->botType)
            ->get();

        if ($chats->isEmpty()) {
            Log::warning('No active MAX chats for best watchface broadcast', ['bot_type' => $this->botType]);

            return;
        }

        Log::info('Broadcasting best watchface to MAX chats', [
            'chats_count' => $chats->count(),
            'period_type' => $periodType,
        ]);

        $videoToken = $animationPath ? $this->uploadVideoTokenFromLocal($animationPath) : null;
        $chats->each(function (MaxChat $chat) use ($text, $imageUrl, $watchfaceUrl, $developerUrl, $videoToken) {
            $this->sendToChat($chat, $text, $imageUrl, $watchfaceUrl, $developerUrl, null, $videoToken);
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

        $chats = MaxChat::where('is_active', true)
            ->where('bot_type', $this->botType)
            ->get();

        if ($chats->isEmpty()) {
            Log::warning('No active MAX chats for editor choice broadcast', ['bot_type' => $this->botType]);

            return;
        }

        Log::info('Broadcasting editor choice to MAX chats', [
            'chats_count' => $chats->count(),
            'campaign_id' => $campaignId,
        ]);

        $videoToken = $animationPath ? $this->uploadVideoTokenFromLocal($animationPath) : null;
        $chats->each(function (MaxChat $chat) use ($text, $imageUrl, $watchfaceUrl, $developerUrl, $videoToken) {
            $this->sendToChat($chat, $text, $imageUrl, $watchfaceUrl, $developerUrl, null, $videoToken);
        });
    }

    public function sendTestMessage(string $text, ?string $imageUrl = null): void
    {
        if (! $this->isEnabled()) {
            throw new \RuntimeException('MAX bot token is not configured');
        }

        $chats = MaxChat::where('is_active', true)
            ->where('bot_type', $this->botType)
            ->get();
        if ($chats->isEmpty()) {
            throw new \RuntimeException('Нет активных MAX чатов');
        }

        $chats->each(fn (MaxChat $chat) => $this->sendToChat($chat, $text, $imageUrl));
    }

    public function sendDirectMessage(MaxChat $chat, string $text, ?string $imageUrl = null): bool
    {
        return $this->sendToChat($chat, $text, $imageUrl);
    }

    /**
     * Сообщение в чат с кнопками-ссылками (бот отчётов и рассылка).
     *
     * @param  array<int, array{text: string, url: string}>  $buttons
     */
    public function sendDirectMessageWithLinks(MaxChat $chat, string $text, ?string $imageUrl = null, array $buttons = []): bool
    {
        if ($buttons === []) {
            return $this->sendToChat($chat, $text, $imageUrl);
        }

        $this->sendToChatWithLinkButtons($chat, $text, $imageUrl, $buttons);

        return true;
    }

    /**
     * Рассылка произвольного анонса во все активные broadcast-чаты MAX
     * (картинка + кнопки-ссылки).
     *
     * @param  array<int, array{text: string, url: string}>  $buttons
     */
    public function broadcastAnnouncement(string $text, ?string $imageUrl, array $buttons = []): int
    {
        if (! $this->isEnabled()) {
            return 0;
        }

        $chats = MaxChat::where('is_active', true)
            ->where('bot_type', $this->botType)
            ->get();

        if ($chats->isEmpty()) {
            Log::warning('No active MAX chats for announcement broadcast', [
                'bot_type' => $this->botType,
            ]);

            return 0;
        }

        $sent = 0;
        foreach ($chats as $chat) {
            try {
                $this->sendToChatWithLinkButtons($chat, $text, $imageUrl, $buttons);
                $sent++;
            } catch (\Throwable $e) {
                Log::error('MAX announcement failed', [
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    public function linkDeveloperByUsername(?string $username, MaxChat $chat): ?User
    {
        $normalized = $this->normalizeMaxProfileLink($username);
        if (! $normalized) {
            return null;
        }

        $developer = User::whereRaw('LOWER(max_username) = ?', [strtolower($normalized)])->first();
        if (! $developer) {
            return null;
        }

        $this->linkDeveloper($developer, $chat);

        return $developer;
    }

    /**
     * Нормализует ссылку профиля MAX (https://max.ru/u/...).
     */
    public function normalizeMaxProfileLink(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('#(?:https?://)?(?:www\.)?max\.ru/u/([A-Za-z0-9_-]+)#i', $value, $matches)) {
            return 'https://max.ru/u/'.$matches[1];
        }

        if (preg_match('#^[A-Za-z0-9_-]{16,}$#', $value)) {
            return 'https://max.ru/u/'.$value;
        }

        return null;
    }

    public function linkDeveloper(User $developer, MaxChat $chat): void
    {
        $chat->developer_id = $developer->id;
        $chat->developer_confirmed_at = now();
        $chat->sales_reports_enabled = true;
        $chat->is_active = true;
        $chat->save();

        MaxChat::where('developer_id', $developer->id)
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

        if ($sale->developer_max_notified_at) {
            return true;
        }

        if (! empty($sale->order_id)) {
            $alreadyNotified = WatchfaceSale::query()
                ->where('order_id', $sale->order_id)
                ->whereNotNull('developer_max_notified_at')
                ->where('id', '!=', $sale->id)
                ->exists();

            if ($alreadyNotified) {
                WatchfaceSale::query()
                    ->whereKey($sale->id)
                    ->whereNull('developer_max_notified_at')
                    ->update(['developer_max_notified_at' => now()]);
                $sale->developer_max_notified_at = now();

                return true;
            }
        }

        $chat = MaxChat::where('developer_id', $sale->developer_id)
            ->where('bot_type', $this->botType)
            ->where('sales_reports_enabled', true)
            ->where('is_active', true)
            ->orderByDesc('developer_confirmed_at')
            ->first();

        if (! $chat) {
            return false;
        }

        $lock = Cache::lock('max_sale_notify_'.$sale->id, 120);
        if (! $lock->get()) {
            return false;
        }

        try {
            $fresh = WatchfaceSale::query()->with('watchface')->find($sale->id);
            if (! $fresh || $fresh->developer_max_notified_at) {
                return (bool) $fresh?->developer_max_notified_at;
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

            $ok = $this->sendDirectMessage($chat, $text);
            if (! $ok) {
                Log::warning('MAX sale notify failed (no throw)', [
                    'sale_id' => $fresh->id,
                    'chat_id' => $chat->chat_id,
                ]);

                return false;
            }

            WatchfaceSale::query()
                ->whereKey($fresh->id)
                ->whereNull('developer_max_notified_at')
                ->update(['developer_max_notified_at' => now()]);
            $sale->developer_max_notified_at = now();

            return true;
        } catch (\Throwable $e) {
            Log::error('MAX sale notify failed', [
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

        $chat = MaxChat::where('developer_id', $developer->id)
            ->where('bot_type', $this->botType)
            ->where('sales_reports_enabled', true)
            ->where('is_active', true)
            ->orderByDesc('developer_confirmed_at')
            ->first();

        if (! $chat) {
            return false;
        }

        $text = \App\Support\DeveloperRevenuePayoutMessage::build($monthKey);

        return $this->sendDirectMessage($chat, $text);
    }

    /**
     * Текст разработчику в бот отчётов.
     */
    public function notifyDeveloperSalesMessage(User $developer, string $text): bool
    {
        if (! $this->isEnabled() || trim($text) === '') {
            return false;
        }

        $chat = MaxChat::where('developer_id', $developer->id)
            ->where('bot_type', $this->botType)
            ->where('sales_reports_enabled', true)
            ->where('is_active', true)
            ->orderByDesc('developer_confirmed_at')
            ->first();

        if (! $chat) {
            return false;
        }

        return $this->sendDirectMessage($chat, $text);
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

        $chats = MaxChat::query()
            ->where('bot_type', $this->botType)
            ->where('is_active', true)
            ->where('sales_reports_enabled', true)
            ->whereIn('developer_id', $developerIds)
            ->whereIn('developer_id', User::query()->whereNull('developer_banned_at')->select('id'))
            ->get();

        $sent = 0;
        foreach ($chats as $chat) {
            try {
                if ($this->sendDirectMessage($chat, $text)) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                Log::warning('Banner applications open MAX notify failed', [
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

        if (! $sub->claimMaxNotification($orderId)) {
            return;
        }

        $adminIds = UserRole::query()
            ->where('role', 'admin')
            ->pluck('user_id');

        if ($adminIds->isEmpty()) {
            Log::warning('VIP MAX notify: no admin users');

            return;
        }

        $chats = MaxChat::query()
            ->where('bot_type', $this->botType)
            ->where('is_active', true)
            ->where('sales_reports_enabled', true)
            ->whereIn('developer_id', $adminIds)
            ->get();

        if ($chats->isEmpty()) {
            Log::warning('VIP MAX notify: no admin sales chats', [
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

        $chats->each(function (MaxChat $chat) use ($text) {
            $this->sendDirectMessage($chat, $text);
        });
    }

    /**
     * Уведомление админам о новом обзоре на модерацию (фото/видео + callback-кнопки).
     */
    public function notifyShowcaseModeration(Showcase $showcase): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $showcase->loadMissing(['user:id,name,email', 'watchface:id,title,slug', 'upload']);

        $chats = $this->adminSalesChats();
        if ($chats->isEmpty()) {
            Log::warning('Showcase MAX notify: no admin sales chats', [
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
        if ($showcase->isVideo()) {
            $lines[] = 'Тип: видео';
        }
        $lines[] = 'Карточка: '.$showcaseUrl;
        $text = implode("\n", $lines);

        $buttons = [
            [
                ['type' => 'callback', 'text' => 'Одобрить', 'payload' => 'showcase:approve:'.$showcase->id],
                ['type' => 'callback', 'text' => 'Отклонить', 'payload' => 'showcase:reject:'.$showcase->id],
            ],
        ];

        $media = $this->resolveShowcaseMediaAttachment($showcase);

        foreach ($chats as $chat) {
            try {
                $messageId = $this->sendToChatWithCallbackButtons(
                    $chat,
                    $text,
                    $media['url'] ?? null,
                    $buttons,
                    $media['type'] ?? 'image',
                    $media['local_path'] ?? null
                );
                if ($messageId) {
                    ShowcaseModerationMessage::create([
                        'showcase_id' => $showcase->id,
                        'channel' => 'max',
                        'chat_id' => (string) $chat->chat_id,
                        'message_id' => $messageId,
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Showcase MAX notify failed for chat', [
                    'showcase_id' => $showcase->id,
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Обработка message_callback модерации обзоров.
     *
     * @return array{ok:bool,message:string}
     */
    public function handleShowcaseCallback(array $update): array
    {
        $callback = is_array($update['callback'] ?? null) ? $update['callback'] : [];
        $payload = (string) ($callback['payload'] ?? $update['payload'] ?? '');
        $callbackId = (string) ($callback['callback_id'] ?? $callback['callbackId'] ?? '');
        $message = is_array($update['message'] ?? null) ? $update['message'] : [];
        $from = is_array($callback['user'] ?? null)
            ? $callback['user']
            : (is_array($update['user'] ?? null) ? $update['user'] : null);

        if (! preg_match('/^showcase:(approve|reject):(\d+)$/', $payload, $m)) {
            return ['ok' => false, 'message' => 'Неизвестная команда'];
        }

        $action = $m[1];
        $showcaseId = (int) $m[2];

        $chatPayload = $this->extractChatPayloadFromCallback($update, $message, $from);
        $chat = $chatPayload ? $this->registerChat($chatPayload) : null;

        if (! $chat || ! $this->isAdminSalesChat($chat)) {
            Log::warning('Showcase MAX callback: not admin sales chat', [
                'chat_id' => $chat?->chat_id,
                'developer_id' => $chat?->developer_id,
                'payload' => $payload,
            ]);
            $this->answerCallback($callbackId, 'Недостаточно прав');

            return ['ok' => false, 'message' => 'Недостаточно прав'];
        }

        Log::info('Showcase MAX callback moderation', [
            'action' => $action,
            'showcase_id' => $showcaseId,
            'chat_id' => $chat->chat_id,
        ]);

        $showcase = Showcase::find($showcaseId);
        if (! $showcase) {
            $this->answerCallback($callbackId, 'Обзор не найден');

            return ['ok' => false, 'message' => 'Обзор не найден'];
        }

        $moderator = $chat->developer_id ? User::find($chat->developer_id) : null;
        $moderation = app(ShowcaseModerationService::class);

        $result = $action === 'approve'
            ? $moderation->approve($showcase, $moderator)
            : $moderation->reject($showcase, $moderator);

        // Только toast; само сообщение удаляется в ShowcaseModerationService
        $this->answerCallback($callbackId, $result['message']);

        // На случай если запись о сообщении не сохранилась — удаляем по mid из callback
        if ($result['ok']) {
            $mid = $this->extractMessageIdFromMaxMessage($message);
            if ($mid) {
                $this->deleteModerationMessage($mid);
            }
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
            Log::warning('Banner application MAX notify: no admin sales chats', [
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

        $buttons = [
            [
                ['type' => 'callback', 'text' => 'Одобрить', 'payload' => 'banner_app:approve:'.$application->id],
                ['type' => 'callback', 'text' => 'Отклонить', 'payload' => 'banner_app:reject:'.$application->id],
            ],
        ];

        $mediaUrl = $this->resolveWatchfacePreviewUrlForBannerApp($application);

        foreach ($chats as $chat) {
            try {
                $messageId = $this->sendToChatWithCallbackButtons(
                    $chat,
                    $text,
                    $mediaUrl,
                    $buttons,
                    'image',
                    null
                );
                if ($messageId) {
                    BannerApplicationModerationMessage::create([
                        'application_id' => $application->id,
                        'channel' => 'max',
                        'chat_id' => (string) $chat->chat_id,
                        'message_id' => $messageId,
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Banner application MAX notify failed for chat', [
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
    public function handleBannerApplicationCallback(array $update): array
    {
        $callback = is_array($update['callback'] ?? null) ? $update['callback'] : [];
        $payload = (string) ($callback['payload'] ?? $update['payload'] ?? '');
        $callbackId = (string) ($callback['callback_id'] ?? $callback['callbackId'] ?? '');
        $message = is_array($update['message'] ?? null) ? $update['message'] : [];
        $from = is_array($callback['user'] ?? null)
            ? $callback['user']
            : (is_array($update['user'] ?? null) ? $update['user'] : null);

        if (! preg_match('/^banner_app:(approve|reject):(\d+)$/', $payload, $m)) {
            return ['ok' => false, 'message' => 'Неизвестная команда'];
        }

        $action = $m[1];
        $applicationId = (int) $m[2];

        $chatPayload = $this->extractChatPayloadFromCallback($update, $message, $from);
        $chat = $chatPayload ? $this->registerChat($chatPayload) : null;

        if (! $chat || ! $this->isAdminSalesChat($chat)) {
            Log::warning('Banner application MAX callback: not admin sales chat', [
                'chat_id' => $chat?->chat_id,
                'developer_id' => $chat?->developer_id,
                'payload' => $payload,
            ]);
            $this->answerCallback($callbackId, 'Недостаточно прав');

            return ['ok' => false, 'message' => 'Недостаточно прав'];
        }

        $application = BannerWatchfaceApplication::find($applicationId);
        if (! $application) {
            $this->answerCallback($callbackId, 'Заявка не найдена');

            return ['ok' => false, 'message' => 'Заявка не найдена'];
        }

        $moderator = $chat->developer_id ? User::find($chat->developer_id) : null;
        $moderation = app(BannerApplicationModerationService::class);

        $result = $action === 'approve'
            ? $moderation->approve($application, $moderator)
            : $moderation->reject($application, $moderator);

        $this->answerCallback($callbackId, $result['message']);

        if ($result['ok']) {
            $mid = $this->extractMessageIdFromMaxMessage($message);
            if ($mid) {
                $this->deleteModerationMessage($mid);
            }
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
            Log::warning('Review complaint MAX notify: no admin sales chats', [
                'complaint_id' => $complaint->id,
            ]);

            return;
        }

        $text = ReviewComplaintNotice::adminText($complaint);
        $buttons = [
            [
                ['type' => 'callback', 'text' => 'Удалить отзыв', 'payload' => 'review_complaint:approve:'.$complaint->id],
                ['type' => 'callback', 'text' => 'Оставить отзыв', 'payload' => 'review_complaint:reject:'.$complaint->id],
            ],
        ];

        foreach ($chats as $chat) {
            try {
                $messageId = $this->sendToChatWithCallbackButtons($chat, $text, null, $buttons);
                if ($messageId) {
                    ReviewComplaintModerationMessage::create([
                        'complaint_id' => $complaint->id,
                        'channel' => 'max',
                        'chat_id' => (string) $chat->chat_id,
                        'message_id' => $messageId,
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Review complaint MAX notify failed for chat', [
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
    public function handleReviewComplaintCallback(array $update): array
    {
        $callback = is_array($update['callback'] ?? null) ? $update['callback'] : [];
        $payload = (string) ($callback['payload'] ?? $update['payload'] ?? '');
        $callbackId = (string) ($callback['callback_id'] ?? $callback['callbackId'] ?? '');
        $message = is_array($update['message'] ?? null) ? $update['message'] : [];
        $from = is_array($callback['user'] ?? null)
            ? $callback['user']
            : (is_array($update['user'] ?? null) ? $update['user'] : null);

        if (! preg_match('/^review_complaint:(approve|reject):(\d+)$/', $payload, $m)) {
            return ['ok' => false, 'message' => 'Неизвестная команда'];
        }

        $chatPayload = $this->extractChatPayloadFromCallback($update, $message, $from);
        $chat = $chatPayload ? $this->registerChat($chatPayload) : null;

        if (! $chat || ! $this->isAdminSalesChat($chat)) {
            $this->answerCallback($callbackId, 'Недостаточно прав');

            return ['ok' => false, 'message' => 'Недостаточно прав'];
        }

        $complaint = WatchfaceRatingComplaint::find((int) $m[2]);
        if (! $complaint) {
            $this->answerCallback($callbackId, 'Жалоба не найдена');

            return ['ok' => false, 'message' => 'Жалоба не найдена'];
        }

        $moderator = $chat->developer_id ? User::find($chat->developer_id) : null;
        $moderation = app(ReviewComplaintModerationService::class);
        $result = $m[1] === 'approve'
            ? $moderation->approve($complaint, $moderator)
            : $moderation->reject($complaint, $moderator);

        $this->answerCallback($callbackId, $result['message']);

        if ($result['ok']) {
            $mid = $this->extractMessageIdFromMaxMessage($message);
            if ($mid) {
                $this->deleteModerationMessage($mid);
            }
        }

        return $result;
    }

    private function resolveWatchfacePreviewUrlForBannerApp(BannerWatchfaceApplication $application): ?string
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

    public function deleteModerationMessage(string $messageId): void
    {
        if (! $this->isEnabled() || $messageId === '') {
            return;
        }

        try {
            $this->callMaxApi('DELETE', '/messages', [], [
                'message_id' => $messageId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('MAX deleteMessage failed', [
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Ответ на callback-кнопку MAX (POST /answers).
     */
    public function answerCallback(string $callbackId, string $notification = '', ?array $message = null): void
    {
        if (! $this->isEnabled() || $callbackId === '') {
            return;
        }

        try {
            $body = [];
            if ($notification !== '') {
                $body['notification'] = mb_substr($notification, 0, 200);
            }
            if ($message !== null) {
                $body['message'] = $message;
            }
            if ($body === []) {
                $body['notification'] = 'OK';
            }

            $this->callMaxApi('POST', '/answers', $body, [
                'callback_id' => $callbackId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('MAX answerCallback failed', [
                'callback_id' => $callbackId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function ensureWebhook(string $url, array $updateTypes = ['message_created', 'bot_started', 'bot_stopped', 'bot_removed']): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        // message_callback нужен для кнопок модерации обзоров на sales-боте
        if ($this->botType === 'sales' && ! in_array('message_callback', $updateTypes, true)) {
            $updateTypes[] = 'message_callback';
        }

        $apiUrl = $this->getApiUrl();
        $response = Http::timeout(10)
            ->withHeaders([
                'Authorization' => $this->botToken,
                'Content-Type' => 'application/json',
            ])
            ->post(rtrim($apiUrl, '/').'/subscriptions', [
                'url' => $url,
                'update_types' => $updateTypes,
            ]);

        if (! $response->successful()) {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Authorization' => $this->botToken,
                    'Content-Type' => 'application/json',
                ])
                ->post(rtrim($apiUrl, '/').'/subscriptions', [
                    'url' => $url,
                    'updateTypes' => $updateTypes,
                ]);
        }

        if (! $response->successful()) {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Authorization' => $this->botToken,
                    'Content-Type' => 'application/json',
                ])
                ->post(rtrim($apiUrl, '/').'/subscriptions', [
                    'url' => $url,
                ]);
        }

        return $response->successful();
    }

    /**
     * @param  array<int, array<int, array{type: string, text: string, payload?: string, url?: string}>>  $buttonRows
     * @return string|null mid отправленного сообщения
     */
    private function sendToChatWithCallbackButtons(
        MaxChat $chat,
        string $text,
        ?string $mediaUrl,
        array $buttonRows,
        string $mediaType = 'image',
        ?string $localPath = null
    ): ?string {
        if (! $this->isEnabled()) {
            return null;
        }

        $rawChatId = $chat->chat_id;
        if (is_string($rawChatId) && is_numeric($rawChatId)) {
            $rawChatId = (int) $rawChatId;
        }

        $payload = ['text' => $text];
        $attachments = [];

        if ($mediaType === 'video' && $localPath && is_file($localPath)) {
            $token = $this->uploadVideoTokenFromLocal($localPath);
            if ($token) {
                $attachments[] = [
                    'type' => 'video',
                    'payload' => ['token' => $token],
                ];
            }
        } elseif ($mediaUrl || ($localPath && is_file($localPath))) {
            $token = $this->uploadImageTokenFromUrl($mediaUrl ?: ('file://'.$localPath), $localPath);
            if ($token) {
                $attachments[] = [
                    'type' => 'image',
                    'payload' => ['token' => $token],
                ];
            } elseif ($mediaUrl) {
                $attachments[] = [
                    'type' => 'image',
                    'payload' => ['url' => $mediaUrl],
                ];
            }
        }

        if (($mediaUrl || $localPath) && $attachments === []) {
            Log::warning('MAX showcase moderation: media attachment missing', [
                'chat_id' => $chat->chat_id,
                'media_type' => $mediaType,
                'media_url' => $mediaUrl,
                'local_path' => $localPath,
            ]);
        }

        $rows = [];
        foreach ($buttonRows as $row) {
            $built = [];
            foreach ($row as $button) {
                $type = (string) ($button['type'] ?? '');
                $label = trim((string) ($button['text'] ?? ''));
                if ($label === '' || $type === '') {
                    continue;
                }
                if ($type === 'callback') {
                    $btnPayload = trim((string) ($button['payload'] ?? ''));
                    if ($btnPayload === '') {
                        continue;
                    }
                    $built[] = [
                        'type' => 'callback',
                        'text' => $label,
                        'payload' => $btnPayload,
                    ];
                } elseif ($type === 'link') {
                    $url = trim((string) ($button['url'] ?? ''));
                    if ($url === '') {
                        continue;
                    }
                    $built[] = [
                        'type' => 'link',
                        'text' => $label,
                        'url' => $url,
                    ];
                }
            }
            if ($built !== []) {
                $rows[] = $built;
            }
        }

        if ($rows !== []) {
            $attachments[] = [
                'type' => 'inline_keyboard',
                'payload' => [
                    'buttons' => $rows,
                ],
            ];
        }

        if ($attachments !== []) {
            $payload['attachments'] = $attachments;
        }

        $response = $this->sendMaxMessageWithAttachmentRetry($payload, ['chat_id' => $rawChatId]);

        return $this->extractMessageIdFromMaxResponse($response);
    }

    private function adminSalesChats()
    {
        $adminIds = UserRole::query()
            ->where('role', 'admin')
            ->pluck('user_id');

        if ($adminIds->isEmpty()) {
            return collect();
        }

        return MaxChat::query()
            ->where('bot_type', $this->botType)
            ->where('is_active', true)
            ->where('sales_reports_enabled', true)
            ->whereIn('developer_id', $adminIds)
            ->get();
    }

    private function isAdminSalesChat(MaxChat $chat): bool
    {
        if (! $chat->is_active || ! $chat->sales_reports_enabled || ! $chat->developer_id) {
            return false;
        }

        return UserRole::query()
            ->where('user_id', $chat->developer_id)
            ->where('role', 'admin')
            ->exists();
    }

    private function showcaseImagePublicUrl(Showcase $showcase): ?string
    {
        return $this->resolveShowcaseMediaAttachment($showcase)['url'] ?? null;
    }

    /**
     * @return array{type: string, url: ?string, local_path: ?string}
     */
    private function resolveShowcaseMediaAttachment(Showcase $showcase): array
    {
        $upload = $showcase->upload;
        if (! $upload) {
            return ['type' => 'image', 'url' => null, 'local_path' => null];
        }

        $isVideo = $showcase->isVideo();
        $filename = $isVideo
            ? $upload->filename
            : ($upload->optimized_filename ?: $upload->filename);

        if (! $filename) {
            return ['type' => $isVideo ? 'video' : 'image', 'url' => null, 'local_path' => null];
        }

        $localPath = Storage::disk('public')->path('uploads/'.$filename);
        if (! is_file($localPath)) {
            $localPath = null;
        }

        $base = rtrim((string) (config('app.frontend_url') ?: config('app.url') ?: 'https://watchapps.ru'), '/');
        if (str_contains($base, 'localhost') || str_contains($base, '127.0.0.1')) {
            $base = 'https://watchapps.ru';
        }

        return [
            'type' => $isVideo ? 'video' : 'image',
            'url' => $base.'/storage/uploads/'.$filename,
            'local_path' => $localPath,
        ];
    }

    private function extractMessageIdFromMaxMessage(array $message): ?string
    {
        $mid = $message['body']['mid']
            ?? $message['body']['message_id']
            ?? $message['mid']
            ?? $message['message_id']
            ?? null;

        return $mid !== null && $mid !== '' ? (string) $mid : null;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function extractMessageIdFromMaxResponse(array $response): ?string
    {
        $message = is_array($response['message'] ?? null) ? $response['message'] : $response;

        return $this->extractMessageIdFromMaxMessage(is_array($message) ? $message : []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $queryParams
     * @return array<string, mixed>
     */
    private function sendMaxMessageWithAttachmentRetry(array $payload, array $queryParams): array
    {
        $delay = 1;
        $lastError = null;
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                return $this->callMaxApi('POST', '/messages', $payload, $queryParams);
            } catch (\Throwable $e) {
                $lastError = $e;
                $msg = mb_strtolower($e->getMessage());
                $notReady = str_contains($msg, 'attachment.not.ready')
                    || str_contains($msg, 'not.processed')
                    || str_contains($msg, 'file.not.processed');
                if (! $notReady || $attempt >= 5) {
                    throw $e;
                }
                if (! app()->environment('testing')) {
                    sleep($delay);
                }
                $delay = min(8, $delay * 2);
            }
        }

        throw $lastError ?? new \RuntimeException('MAX send message failed');
    }

    private function buildShowcaseUrl(int $id): string
    {
        $base = config('app.frontend_url') ?? config('app.url');
        $base = rtrim($base ?? 'https://watchapps.ru', '/');

        return $base.'/showcases/'.$id;
    }

    /**
     * @return array{chat: array, from: mixed}|null
     */
    private function extractChatPayloadFromCallback(array $update, array $message, mixed $from): ?array
    {
        $chatId = $message['recipient']['chat_id']
            ?? $message['recipient']['chatId']
            ?? $message['chat']['id']
            ?? $message['chat_id']
            ?? $update['chat_id']
            ?? $update['chatId']
            ?? null;

        if (! $chatId && is_array($from)) {
            $chatId = $from['user_id'] ?? $from['id'] ?? null;
        }

        if (! $chatId) {
            return null;
        }

        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [
            'id' => $chatId,
            'type' => $message['recipient']['chat_type'] ?? 'dialog',
        ];
        $chat['id'] = $chat['id'] ?? $chatId;

        return [
            'chat' => $chat,
            'from' => $from,
        ];
    }

    private function sendToChat(
        MaxChat $chat,
        string $text,
        ?string $imageUrl = null,
        ?string $watchfaceUrl = null,
        ?string $developerUrl = null,
        ?string $imageToken = null,
        ?string $videoToken = null
    ): bool {
        if (! $this->isEnabled()) {
            return false;
        }

        try {
            // Согласно документации MAX API: https://dev.max.ru/docs-api/methods/POST/messages
            $rawChatId = $chat->chat_id;
            $chatType = $chat->type ?? 'chat';

            if (is_string($rawChatId) && is_numeric($rawChatId)) {
                $rawChatId = (int) $rawChatId;
            }

            $payload = [
                'text' => $text,
            ];

            $attachments = [];

            if ($videoToken) {
                $attachments[] = ['type' => 'video', 'payload' => ['token' => $videoToken]];
            } elseif ($imageUrl) {
                $token = $imageToken ?: $this->uploadImageTokenFromUrl($imageUrl);
                if ($token) {
                    $attachments[] = [
                        'type' => 'image',
                        'payload' => [
                            'token' => $token,
                        ],
                    ];
                } else {
                    Log::warning('MAX image upload skipped (no token), sending text-only', [
                        'chat_id' => $chat->chat_id,
                        'image_url' => $imageUrl,
                    ]);
                }
            }

            if ($watchfaceUrl !== null && $developerUrl !== null) {
                $attachments[] = [
                    'type' => 'inline_keyboard',
                    'payload' => [
                        'buttons' => [
                            [
                                [
                                    'type' => 'link',
                                    'text' => 'Скачать в Watch Apps',
                                    'url' => $watchfaceUrl,
                                ],
                            ],
                            [
                                [
                                    'type' => 'link',
                                    'text' => 'Страница разработчика',
                                    'url' => $developerUrl,
                                ],
                            ],
                        ],
                    ],
                ];
            }

            if (! empty($attachments)) {
                $payload['attachments'] = $attachments;
            }

            $queryParams = [
                'chat_id' => $rawChatId,
            ];

            Log::debug('Sending MAX message', [
                'endpoint' => '/messages',
                'chat_id' => $rawChatId,
                'chat_id_type' => gettype($rawChatId),
                'chat_type' => $chatType,
                'query_params' => $queryParams,
            ]);

            try {
                if ($videoToken) {
                    $this->sendMaxMessageWithAttachmentRetry($payload, $queryParams);
                } else {
                    $this->callMaxApi('POST', '/messages', $payload, $queryParams);
                }
                Log::info('MAX message sent successfully', [
                    'chat_id' => $rawChatId,
                    'chat_type' => $chatType,
                    'has_image' => ! empty($imageUrl),
                ]);

                return true;
            } catch (\RuntimeException $e) {
                if ($videoToken && preg_match('/attachment|not.processed|invalid.video/i', $e->getMessage())) {
                    return $this->sendToChat($chat, $text, $imageUrl, $watchfaceUrl, $developerUrl, $imageToken);
                }
                // Если ошибка связана с загрузкой изображения, пробуем отправить без изображения
                if (str_contains($e->getMessage(), 'Failed to upload image') && ! empty($imageUrl)) {
                    Log::warning('Failed to upload image in MAX, retrying without image', [
                        'chat_id' => $rawChatId,
                        'image_url' => $imageUrl,
                    ]);

                    // Убираем только изображение, кнопки оставляем
                    if (! empty($payload['attachments'])) {
                        $payload['attachments'] = array_values(array_filter(
                            $payload['attachments'],
                            fn ($a) => ($a['type'] ?? '') !== 'image'
                        ));
                        if (empty($payload['attachments'])) {
                            unset($payload['attachments']);
                        }
                    }
                    try {
                        $this->callMaxApi('POST', '/messages', $payload, $queryParams);
                        Log::info('MAX message sent successfully without image', [
                            'chat_id' => $rawChatId,
                            'chat_type' => $chatType,
                        ]);

                        return true;
                    } catch (\RuntimeException $retryError) {
                        // Если и без изображения не получилось, логируем оригинальную ошибку
                        Log::error('Failed to send MAX message even without image', [
                            'chat_id' => $rawChatId,
                            'chat_type' => $chatType,
                            'original_error' => $e->getMessage(),
                            'retry_error' => $retryError->getMessage(),
                        ]);
                        throw $retryError;
                    }
                }

                Log::error('Failed to send MAX message', [
                    'chat_id' => $rawChatId,
                    'chat_type' => $chatType,
                    'error' => $e->getMessage(),
                ]);

                // Деактивируем чат при ошибках доступа
                if (str_contains($e->getMessage(), 'Forbidden') ||
                    str_contains($e->getMessage(), 'unauthorized') ||
                    str_contains($e->getMessage(), '403') ||
                    str_contains($e->getMessage(), '401')) {
                    $this->deactivateChat($chat->chat_id);
                }

                throw $e;
            }
        } catch (\Throwable $e) {
            Log::error('Failed to send MAX message', [
                'chat_id' => $chat->chat_id,
                'error' => $e->getMessage(),
            ]);

            if (str_contains($e->getMessage(), 'Forbidden') ||
                str_contains($e->getMessage(), 'unauthorized') ||
                str_contains($e->getMessage(), '403') ||
                str_contains($e->getMessage(), '401')) {
                $this->deactivateChat($chat->chat_id);
            }

            throw $e;
        }

        return false;
    }

    /**
     * MAX требует сначала загрузить изображение и получить token, который потом используется в attachments.
     * 1) POST {apiUrl}/uploads?type=image -> { url: "https://.../uploadImage?...&photoIds=..." }
     * 2) POST uploadImage URL с multipart(file=...) -> { photos: { "<photoIds>": { token: "..." } } }
     */
    private function uploadImageTokenFromUrl(string $imageUrl, ?string $forcedLocalPath = null): ?string
    {
        $lastError = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $token = $this->uploadImageTokenFromUrlOnce($imageUrl, $forcedLocalPath);
                if ($token) {
                    return $token;
                }
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                Log::warning('MAX uploadImage retry', [
                    'image_url' => $imageUrl,
                    'attempt' => $attempt,
                    'error' => $lastError,
                ]);
            }
            if ($attempt < 3) {
                usleep(400000);
            }
        }
        if ($lastError) {
            Log::error('MAX uploadImage exception', [
                'image_url' => $imageUrl,
                'error' => $lastError,
            ]);
        }

        return null;
    }

    private function uploadImageTokenFromUrlOnce(string $imageUrl, ?string $forcedLocalPath = null): ?string
    {
        $bytes = null;
        $filename = null;

        $localPath = ($forcedLocalPath && is_file($forcedLocalPath))
            ? $forcedLocalPath
            : $this->resolveLocalUploadPathFromUrl($imageUrl);
        if ($localPath && is_file($localPath)) {
            $bytes = file_get_contents($localPath);
            $filename = basename($localPath);
            Log::info('MAX image loaded from local file', [
                'image_url' => $imageUrl,
                'local_file' => $localPath,
            ]);
        }

        if (($bytes === null || $bytes === '') && str_starts_with($imageUrl, 'http')) {
            $download = Http::timeout(20)->get($imageUrl);
            if (! $download->successful()) {
                Log::warning('MAX image download failed', [
                    'image_url' => $imageUrl,
                    'status' => $download->status(),
                ]);

                return null;
            }

            $bytes = $download->body();
            if ($bytes === '' || $bytes === null) {
                Log::warning('MAX image download empty body', ['image_url' => $imageUrl]);

                return null;
            }

            $path = parse_url($imageUrl, PHP_URL_PATH) ?: '';
            $filename = rawurldecode(basename($path) ?: 'image');
        }

        if ($bytes === null || $bytes === '') {
            return null;
        }

        $apiUrl = $this->getApiUrl();
        $step1 = Http::timeout(30)
            ->withHeaders(['Authorization' => $this->botToken])
            ->post(rtrim($apiUrl, '/').'/uploads?type=image');

        if (! $step1->successful()) {
            Log::error('MAX /uploads request failed', [
                'status' => $step1->status(),
                'response' => $step1->json() ?? $step1->body(),
            ]);

            return null;
        }

        $uploadUrl = $step1->json('url');
        if (! $uploadUrl || ! is_string($uploadUrl)) {
            Log::error('MAX /uploads returned no url', [
                'response' => $step1->json() ?? $step1->body(),
            ]);

            return null;
        }

        $step2 = Http::timeout(45)
            ->attach('file', $bytes, $filename)
            ->post($uploadUrl);

        if (! $step2->successful()) {
            Log::error('MAX uploadImage failed', [
                'status' => $step2->status(),
                'response' => $step2->json() ?? $step2->body(),
            ]);

            return null;
        }

        $photos = $step2->json('photos');
        if (! is_array($photos) || empty($photos)) {
            $token = $step2->json('token');
            if (is_string($token) && $token !== '') {
                return $token;
            }
            Log::error('MAX uploadImage returned no photos', [
                'response' => $step2->json() ?? $step2->body(),
            ]);

            return null;
        }

        $first = reset($photos);
        $token = is_array($first) ? ($first['token'] ?? null) : null;
        if (! $token || ! is_string($token)) {
            Log::error('MAX uploadImage returned no token', [
                'photos' => $photos,
            ]);

            return null;
        }

        return $token;
    }

    private function uploadVideoTokenFromLocal(string $localPath): ?string
    {
        try {
            if (! is_file($localPath)) {
                return null;
            }

            $bytes = file_get_contents($localPath);
            if ($bytes === false || $bytes === '') {
                return null;
            }

            $apiUrl = $this->getApiUrl();
            $step1 = Http::timeout(15)
                ->withHeaders(['Authorization' => $this->botToken])
                ->post(rtrim($apiUrl, '/').'/uploads?type=video');

            if (! $step1->successful()) {
                Log::error('MAX /uploads?type=video failed', [
                    'status' => $step1->status(),
                    'response' => $step1->json() ?? $step1->body(),
                ]);

                return null;
            }

            $uploadUrl = $step1->json('url');
            $token = $step1->json('token');
            if (! $uploadUrl || ! is_string($uploadUrl)) {
                Log::error('MAX video /uploads returned no url', [
                    'response' => $step1->json() ?? $step1->body(),
                ]);

                return null;
            }

            $step2 = Http::timeout(60)
                ->attach('data', $bytes, basename($localPath))
                ->post($uploadUrl);

            if (! $step2->successful()) {
                Log::error('MAX uploadVideo failed', [
                    'status' => $step2->status(),
                    'response' => $step2->json() ?? $step2->body(),
                ]);

                return null;
            }

            $tokenFromUpload = $step2->json('token');
            if (is_string($tokenFromUpload) && $tokenFromUpload !== '') {
                $token = $tokenFromUpload;
            }

            if (! is_string($token) || $token === '') {
                Log::error('MAX uploadVideo returned no token', [
                    'step1' => $step1->json() ?? $step1->body(),
                    'step2' => $step2->json() ?? $step2->body(),
                ]);

                return null;
            }

            return $token;
        } catch (\Throwable $e) {
            Log::error('MAX uploadVideo exception', [
                'local_path' => $localPath,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function callMaxApi(string $method, string $endpoint, array $payload = [], array $queryParams = []): array
    {
        $apiUrl = $this->getApiUrl();
        $url = rtrim($apiUrl, '/').$endpoint;

        // Добавляем query параметры к URL
        if (! empty($queryParams)) {
            $url .= '?'.http_build_query($queryParams);
        }

        // Согласно документации MAX API: Authorization: <token> (без Bearer)
        $http = Http::timeout(30)
            ->withHeaders([
                'Authorization' => $this->botToken, // Без "Bearer"
                'Content-Type' => 'application/json',
            ]);

        // Вызываем метод в зависимости от типа запроса
        $methodLower = strtolower($method);
        $response = match ($methodLower) {
            'get' => $http->get($url, $payload),
            'post' => $http->post($url, $payload),
            'put' => $http->put($url, $payload),
            'patch' => $http->patch($url, $payload),
            'delete' => $http->delete($url, $payload),
            default => throw new \InvalidArgumentException("Unsupported HTTP method: {$method}"),
        };

        if (! $response->successful()) {
            $errorData = $response->json();
            $errorMessage = $errorData['error'] ?? $errorData['message'] ?? 'MAX API error';
            $statusCode = $response->status();

            Log::error('MAX API error', [
                'url' => $url,
                'method' => $method,
                'status' => $statusCode,
                'error' => $errorMessage,
                'response' => $errorData,
                'payload' => $payload ?? null,
            ]);

            throw new \RuntimeException("MAX API error ({$statusCode}): {$errorMessage}");
        }

        return $response->json();
    }

    private function getApiUrl(): string
    {
        // Согласно документации MAX API: https://dev.max.ru/docs-api
        // Базовый URL: https://platform-api.max.ru (без /v1)
        return config('services.max.api_url', 'https://platform-api.max.ru');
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

    private function sendToChatWithSingleLinkButton(
        MaxChat $chat,
        string $text,
        ?string $imageUrl,
        string $buttonText,
        string $buttonUrl
    ): void {
        $this->sendToChatWithLinkButtons($chat, $text, $imageUrl, [
            ['text' => $buttonText, 'url' => $buttonUrl],
        ]);
    }

    /**
     * @param  array<int, array{text: string, url: string}>  $buttons
     */
    private function sendToChatWithLinkButtons(
        MaxChat $chat,
        string $text,
        ?string $imageUrl,
        array $buttons
    ): void {
        if (! $this->isEnabled()) {
            return;
        }

        $rawChatId = $chat->chat_id;
        if (is_string($rawChatId) && is_numeric($rawChatId)) {
            $rawChatId = (int) $rawChatId;
        }

        $payload = ['text' => $text];
        $attachments = [];

        if ($imageUrl) {
            $token = $this->uploadImageTokenFromUrl($imageUrl);
            if ($token) {
                $attachments[] = [
                    'type' => 'image',
                    'payload' => ['token' => $token],
                ];
            }
        }

        $rows = [];
        foreach ($buttons as $button) {
            $label = trim((string) ($button['text'] ?? ''));
            $url = trim((string) ($button['url'] ?? ''));
            if ($label === '' || $url === '') {
                continue;
            }
            $rows[] = [['type' => 'link', 'text' => $label, 'url' => $url]];
        }

        if (! empty($rows)) {
            $attachments[] = [
                'type' => 'inline_keyboard',
                'payload' => [
                    'buttons' => $rows,
                ],
            ];
        }

        if (! empty($attachments)) {
            $payload['attachments'] = $attachments;
        }

        $queryParams = ['chat_id' => $rawChatId];

        try {
            $this->callMaxApi('POST', '/messages', $payload, $queryParams);
        } catch (\Throwable $e) {
            Log::error('Failed to send MAX announcement message', [
                'chat_id' => $chat->chat_id,
                'error' => $e->getMessage(),
            ]);
            if (str_contains($e->getMessage(), 'Forbidden') || str_contains($e->getMessage(), '403') || str_contains($e->getMessage(), '401')) {
                $this->deactivateChat($chat->chat_id);
            }
            throw $e;
        }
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
