<?php

namespace App\Services;

use App\Mail\AdminDeveloperApprovalRequestNotification;
use App\Mail\AdminDeveloperPaymentApprovalRequestNotification;
use App\Mail\BannerApplicationsOpenNotification;
use App\Mail\DeveloperApprovalNotification;
use App\Mail\DeveloperModerationNotification;
use App\Mail\DeveloperPaymentApprovalNotification;
use App\Mail\DeveloperRejectionNotification;
use App\Mail\DeveloperReviewNotification;
use App\Mail\DiscountNotification;
use App\Mail\EditorChoiceBannerNotification;
use App\Mail\EditorChoiceWatchfaceNotification;
use App\Mail\MonthlyBannerNotification;
use App\Mail\MonthlyBestWatchfaceNotification;
use App\Mail\NewWatchfaceNotification;
use App\Mail\UserModerationNotification;
use App\Mail\UserReviewReplyNotification;
use App\Mail\WatchfaceModerationNotification;
use App\Mail\WatchfaceUpdateNotification;
use App\Mail\WeeklyBestWatchfaceNotification;
use App\Models\Banner;
use App\Models\BannerWatchfaceApplication;
use App\Models\Favorite;
use App\Models\MaxChat;
use App\Models\Showcase;
use App\Models\ShowcaseComment;
use App\Models\Subscription;
use App\Models\TelegramChat;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\Watchface;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceInstallation;
use App\Models\WatchfaceRating;
use App\Models\WatchfaceRatingComplaint;
use App\Models\WatchfaceRatingReply;
use App\Models\WatchfaceSale;
use App\Support\BannerApplicationsNotice;
use App\Support\ReviewComplaintNotice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

use function e;

class NotificationService
{
    public function __construct(
        private PushNotificationService $pushService,
        private TelegramBotService $telegramBotService,
        private PushNotificationBannerComposer $pushBannerComposer
    ) {}

    /**
     * Отправить уведомления подписчикам о новом циферблате
     */
    public function notifyNewWatchface(Watchface $watchface): void
    {
        try {
            $developer = User::find($watchface->developer_id);
            if (! $developer) {
                return;
            }

            $this->broadcastToTelegram($watchface, $developer, 'new_watchface');
            $this->broadcastToMax($watchface, $developer, 'new_watchface');
            $this->broadcastToVk($watchface, $developer, 'new_watchface');

            // Получаем всех подписчиков разработчика
            $subscribers = Subscription::where('developer_id', $developer->id)
                ->with('user')
                ->get()
                ->pluck('user')
                ->filter();

            if ($subscribers->isEmpty()) {
                return;
            }

            // Отправляем уведомления каждому подписчику
            foreach ($subscribers as $subscriber) {
                $this->sendNotificationToSubscriber(
                    $subscriber,
                    $watchface,
                    $developer,
                    'new_watchface'
                );
            }

            Log::info('New watchface notifications sent', [
                'watchface_id' => $watchface->id,
                'developer_id' => $developer->id,
                'subscribers_count' => $subscribers->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error sending new watchface notifications', [
                'watchface_id' => $watchface->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Рассылка о лучшем циферблате недели: всем email и всем push-токенам (без учёта настроек уведомлений).
     *
     * @return array{email_sent: int, push_tokens: int, errors: int, skipped_no_image: bool, telegram_sent: bool, max_sent: bool, telegram_error: string|null, max_error: string|null}
     */
    public function notifyWeeklyBestWatchface(Watchface $watchface, string $periodLabel): array
    {
        $stats = [
            'email_sent' => 0,
            'push_tokens' => 0,
            'errors' => 0,
            'skipped_no_image' => false,
            'telegram_sent' => false,
            'max_sent' => false,
            'telegram_error' => null,
            'max_error' => null,
        ];

        try {
            $watchface->loadMissing(['files.upload', 'developer']);
            $developer = $watchface->developer;

            if (! $developer) {
                return $stats;
            }

            $imageUrl = $this->getPushImageUrl($watchface);
            if (! $imageUrl) {
                $stats['skipped_no_image'] = true;
                Log::warning('Weekly best watchface: no icon/push image, broadcast skipped', [
                    'watchface_id' => $watchface->id,
                ]);

                return $stats;
            }

            Log::info('Weekly best watchface push image', [
                'watchface_id' => $watchface->id,
                'image_url' => $imageUrl,
            ]);

            $title = 'Лучший циферблат недели';
            $body = $watchface->title ?? 'Циферблат';
            $pushData = [
                'type' => 'weekly_best_watchface',
                'watchface_id' => (string) $watchface->id,
                'slug' => $watchface->slug ?? '',
                'image' => $imageUrl,
            ];
            if ($watchface->animated_icon_url) {
                $pushData['animated_icon_url'] = $watchface->animated_icon_url;
            }

            $tokens = UserDevice::whereNotNull('push_token')
                ->pluck('push_token')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            $stats['push_tokens'] = count($tokens);

            if (! empty($tokens)) {
                try {
                    $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData, true);
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    Log::error('Error sending weekly best watchface push batch', [
                        'watchface_id' => $watchface->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            User::query()
                ->whereNotNull('email')
                ->whereNull('email_marketing_opted_out_at')
                ->orderBy('id')
                ->chunk(300, function ($users) use ($watchface, $developer, $periodLabel, $imageUrl, &$stats) {
                    foreach ($users as $user) {
                        try {
                            Mail::to($user->email)->send(
                                new WeeklyBestWatchfaceNotification($watchface, $developer, $periodLabel, $imageUrl)
                            );
                            $stats['email_sent']++;
                        } catch (\Throwable $e) {
                            $stats['errors']++;
                            Log::error('Error sending weekly best watchface email', [
                                'user_id' => $user->id,
                                'watchface_id' => $watchface->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                });

            $messengerStats = $this->broadcastBestWatchfaceToMessengers(
                $watchface,
                $developer,
                $imageUrl,
                $periodLabel,
                'weekly'
            );
            $stats = array_merge($stats, $messengerStats);
        } catch (\Throwable $e) {
            Log::error('Error sending weekly best watchface notifications', [
                'watchface_id' => $watchface->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $stats;
    }

    /**
     * Рассылка о лучшем циферблате месяца: всем email и всем push-токенам (без учёта настроек уведомлений).
     *
     * @return array{email_sent: int, push_tokens: int, errors: int, skipped_no_image: bool, telegram_sent: bool, max_sent: bool, telegram_error: string|null, max_error: string|null}
     */
    public function notifyMonthlyBestWatchface(Watchface $watchface, string $periodLabel): array
    {
        $stats = [
            'email_sent' => 0,
            'push_tokens' => 0,
            'errors' => 0,
            'skipped_no_image' => false,
            'telegram_sent' => false,
            'max_sent' => false,
            'telegram_error' => null,
            'max_error' => null,
        ];

        try {
            $watchface->loadMissing(['files.upload', 'developer']);
            $developer = $watchface->developer;

            if (! $developer) {
                return $stats;
            }

            $imageUrl = $this->getPushImageUrl($watchface);
            if (! $imageUrl) {
                $stats['skipped_no_image'] = true;
                Log::warning('Monthly best watchface: no icon/push image, broadcast skipped', [
                    'watchface_id' => $watchface->id,
                ]);

                return $stats;
            }

            Log::info('Monthly best watchface push image', [
                'watchface_id' => $watchface->id,
                'image_url' => $imageUrl,
            ]);

            $title = 'Лучший циферблат месяца';
            $body = $watchface->title ?? 'Циферблат';
            $pushData = [
                'type' => 'monthly_best_watchface',
                'watchface_id' => (string) $watchface->id,
                'slug' => $watchface->slug ?? '',
                'image' => $imageUrl,
            ];
            if ($watchface->animated_icon_url) {
                $pushData['animated_icon_url'] = $watchface->animated_icon_url;
            }

            $tokens = UserDevice::whereNotNull('push_token')
                ->pluck('push_token')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            $stats['push_tokens'] = count($tokens);

            if (! empty($tokens)) {
                try {
                    $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData, true);
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    Log::error('Error sending monthly best watchface push batch', [
                        'watchface_id' => $watchface->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            User::query()
                ->whereNotNull('email')
                ->whereNull('email_marketing_opted_out_at')
                ->orderBy('id')
                ->chunk(300, function ($users) use ($watchface, $developer, $periodLabel, $imageUrl, &$stats) {
                    foreach ($users as $user) {
                        try {
                            Mail::to($user->email)->send(
                                new MonthlyBestWatchfaceNotification($watchface, $developer, $periodLabel, $imageUrl)
                            );
                            $stats['email_sent']++;
                        } catch (\Throwable $e) {
                            $stats['errors']++;
                            Log::error('Error sending monthly best watchface email', [
                                'user_id' => $user->id,
                                'watchface_id' => $watchface->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                });

            $messengerStats = $this->broadcastBestWatchfaceToMessengers(
                $watchface,
                $developer,
                $imageUrl,
                $periodLabel,
                'monthly'
            );
            $stats = array_merge($stats, $messengerStats);
        } catch (\Throwable $e) {
            Log::error('Error sending monthly best watchface notifications', [
                'watchface_id' => $watchface->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $stats;
    }

    /**
     * Рассылка «Выбор редакции» по выбранному циферблату: всем push, email, Telegram и MAX.
     *
     * @return array{
     *   email_sent: int,
     *   push_tokens: int,
     *   telegram_chats: int,
     *   max_chats: int,
     *   errors: int,
     *   skipped_no_image: bool,
     *   telegram_sent: bool,
     *   max_sent: bool,
     *   telegram_error: string|null,
     *   max_error: string|null,
     *   image_url: string|null
     * }
     */
    public function notifyEditorChoiceWatchface(Watchface $watchface, ?int $campaignId = null): array
    {
        $stats = [
            'email_sent' => 0,
            'push_tokens' => 0,
            'telegram_chats' => 0,
            'max_chats' => 0,
            'errors' => 0,
            'skipped_no_image' => false,
            'telegram_sent' => false,
            'max_sent' => false,
            'telegram_error' => null,
            'max_error' => null,
            'image_url' => null,
        ];

        try {
            $watchface->loadMissing(['files.upload', 'developer']);
            $developer = $watchface->developer;

            if (! $developer) {
                $stats['errors']++;

                return $stats;
            }

            $imageUrl = $this->getPushImageUrl($watchface);
            if (! $imageUrl) {
                $stats['skipped_no_image'] = true;
                Log::warning('Editor choice watchface: no icon/push image, broadcast skipped', [
                    'watchface_id' => $watchface->id,
                    'campaign_id' => $campaignId,
                ]);

                return $stats;
            }

            $stats['image_url'] = $imageUrl;

            $messengerStats = $this->broadcastEditorChoiceToMessengers(
                $watchface,
                $developer,
                $imageUrl,
                $campaignId
            );
            $stats = array_merge($stats, $messengerStats);

            $title = 'Выбор редакции';
            $body = $watchface->title ?? 'Циферблат';
            $pushData = [
                'type' => 'editor_choice_watchface',
                'watchface_id' => (string) $watchface->id,
                'slug' => $watchface->slug ?? '',
                'image' => $imageUrl,
            ];
            if ($watchface->animated_icon_url) {
                $pushData['animated_icon_url'] = $watchface->animated_icon_url;
            }
            if ($campaignId !== null) {
                $pushData['campaign_id'] = (string) $campaignId;
            }

            $tokens = UserDevice::whereNotNull('push_token')
                ->pluck('push_token')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            $stats['push_tokens'] = count($tokens);

            if (! empty($tokens)) {
                try {
                    if ($campaignId !== null && $this->editorChoiceBroadcastChannelAlreadySent($campaignId, 'push')) {
                        Log::info('Skip duplicate push editor choice broadcast', [
                            'watchface_id' => $watchface->id,
                            'campaign_id' => $campaignId,
                            'tokens' => count($tokens),
                        ]);
                    } elseif ($campaignId === null || $this->claimEditorChoiceBroadcastChannel($campaignId, 'push')) {
                        try {
                            $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData, true);
                        } catch (\Throwable $e) {
                            $this->releaseEditorChoiceBroadcastChannel($campaignId, 'push');
                            throw $e;
                        }
                    } else {
                        Log::info('Skip duplicate push editor choice broadcast (in progress)', [
                            'watchface_id' => $watchface->id,
                            'campaign_id' => $campaignId,
                        ]);
                    }
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    Log::error('Error sending editor choice watchface push batch', [
                        'watchface_id' => $watchface->id,
                        'campaign_id' => $campaignId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            User::query()
                ->whereNotNull('email')
                ->whereNull('email_marketing_opted_out_at')
                ->orderBy('id')
                ->chunk(300, function ($users) use ($watchface, $developer, $imageUrl, $campaignId, &$stats) {
                    foreach ($users as $user) {
                        if ($campaignId !== null && ! $this->claimEditorChoiceBroadcastEmail($campaignId, $user->id)) {
                            continue;
                        }

                        try {
                            Mail::to($user->email)->send(
                                new EditorChoiceWatchfaceNotification($watchface, $developer, $imageUrl, $campaignId)
                            );
                            $stats['email_sent']++;
                        } catch (\Throwable $e) {
                            $this->releaseEditorChoiceBroadcastEmail($campaignId, $user->id);
                            $stats['errors']++;
                            Log::error('Error sending editor choice watchface email', [
                                'user_id' => $user->id,
                                'watchface_id' => $watchface->id,
                                'campaign_id' => $campaignId,
                                'error' => $e->getMessage(),
                            ]);

                            if (str_contains($e->getMessage(), 'rate overlimit') || str_contains($e->getMessage(), 'Sender rate overlimit')) {
                                Log::warning('Editor choice email batch stopped: SMTP daily rate limit reached', [
                                    'campaign_id' => $campaignId,
                                ]);

                                return false;
                            }
                        }
                    }
                });

        } catch (\Throwable $e) {
            $stats['errors']++;
            Log::error('Error sending editor choice watchface notifications', [
                'watchface_id' => $watchface->id,
                'campaign_id' => $campaignId,
                'error' => $e->getMessage(),
            ]);
        }

        return $stats;
    }

    /**
     * @return array{telegram_sent: bool, max_sent: bool, telegram_chats: int, max_chats: int, telegram_error: string|null, max_error: string|null}
     */
    private function broadcastEditorChoiceToMessengers(
        Watchface $watchface,
        User $developer,
        string $imageUrl,
        ?int $campaignId = null
    ): array {
        $result = [
            'telegram_sent' => false,
            'max_sent' => false,
            'telegram_chats' => 0,
            'max_chats' => 0,
            'telegram_error' => null,
            'max_error' => null,
        ];

        $developerName = $developer->brand_name ?? $developer->name ?? 'Разработчик';
        $slug = $watchface->slug ?? (string) $watchface->id;
        $title = $watchface->title ?? 'Циферблат';

        try {
            $telegramBot = $this->getBroadcastBotService();
            $telegramChats = TelegramChat::query()
                ->where('is_active', true)
                ->where('bot_type', 'broadcast')
                ->count();
            $result['telegram_chats'] = $telegramChats;

            if ($campaignId !== null && $this->editorChoiceBroadcastChannelAlreadySent($campaignId, 'telegram')) {
                $result['telegram_sent'] = true;
                Log::info('Skip duplicate Telegram editor choice broadcast', [
                    'campaign_id' => $campaignId,
                    'watchface_id' => $watchface->id,
                ]);
            } elseif ($telegramBot->isEnabled()) {
                if ($telegramChats > 0) {
                    if ($campaignId === null || $this->claimEditorChoiceBroadcastChannel($campaignId, 'telegram')) {
                        try {
                            $telegramBot->broadcastEditorChoice(
                                $title,
                                $developerName,
                                $slug,
                                $developer->id,
                                $imageUrl,
                                $campaignId,
                                BroadcastIcon::video($watchface)
                            );
                            $result['telegram_sent'] = true;
                        } catch (\Throwable $e) {
                            $this->releaseEditorChoiceBroadcastChannel($campaignId, 'telegram');
                            throw $e;
                        }
                    } else {
                        $result['telegram_sent'] = true;
                        Log::info('Skip duplicate Telegram editor choice broadcast (in progress)', [
                            'campaign_id' => $campaignId,
                            'watchface_id' => $watchface->id,
                        ]);
                    }
                } else {
                    $result['telegram_error'] = 'Нет активных чатов';
                }
            } else {
                $result['telegram_error'] = 'Бот не настроен';
            }
        } catch (\Throwable $e) {
            $result['telegram_error'] = $e->getMessage();
            Log::error('Error broadcasting editor choice to Telegram', [
                'watchface_id' => $watchface->id,
                'campaign_id' => $campaignId,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $maxBot = $this->getMaxBroadcastBotService();
            $maxChats = MaxChat::query()
                ->where('is_active', true)
                ->where('bot_type', 'broadcast')
                ->count();
            $result['max_chats'] = $maxChats;

            if ($campaignId !== null && $this->editorChoiceBroadcastChannelAlreadySent($campaignId, 'max')) {
                $result['max_sent'] = true;
                Log::info('Skip duplicate MAX editor choice broadcast', [
                    'campaign_id' => $campaignId,
                    'watchface_id' => $watchface->id,
                ]);
            } elseif ($maxBot->isEnabled()) {
                if ($maxChats > 0) {
                    if ($campaignId === null || $this->claimEditorChoiceBroadcastChannel($campaignId, 'max')) {
                        try {
                            $maxBot->broadcastEditorChoice(
                                $title,
                                $developerName,
                                $slug,
                                $developer->id,
                                $imageUrl,
                                $campaignId,
                                BroadcastIcon::video($watchface)
                            );
                            $result['max_sent'] = true;
                        } catch (\Throwable $e) {
                            $this->releaseEditorChoiceBroadcastChannel($campaignId, 'max');
                            throw $e;
                        }
                    } else {
                        $result['max_sent'] = true;
                        Log::info('Skip duplicate MAX editor choice broadcast (in progress)', [
                            'campaign_id' => $campaignId,
                            'watchface_id' => $watchface->id,
                        ]);
                    }
                } else {
                    $result['max_error'] = 'Нет активных чатов';
                }
            } else {
                $result['max_error'] = 'Бот не настроен';
            }
        } catch (\Throwable $e) {
            $result['max_error'] = $e->getMessage();
            Log::error('Error broadcasting editor choice to MAX', [
                'watchface_id' => $watchface->id,
                'campaign_id' => $campaignId,
                'error' => $e->getMessage(),
            ]);
        }

        return $result;
    }

    private function editorChoiceBroadcastCacheKey(int $campaignId, string $channel): string
    {
        return "broadcast_campaign:{$campaignId}:{$channel}";
    }

    private function editorChoiceBroadcastEmailCacheKey(int $campaignId, int $userId): string
    {
        return "broadcast_campaign:{$campaignId}:email:user:{$userId}";
    }

    private function editorChoiceBroadcastChannelAlreadySent(int $campaignId, string $channel): bool
    {
        return Cache::has($this->editorChoiceBroadcastCacheKey($campaignId, $channel));
    }

    private function claimEditorChoiceBroadcastChannel(int $campaignId, string $channel): bool
    {
        return Cache::add($this->editorChoiceBroadcastCacheKey($campaignId, $channel), 1, now()->addDays(7));
    }

    private function releaseEditorChoiceBroadcastChannel(?int $campaignId, string $channel): void
    {
        if ($campaignId === null) {
            return;
        }

        Cache::forget($this->editorChoiceBroadcastCacheKey($campaignId, $channel));
    }

    private function claimEditorChoiceBroadcastEmail(int $campaignId, int $userId): bool
    {
        return Cache::add($this->editorChoiceBroadcastEmailCacheKey($campaignId, $userId), 1, now()->addDays(7));
    }

    private function releaseEditorChoiceBroadcastEmail(?int $campaignId, int $userId): void
    {
        if ($campaignId === null) {
            return;
        }

        Cache::forget($this->editorChoiceBroadcastEmailCacheKey($campaignId, $userId));
    }

    /**
     * @return array{telegram_sent: bool, max_sent: bool, telegram_error: string|null, max_error: string|null}
     */
    private function broadcastBestWatchfaceToMessengers(
        Watchface $watchface,
        User $developer,
        string $imageUrl,
        string $periodLabel,
        string $periodType
    ): array {
        $result = [
            'telegram_sent' => false,
            'max_sent' => false,
            'telegram_error' => null,
            'max_error' => null,
        ];

        $developerName = $developer->brand_name ?? $developer->name ?? 'Разработчик';
        $slug = $watchface->slug ?? (string) $watchface->id;
        $title = $watchface->title ?? 'Циферблат';

        try {
            $telegramBot = $this->getBroadcastBotService();
            if ($telegramBot->isEnabled()) {
                $telegramBot->broadcastBestWatchface(
                    $title,
                    $developerName,
                    $slug,
                    $developer->id,
                    $imageUrl,
                    $periodLabel,
                    $periodType,
                    BroadcastIcon::video($watchface)
                );
                $result['telegram_sent'] = true;
            } else {
                $result['telegram_error'] = 'Бот не настроен';
            }
        } catch (\Throwable $e) {
            $result['telegram_error'] = $e->getMessage();
            Log::error('Error sending best watchface to Telegram', [
                'watchface_id' => $watchface->id,
                'period_type' => $periodType,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $maxBot = $this->getMaxBroadcastBotService();
            if ($maxBot->isEnabled()) {
                $maxBot->broadcastBestWatchface(
                    $title,
                    $developerName,
                    $slug,
                    $developer->id,
                    $imageUrl,
                    $periodLabel,
                    $periodType,
                    BroadcastIcon::video($watchface)
                );
                $result['max_sent'] = true;
            } else {
                $result['max_error'] = 'Бот не настроен';
            }
        } catch (\Throwable $e) {
            $result['max_error'] = $e->getMessage();
            Log::error('Error sending best watchface to MAX', [
                'watchface_id' => $watchface->id,
                'period_type' => $periodType,
                'error' => $e->getMessage(),
            ]);
        }

        return $result;
    }

    /**
     * Рассылка подборки «Лучшие циферблаты месяца»: push, email, Telegram и MAX.
     *
     * @return array{
     *   push_tokens: int,
     *   email_sent: int,
     *   email_errors: int,
     *   telegram_sent: bool,
     *   max_sent: bool,
     *   telegram_error: string|null,
     *   max_error: string|null
     * }
     */
    public function notifyMonthlyBanner(Banner $banner, \Illuminate\Support\Carbon $periodStart, bool $skipEmail = false, bool $skipPush = false): array
    {
        $stats = [
            'push_tokens' => 0,
            'email_sent' => 0,
            'email_errors' => 0,
            'telegram_sent' => false,
            'max_sent' => false,
            'telegram_error' => null,
            'max_error' => null,
        ];

        try {
            $banner->loadMissing(['watchfaces.files.upload', 'watchfaces.developer']);
            $imageUrl = $this->ensureAbsoluteUrl($banner->image_url);

            $title = 'Подборка месяца';
            $body = $banner->title ?: 'Лучшие циферблаты месяца';
            $pushData = [
                'type' => 'monthly_banner',
                'banner_slug' => $banner->slug,
            ];

            if (! $skipPush) {
                $tokens = UserDevice::whereNotNull('push_token')
                    ->pluck('push_token')
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray();

                $stats['push_tokens'] = count($tokens);

                if (! empty($tokens)) {
                    $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData);
                }
            }

            if (! $skipEmail) {
                User::query()
                    ->whereNotNull('email')
                    ->whereNull('email_marketing_opted_out_at')
                    ->orderBy('id')
                    ->chunk(300, function ($users) use ($banner, $periodStart, &$stats) {
                        foreach ($users as $user) {
                            try {
                                Mail::to($user->email)->send(new MonthlyBannerNotification($banner, $periodStart));
                                $stats['email_sent']++;
                            } catch (\Throwable $e) {
                                $stats['email_errors']++;
                                Log::error('Error sending monthly banner email', [
                                    'user_id' => $user->id,
                                    'error' => $e->getMessage(),
                                ]);
                            }
                        }
                    });
            }

            try {
                $telegramBot = $this->getBroadcastBotService();
                if ($telegramBot->isEnabled()) {
                    $telegramBot->broadcastBanner($body, $banner->slug, $imageUrl);
                    $stats['telegram_sent'] = true;
                } else {
                    $stats['telegram_error'] = 'Бот не настроен';
                }
            } catch (\Throwable $e) {
                $stats['telegram_error'] = $e->getMessage();
                Log::error('Error sending monthly banner to Telegram', [
                    'banner_id' => $banner->id,
                    'error' => $e->getMessage(),
                ]);
            }

            try {
                $maxBot = $this->getMaxBroadcastBotService();
                if ($maxBot->isEnabled()) {
                    $maxBot->broadcastBanner($body, $banner->slug, $imageUrl);
                    $stats['max_sent'] = true;
                } else {
                    $stats['max_error'] = 'Бот не настроен';
                }
            } catch (\Throwable $e) {
                $stats['max_error'] = $e->getMessage();
                Log::error('Error sending monthly banner to MAX', [
                    'banner_id' => $banner->id,
                    'error' => $e->getMessage(),
                ]);
            }

            Log::info('Monthly banner notifications sent', [
                'banner_id' => $banner->id,
                'stats' => $stats,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error sending monthly banner notifications', [
                'banner_id' => $banner->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $stats;
    }

    /**
     * При активации баннера: пуш, Telegram и MAX. Email ставится в очередь отдельным job.
     * Возвращает массив с результатом по каждому каналу для сохранения в БД и отображения в админке.
     */
    public function notifyEditorChoiceBannerActivated(Banner $banner): array
    {
        $result = [
            'sent_at' => now()->toIso8601String(),
            'push' => ['requested' => false, 'tokens_count' => 0, 'success' => false, 'error' => null],
            'email' => ['requested' => false, 'queued' => false, 'recipients_count' => 0, 'sent_count' => 0, 'errors' => []],
            'telegram' => ['requested' => false, 'sent' => false, 'error' => null],
            'max' => ['requested' => false, 'sent' => false, 'error' => null],
            'general_error' => null,
        ];

        try {
            $banner->loadMissing(['watchfaces.files.upload', 'watchfaces.developer']);
            $sendPush = (bool) ($banner->notify_push_on_activate ?? true);
            $sendEmail = (bool) ($banner->notify_email_on_activate ?? true);
            $sendTelegram = (bool) ($banner->notify_telegram_on_activate ?? true);
            $sendMax = (bool) ($banner->notify_max_on_activate ?? true);

            $result['push']['requested'] = $sendPush;
            $result['email']['requested'] = $sendEmail;
            $result['telegram']['requested'] = $sendTelegram;
            $result['max']['requested'] = $sendMax;

            if (! $sendPush && ! $sendEmail && ! $sendTelegram && ! $sendMax) {
                return $result;
            }

            $imageUrl = $this->ensureAbsoluteUrl($banner->image_url);
            $title = $banner->title ?: 'Новая подборка циферблатов';
            $body = $title;
            $pushData = [
                'type' => 'editor_choice_banner',
                'banner_slug' => $banner->slug,
            ];

            if ($sendEmail) {
                $result['email']['queued'] = true;
                $result['email']['recipients_count'] = User::query()->whereNotNull('email')->whereNull('email_marketing_opted_out_at')->count();
            }

            if ($sendPush) {
                $tokens = UserDevice::whereNotNull('push_token')
                    ->pluck('push_token')
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray();
                $result['push']['tokens_count'] = count($tokens);
                if ($result['push']['tokens_count'] > 0) {
                    try {
                        $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData);
                        $result['push']['success'] = true;
                    } catch (\Throwable $e) {
                        $result['push']['error'] = $e->getMessage();
                        Log::error('Error sending editor choice banner push', [
                            'banner_id' => $banner->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                } else {
                    $result['push']['success'] = true;
                }
            }

            if ($sendTelegram) {
                try {
                    $telegramBot = $this->getBroadcastBotService();
                    if ($telegramBot->isEnabled()) {
                        $telegramBot->broadcastBanner($title, $banner->slug, $imageUrl);
                        $result['telegram']['sent'] = true;
                    } else {
                        $result['telegram']['error'] = 'Бот не настроен';
                    }
                } catch (\Throwable $e) {
                    $result['telegram']['error'] = $e->getMessage();
                    Log::error('Error sending editor choice banner to Telegram', [
                        'banner_id' => $banner->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($sendMax) {
                try {
                    $maxBot = $this->getMaxBroadcastBotService();
                    if ($maxBot->isEnabled()) {
                        $maxBot->broadcastBanner($title, $banner->slug, $imageUrl);
                        $result['max']['sent'] = true;
                    } else {
                        $result['max']['error'] = 'Бот не настроен';
                    }
                } catch (\Throwable $e) {
                    $result['max']['error'] = $e->getMessage();
                    Log::error('Error sending editor choice banner to MAX', [
                        'banner_id' => $banner->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            Log::info('Editor choice banner notifications sent', [
                'banner_id' => $banner->id,
                'result' => $result,
            ]);
        } catch (\Throwable $e) {
            $result['general_error'] = $e->getMessage();
            Log::error('Error sending editor choice banner notifications', [
                'banner_id' => $banner->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $result;
    }

    /**
     * Email-рассылка при активации баннера (отдельный job, чтобы не блокировать Telegram/MAX).
     *
     * @return array{requested: bool, queued: bool, recipients_count: int, sent_count: int, errors: list<string>}
     */
    public function notifyEditorChoiceBannerEmails(Banner $banner): array
    {
        $email = [
            'requested' => true,
            'queued' => false,
            'recipients_count' => 0,
            'sent_count' => 0,
            'errors' => [],
        ];

        if (! ($banner->notify_email_on_activate ?? true)) {
            $email['requested'] = false;

            return $email;
        }

        $email['recipients_count'] = User::query()->whereNotNull('email')->whereNull('email_marketing_opted_out_at')->count();
        $sentCount = 0;
        $emailErrors = [];

        User::query()
            ->whereNotNull('email')
            ->whereNull('email_marketing_opted_out_at')
            ->orderBy('id')
            ->chunk(300, function ($users) use ($banner, &$sentCount, &$emailErrors) {
                foreach ($users as $user) {
                    try {
                        Mail::to($user->email)->send(new EditorChoiceBannerNotification($banner));
                        $sentCount++;
                    } catch (\Throwable $e) {
                        Log::error('Error sending editor choice banner email', [
                            'user_id' => $user->id,
                            'error' => $e->getMessage(),
                        ]);
                        $emailErrors[] = $e->getMessage();
                        if (count($emailErrors) > 10) {
                            $emailErrors[] = '… ещё ошибки в логе';

                            return false;
                        }
                    }
                }
            });

        $email['sent_count'] = $sentCount;
        $email['errors'] = array_slice($emailErrors, 0, 5);

        return $email;
    }

    /**
     * Отправить уведомления о скидке: подписчикам разработчика и пользователям
     * с этим циферблатом в избранном (без дублей, если пользователь и там и там).
     */
    public function notifyDiscount(Watchface $watchface): void
    {
        try {
            $developer = User::find($watchface->developer_id);
            if (! $developer) {
                return;
            }

            $sendGroups = $watchface->discount_notify_groups !== false;
            $sendSubscribers = $watchface->discount_notify_subscribers !== false;

            if ($sendGroups) {
                $this->broadcastToTelegram($watchface, $developer, 'discount');
                $this->broadcastToMax($watchface, $developer, 'discount');
                $this->broadcastToVk($watchface, $developer, 'discount');
            }

            if (! $sendSubscribers) {
                Log::info('Discount subscriber notifications skipped', [
                    'watchface_id' => $watchface->id,
                    'groups' => $sendGroups,
                ]);

                return;
            }

            $subscribers = Subscription::where('developer_id', $developer->id)
                ->with('user')
                ->get()
                ->pluck('user')
                ->filter();

            $favoriters = Favorite::where('watchface_id', $watchface->id)
                ->with('user')
                ->get()
                ->pluck('user')
                ->filter();

            $recipients = $subscribers
                ->merge($favoriters)
                ->unique('id')
                ->values();

            if ($recipients->isEmpty()) {
                return;
            }

            foreach ($recipients as $recipient) {
                $this->sendNotificationToSubscriber(
                    $recipient,
                    $watchface,
                    $developer,
                    'discount'
                );
            }

            Log::info('Discount notifications sent', [
                'watchface_id' => $watchface->id,
                'developer_id' => $developer->id,
                'subscribers_count' => $subscribers->count(),
                'favoriters_count' => $favoriters->count(),
                'recipients_count' => $recipients->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error sending discount notifications', [
                'watchface_id' => $watchface->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Атомарно помечает скидку как уведомлённую и отправляет рассылку один раз.
     * Защита от дублей при повторном сохранении и гонке cron + HTTP.
     */
    public function notifyDiscountIfNotSent(Watchface $watchface): bool
    {
        $claimed = Watchface::query()
            ->whereKey($watchface->id)
            ->whereNull('discount_notified_at')
            ->update(['discount_notified_at' => now()]);

        if ($claimed === 0) {
            return false;
        }

        $watchface->refresh();
        $this->notifyDiscount($watchface);

        return true;
    }

    /**
     * Отправить уведомление конкретному подписчику
     */
    private function sendNotificationToSubscriber(
        User $subscriber,
        Watchface $watchface,
        User $developer,
        string $type
    ): void {
        $notificationMethod = $subscriber->notification_subscription_method ?? 'email';
        $watchface->loadMissing('files.upload');
        $imageUrl = $this->getPushImageUrl($watchface);
        $pushData = [
            'type' => $type,
            'watchface_id' => (string) $watchface->id,
            'slug' => $watchface->slug ?? '',
            'developer_id' => (string) $developer->id,
        ];
        if ($watchface->animated_icon_url) {
            $pushData['animated_icon_url'] = $watchface->animated_icon_url;
        }

        // Отправляем email уведомления
        if ($subscriber->email_marketing_opted_out_at === null && in_array($notificationMethod, ['email', 'both'])) {
            try {
                if ($type === 'new_watchface') {
                    Mail::to($subscriber->email)->send(
                        new NewWatchfaceNotification($watchface, $developer, $imageUrl)
                    );
                } elseif ($type === 'discount') {
                    Mail::to($subscriber->email)->send(
                        new DiscountNotification($watchface, $developer, $imageUrl)
                    );
                }
            } catch (\Exception $e) {
                Log::error('Error sending email notification', [
                    'subscriber_id' => $subscriber->id,
                    'watchface_id' => $watchface->id,
                    'type' => $type,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Push уведомления
        if (in_array($notificationMethod, ['push', 'both'])) {
            $tokens = UserDevice::where('user_id', $subscriber->id)
                ->whereNotNull('push_token')
                ->pluck('push_token')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            if (! empty($tokens)) {
                $title = $type === 'new_watchface'
                    ? 'Новый циферблат от '.($developer->brand_name ?? $developer->name)
                    : 'Скидка на циферблат';

                $body = $watchface->title;

                $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData);
            }
        }
    }

    public function notifyDeveloperModeration(User $developer, string $action, ?string $reason = null): void
    {
        try {
            Log::info('Sending developer moderation email', [
                'developer_id' => $developer->id,
                'to' => $developer->email,
                'action' => $action,
            ]);
            Mail::to($developer->email)->send(
                new DeveloperModerationNotification($developer, $action, $reason)
            );
            Log::info('Developer moderation email sent', [
                'developer_id' => $developer->id,
                'to' => $developer->email,
                'action' => $action,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error sending developer moderation email', [
                'developer_id' => $developer->id,
                'action' => $action,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function notifyDeveloperApproved(User $developer): void
    {
        if (! $developer->email) {
            return;
        }

        try {
            Log::info('Sending developer approval email', [
                'developer_id' => $developer->id,
                'to' => $developer->email,
            ]);
            Mail::to($developer->email)->send(
                new DeveloperApprovalNotification($developer)
            );
            Log::info('Developer approval email sent', [
                'developer_id' => $developer->id,
                'to' => $developer->email,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error sending developer approval email', [
                'developer_id' => $developer->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function notifyDeveloperRejected(User $developer, string $reason): void
    {
        if (! $developer->email) {
            return;
        }

        try {
            Log::info('Sending developer rejection email', [
                'developer_id' => $developer->id,
                'to' => $developer->email,
            ]);
            Mail::to($developer->email)->send(
                new DeveloperRejectionNotification($developer, $reason)
            );
            Log::info('Developer rejection email sent', [
                'developer_id' => $developer->id,
                'to' => $developer->email,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error sending developer rejection email', [
                'developer_id' => $developer->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function notifyDeveloperPaymentApproved(User $developer): void
    {
        if (! $developer->email) {
            return;
        }

        try {
            Log::info('Sending developer payment approval email', [
                'developer_id' => $developer->id,
                'to' => $developer->email,
            ]);
            Mail::to($developer->email)->send(
                new DeveloperPaymentApprovalNotification($developer)
            );
            Log::info('Developer payment approval email sent', [
                'developer_id' => $developer->id,
                'to' => $developer->email,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error sending developer payment approval email', [
                'developer_id' => $developer->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function notifyAdminDeveloperApprovalRequest(User $developer): void
    {
        $adminEmail = config('mail.admin_address');
        if (! $adminEmail) {
            return;
        }

        try {
            Log::info('Sending admin developer approval request email', [
                'developer_id' => $developer->id,
                'to' => $adminEmail,
            ]);
            Mail::to($adminEmail)->send(
                new AdminDeveloperApprovalRequestNotification($developer)
            );
            Log::info('Admin developer approval request email sent', [
                'developer_id' => $developer->id,
                'to' => $adminEmail,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error sending admin developer approval request email', [
                'developer_id' => $developer->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function notifyAdminPaymentApprovalRequest(User $developer): void
    {
        $adminEmail = config('mail.admin_address');
        if (! $adminEmail) {
            return;
        }

        try {
            Log::info('Sending admin payment approval request email', [
                'developer_id' => $developer->id,
                'to' => $adminEmail,
            ]);
            Mail::to($adminEmail)->send(
                new AdminDeveloperPaymentApprovalRequestNotification($developer)
            );
            Log::info('Admin payment approval request email sent', [
                'developer_id' => $developer->id,
                'to' => $adminEmail,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error sending admin payment approval request email', [
                'developer_id' => $developer->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function notifyUserModeration(User $user, string $action, ?string $reason = null): void
    {
        if (! $user->email) {
            return;
        }

        try {
            Log::info('Sending user moderation email', [
                'user_id' => $user->id,
                'to' => $user->email,
                'action' => $action,
            ]);
            Mail::to($user->email)->send(
                new UserModerationNotification($user, $action, $reason)
            );
            Log::info('User moderation email sent', [
                'user_id' => $user->id,
                'to' => $user->email,
                'action' => $action,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error sending user moderation email', [
                'user_id' => $user->id,
                'action' => $action,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function notifyWatchfaceModeration(Watchface $watchface, string $action, ?string $reason = null): void
    {
        try {
            $watchface->loadMissing('developer');
            $developer = $watchface->developer;
            if (! $developer || ! $developer->email) {
                return;
            }

            Mail::to($developer->email)->send(
                new WatchfaceModerationNotification($watchface, $developer, $action, $reason)
            );
        } catch (\Throwable $e) {
            Log::error('Error sending watchface moderation email', [
                'watchface_id' => $watchface->id,
                'action' => $action,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function notifyDeveloperReview(WatchfaceRating $rating, bool $updated = false): void
    {
        try {
            $rating->loadMissing(['watchface', 'user']);
            $watchface = $rating->watchface;
            if (! $watchface) {
                return;
            }

            $developer = User::find($watchface->developer_id);
            if (! $developer) {
                return;
            }

            $email = $developer->contact_email ?: $developer->email;
            if (! $email) {
                return;
            }

            Mail::to($email)->send(new DeveloperReviewNotification($rating, $updated));
        } catch (\Throwable $e) {
            Log::error('Error sending developer review notification', [
                'rating_id' => $rating->id,
                'updated' => $updated,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Уведомить пользователей (у которых в покупках/установках есть этот циферблат) о новой версии.
     * Отправка по notification_subscription_method (email/push/both). После отправки выставляется update_notified_at.
     */
    public function notifyWatchfaceUpdate(Watchface $watchface): void
    {
        try {
            $watchface->loadMissing('files.upload');
            $developer = User::find($watchface->developer_id);
            if (! $developer) {
                return;
            }

            $userIds = collect()
                ->merge(
                    WatchfaceSale::where('watchface_id', $watchface->id)
                        ->whereNull('refunded_at')
                        ->distinct()
                        ->pluck('user_id')
                )
                ->merge(
                    WatchfaceDownload::where('watchface_id', $watchface->id)
                        ->distinct()
                        ->pluck('user_id')
                )
                ->merge(
                    WatchfaceInstallation::where('watchface_id', $watchface->id)
                        ->where('status', 'installed')
                        ->distinct()
                        ->pluck('user_id')
                )
                ->unique()
                ->filter()
                ->values();

            $userIds = $userIds->reject(fn ($uid) => (int) $uid === (int) $watchface->developer_id)->values();

            $users = User::whereIn('id', $userIds->toArray())->get();

            foreach ($users as $user) {
                $method = $user->notification_subscription_method ?? 'email';

                if (in_array($method, ['email', 'both'], true) && $user->email) {
                    try {
                        Mail::to($user->email)->send(new WatchfaceUpdateNotification($watchface, $developer));
                    } catch (\Throwable $e) {
                        Log::error('Watchface update email failed', [
                            'user_id' => $user->id,
                            'watchface_id' => $watchface->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                if (in_array($method, ['push', 'both'], true)) {
                    $tokens = UserDevice::where('user_id', $user->id)
                        ->whereNotNull('push_token')
                        ->pluck('push_token')
                        ->filter()
                        ->unique()
                        ->values()
                        ->toArray();

                    if (! empty($tokens)) {
                        $imageUrl = $this->getPushImageUrl($watchface);
                        $title = 'Доступно обновление';
                        $body = $watchface->title ?? 'Циферблат';
                        $pushData = [
                            'type' => 'watchface_update',
                            'watchface_id' => (string) $watchface->id,
                            'slug' => $watchface->slug ?? '',
                        ];
                        if ($watchface->animated_icon_url) {
                            $pushData['animated_icon_url'] = $watchface->animated_icon_url;
                        }
                        $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData);
                    }
                }
            }

            $watchface->update_notified_at = now();
            $watchface->pending_update_uploaded_at = null; // уведомление по этой версии отправлено — кнопка станет неактивной
            $watchface->save();

            Log::info('Watchface update notifications sent', [
                'watchface_id' => $watchface->id,
                'recipients_count' => $users->count(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Error sending watchface update notifications', [
                'watchface_id' => $watchface->id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public function notifyUserReviewReply(WatchfaceRatingReply $reply, bool $updated = false): void
    {
        try {
            $reply->loadMissing(['rating.user', 'rating.watchface', 'developer']);
            $rating = $reply->rating;
            $user = $rating?->user;
            $watchface = $rating?->watchface;

            if (! $user || ! $watchface) {
                return;
            }

            $notificationMethod = $user->notification_subscription_method ?? 'email';

            if (in_array($notificationMethod, ['email', 'both'], true) && $user->email) {
                Mail::to($user->email)->send(new UserReviewReplyNotification($reply, $updated));
            }

            if (in_array($notificationMethod, ['push', 'both'], true)) {
                $watchface->loadMissing('files.upload');
                $imageUrl = $this->getPushImageUrl($watchface);
                $tokens = UserDevice::where('user_id', $user->id)
                    ->whereNotNull('push_token')
                    ->pluck('push_token')
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray();

                if (! empty($tokens)) {
                    $title = 'Ответ на ваш отзыв';
                    $body = $watchface->title ?? 'Циферблат';
                    $pushData = [
                        'type' => 'review_reply',
                        'watchface_id' => (string) $watchface->id,
                        'slug' => $watchface->slug ?? '',
                        'rating_id' => (string) $rating->id,
                    ];
                    $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData);
                }
            }
        } catch (\Throwable $e) {
            Log::error('Error sending user review reply notification', [
                'reply_id' => $reply->id,
                'updated' => $updated,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Push / in-app разработчику после модерации заявки в подборку.
     *
     * @param  'approved'|'rejected'  $result
     */
    public function notifyBannerApplicationModerationResult(?BannerWatchfaceApplication $application, string $result): void
    {
        if (! $application) {
            return;
        }

        try {
            $application->loadMissing(['developer', 'watchface:id,title,slug', 'banner:id,title,slug']);
            $user = $application->developer;
            if (! $user) {
                return;
            }

            $watchfaceTitle = $application->watchface?->title;
            $bannerTitle = $application->banner?->title;
            $bannerSlug = $application->banner?->slug;
            $watchfaceSlug = $application->watchface?->slug;

            if ($result === 'approved') {
                $title = 'Циферблат добавлен в подборку';
                $body = ($watchfaceTitle && $bannerTitle)
                    ? ('«'.$watchfaceTitle.'» одобрен для подборки «'.$bannerTitle.'»')
                    : 'Ваша заявка в подборку одобрена';
                $type = 'banner_application_approved';
            } else {
                $title = 'Заявка в подборку отклонена';
                $reason = trim((string) ($application->admin_comment ?? ''));
                $body = $reason !== ''
                    ? $reason
                    : (($watchfaceTitle && $bannerTitle)
                        ? ('«'.$watchfaceTitle.'» не принят в подборку «'.$bannerTitle.'»')
                        : 'Ваша заявка в подборку отклонена');
                $type = 'banner_application_rejected';
            }

            $data = [
                'type' => $type,
                'application_id' => (string) $application->id,
            ];
            if ($bannerSlug) {
                $data['banner_slug'] = $bannerSlug;
            }
            if ($watchfaceSlug) {
                $data['slug'] = $watchfaceSlug;
            }

            try {
                app(InAppNotificationService::class)->notify(
                    $user,
                    $type,
                    $title,
                    $body,
                    $data
                );
            } catch (\Throwable $e) {
                Log::warning('Banner application in-app notify failed', [
                    'application_id' => $application->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $tokens = UserDevice::where('user_id', $user->id)
                ->whereNotNull('push_token')
                ->pluck('push_token')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            if (! empty($tokens)) {
                $this->pushService->send($tokens, $title, $body, null, $data);
            }
        } catch (\Throwable $e) {
            Log::error('Error sending banner application moderation notification', [
                'application_id' => $application->id,
                'result' => $result,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Разработчику: результат жалобы на отзыв (колокольчик, пуш, бот отчётов).
     */
    public function notifyReviewComplaintResult(WatchfaceRatingComplaint $complaint): void
    {
        $complaint->loadMissing(['developer', 'watchface:id,title,slug']);
        $user = $complaint->developer;
        if (! $user) {
            return;
        }

        $notice = ReviewComplaintNotice::developerResult($complaint);
        $type = $complaint->status === WatchfaceRatingComplaint::STATUS_APPROVED
            ? 'review_complaint_approved'
            : 'review_complaint_rejected';
        $data = [
            'type' => $type,
            'complaint_id' => (string) $complaint->id,
            'url' => ReviewComplaintNotice::REVIEWS_URL,
        ];

        try {
            app(InAppNotificationService::class)->notify($user, $type, $notice['title'], $notice['body'], $data);
        } catch (\Throwable $e) {
            Log::warning('Review complaint in-app notify failed', [
                'complaint_id' => $complaint->id,
                'error' => $e->getMessage(),
            ]);
        }

        $tokens = UserDevice::where('user_id', $user->id)
            ->whereNotNull('push_token')
            ->pluck('push_token')
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        if ($tokens !== []) {
            try {
                $this->pushService->send($tokens, $notice['title'], $notice['body'], null, $data);
            } catch (\Throwable $e) {
                Log::warning('Review complaint push failed', [
                    'complaint_id' => $complaint->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        try {
            $this->telegramBotService->notifyDeveloperSalesMessage($user, $notice['text']);
        } catch (\Throwable $e) {
            Log::warning('Review complaint Telegram result failed', [
                'complaint_id' => $complaint->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            app(SalesMaxBot::class)->notifyDeveloperSalesMessage($user, $notice['text']);
        } catch (\Throwable $e) {
            Log::warning('Review complaint MAX result failed', [
                'complaint_id' => $complaint->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Разработчикам: открыт набор заявок в подборку (пуш, почта, боты отчётов).
     */
    public function notifyBannerApplicationsOpened(Banner $banner): void
    {
        if (! $banner->accepts_applications) {
            return;
        }

        $title = BannerApplicationsNotice::title($banner);
        $body = BannerApplicationsNotice::body($banner);
        $data = [
            'type' => 'banner_applications_open',
            'banner_id' => (string) $banner->id,
            'url' => BannerApplicationsNotice::APPLY_URL,
        ];
        $imageUrl = $this->ensureAbsoluteUrl($banner->image_url);

        $developers = User::query()
            ->whereNull('developer_banned_at')
            ->whereHas('roles', fn ($query) => $query->where('role', 'developer'));

        $developerIds = (clone $developers)->pluck('id');

        User::query()
            ->whereIn('id', $developerIds)
            ->orderBy('id')
            ->chunk(200, function ($users) use ($title, $body, $data, $imageUrl) {
                foreach ($users as $user) {
                    try {
                        app(InAppNotificationService::class)->notify(
                            $user,
                            'banner_applications_open',
                            $title,
                            $body,
                            $data,
                            $imageUrl
                        );
                    } catch (\Throwable $e) {
                        Log::warning('Banner applications open in-app failed', [
                            'user_id' => $user->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        $tokens = UserDevice::query()
            ->whereIn('user_id', $developerIds)
            ->whereNotNull('push_token')
            ->pluck('push_token')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($tokens !== []) {
            try {
                foreach (array_chunk($tokens, 500) as $chunk) {
                    $this->pushService->send($chunk, $title, $body, $imageUrl, $data);
                }
            } catch (\Throwable $e) {
                Log::error('Banner applications open push failed', [
                    'banner_id' => $banner->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        User::query()
            ->whereIn('id', $developerIds)
            ->whereNotNull('email')
            ->whereNull('email_marketing_opted_out_at')
            ->orderBy('id')
            ->chunk(200, function ($users) use ($banner) {
                foreach ($users as $user) {
                    try {
                        Mail::to($user->email)->send(new BannerApplicationsOpenNotification($banner));
                    } catch (\Throwable $e) {
                        Log::error('Banner applications open email failed', [
                            'user_id' => $user->id,
                            'banner_id' => $banner->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        $text = $title."\n".$body;
        try {
            app(TelegramBotService::class)->notifyDevelopersBannerApplicationsOpen($text);
        } catch (\Throwable $e) {
            Log::error('Banner applications open Telegram failed', [
                'banner_id' => $banner->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            app()->make(MaxBotService::class, ['botToken' => '', 'botType' => 'sales'])
                ->notifyDevelopersBannerApplicationsOpen($text);
        } catch (\Throwable $e) {
            Log::error('Banner applications open MAX failed', [
                'banner_id' => $banner->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Push автору обзора после модерации (approve / reject).
     *
     * @param  'approved'|'rejected'  $result
     */
    public function notifyShowcaseModerationResult(?Showcase $showcase, string $result): void
    {
        if (! $showcase) {
            return;
        }

        try {
            $showcase->loadMissing(['user', 'upload', 'watchface:id,title']);
            $user = $showcase->user;
            if (! $user) {
                return;
            }

            $tokens = UserDevice::where('user_id', $user->id)
                ->whereNotNull('push_token')
                ->pluck('push_token')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            if (empty($tokens)) {
                return;
            }

            $watchfaceTitle = $showcase->watchface?->title;
            $imageUrl = $this->normalizePushImageUrl(
                $showcase->thumbnailUrl() ?? ($showcase->isImage() ? $showcase->mediaUrl() : null)
            );

            if ($result === 'approved') {
                $title = 'Обзор опубликован';
                $body = $watchfaceTitle
                    ? ('Ваш обзор «'.$watchfaceTitle.'» одобрен и появился в ленте')
                    : 'Ваш обзор одобрен и появился в ленте';
                $pushData = [
                    'type' => 'showcase_approved',
                    'showcase_id' => (string) $showcase->id,
                    'navigate_to' => 'showcase',
                ];
            } else {
                $title = 'Обзор отклонён';
                $reason = trim((string) ($showcase->rejection_reason ?? ''));
                $body = $reason !== ''
                    ? $reason
                    : ($watchfaceTitle
                        ? ('Обзор «'.$watchfaceTitle.'» не прошёл модерацию')
                        : 'Ваш обзор не прошёл модерацию');
                $pushData = [
                    'type' => 'showcase_rejected',
                    'showcase_id' => (string) $showcase->id,
                    'navigate_to' => 'my_showcases',
                ];
            }

            $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData);
        } catch (\Throwable $e) {
            Log::error('Error sending showcase moderation push', [
                'showcase_id' => $showcase->id,
                'result' => $result,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Push автору обзора: новый лайк.
     */
    public function notifyShowcaseLiked(Showcase $showcase, User $actor): void
    {
        $this->notifyShowcaseEngagement($showcase, $actor, 'like');
    }

    /**
     * Push автору обзора: новый комментарий.
     */
    public function notifyShowcaseCommented(Showcase $showcase, User $actor, ?string $commentPreview = null): void
    {
        $this->notifyShowcaseEngagement($showcase, $actor, 'comment', $commentPreview);
    }

    /**
     * Push автору комментария: ответ на его сообщение.
     */
    public function notifyShowcaseCommentReply(
        Showcase $showcase,
        User $actor,
        ShowcaseComment $parent,
        ShowcaseComment $reply
    ): void {
        try {
            $parent->loadMissing('user');
            $recipient = $parent->user;
            if (! $recipient) {
                return;
            }

            if ((int) $recipient->id === (int) $actor->id) {
                return;
            }

            if (! ($recipient->notify_showcase_engagement ?? true)) {
                return;
            }

            $tokens = UserDevice::where('user_id', $recipient->id)
                ->whereNotNull('push_token')
                ->pluck('push_token')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            if (empty($tokens)) {
                return;
            }

            $showcase->loadMissing(['upload', 'watchface:id,title']);

            $actorName = trim((string) ($actor->name ?? ''));
            if ($actorName === '') {
                $actorName = 'Пользователь';
            }

            $preview = trim((string) $reply->body);
            if (mb_strlen($preview) > 80) {
                $preview = mb_substr($preview, 0, 77).'…';
            }

            $title = 'Ответ на ваш комментарий';
            $body = $preview !== ''
                ? ($actorName.': '.$preview)
                : ($actorName.' ответил(а) на ваш комментарий');

            $imageUrl = $this->normalizePushImageUrl(
                $showcase->thumbnailUrl() ?? ($showcase->isImage() ? $showcase->mediaUrl() : null)
            );

            $pushData = [
                'type' => 'showcase_comment_reply',
                'showcase_id' => (string) $showcase->id,
                'comment_id' => (string) $reply->id,
                'parent_comment_id' => (string) $parent->id,
                'navigate_to' => 'showcase',
                'open_comments' => '1',
            ];

            $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData);
        } catch (\Throwable $e) {
            Log::error('Error sending showcase comment reply push', [
                'showcase_id' => $showcase->id,
                'parent_id' => $parent->id,
                'reply_id' => $reply->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Push разработчику циферблата: на его циферблат опубликовали обзор.
     */
    public function notifyDeveloperWatchfaceShowcase(Showcase $showcase): void
    {
        try {
            $showcase->loadMissing(['user:id,name', 'upload', 'watchface:id,title,slug,developer_id']);
            $watchface = $showcase->watchface;
            if (! $watchface || ! $watchface->developer_id) {
                return;
            }

            // не уведомлять, если обзор сделал сам разработчик
            if ((int) $showcase->user_id === (int) $watchface->developer_id) {
                return;
            }

            $developer = User::query()->find($watchface->developer_id);
            if (! $developer || ! ($developer->notify_watchface_showcase ?? true)) {
                return;
            }

            $tokens = UserDevice::where('user_id', $developer->id)
                ->whereNotNull('push_token')
                ->pluck('push_token')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            if (empty($tokens)) {
                return;
            }

            $authorName = trim((string) ($showcase->user?->name ?? ''));
            $watchfaceTitle = $watchface->title ?: 'циферблат';
            $title = 'Новый обзор на ваш циферблат';
            $body = $authorName !== ''
                ? ($authorName.' опубликовал(а) обзор «'.$watchfaceTitle.'»')
                : ('На циферблат «'.$watchfaceTitle.'» опубликовали обзор');

            $imageUrl = $this->normalizePushImageUrl(
                $showcase->thumbnailUrl() ?? ($showcase->isImage() ? $showcase->mediaUrl() : null)
            );

            $pushData = [
                'type' => 'watchface_showcase',
                'showcase_id' => (string) $showcase->id,
                'watchface_id' => (string) $watchface->id,
                'slug' => (string) ($watchface->slug ?? ''),
                'navigate_to' => 'showcase',
            ];

            $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData);
        } catch (\Throwable $e) {
            Log::error('Error sending developer watchface showcase push', [
                'showcase_id' => $showcase->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  'like'|'comment'  $kind
     */
    private function notifyShowcaseEngagement(
        Showcase $showcase,
        User $actor,
        string $kind,
        ?string $commentPreview = null
    ): void {
        try {
            $showcase->loadMissing(['user', 'upload', 'watchface:id,title']);
            $owner = $showcase->user;
            if (! $owner) {
                return;
            }

            if ((int) $owner->id === (int) $actor->id) {
                return;
            }

            if (! ($owner->notify_showcase_engagement ?? true)) {
                return;
            }

            $tokens = UserDevice::where('user_id', $owner->id)
                ->whereNotNull('push_token')
                ->pluck('push_token')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            if (empty($tokens)) {
                return;
            }

            $actorName = trim((string) ($actor->name ?? ''));
            if ($actorName === '') {
                $actorName = 'Пользователь';
            }

            $watchfaceTitle = $showcase->watchface?->title;
            $imageUrl = $this->normalizePushImageUrl(
                $showcase->thumbnailUrl() ?? ($showcase->isImage() ? $showcase->mediaUrl() : null)
            );

            if ($kind === 'like') {
                $title = 'Новый лайк на обзор';
                $body = $watchfaceTitle
                    ? ($actorName.' оценил(а) ваш обзор «'.$watchfaceTitle.'»')
                    : ($actorName.' оценил(а) ваш обзор');
                $type = 'showcase_like';
            } else {
                $title = 'Новый комментарий к обзору';
                $preview = trim((string) $commentPreview);
                if (mb_strlen($preview) > 80) {
                    $preview = mb_substr($preview, 0, 77).'…';
                }
                $body = $preview !== ''
                    ? ($actorName.': '.$preview)
                    : ($actorName.' оставил(а) комментарий к вашему обзору');
                $type = 'showcase_comment';
            }

            $pushData = [
                'type' => $type,
                'showcase_id' => (string) $showcase->id,
                'navigate_to' => 'showcase',
            ];

            $this->sendPushWithInbox($tokens, $title, $body, $imageUrl, $pushData);
        } catch (\Throwable $e) {
            Log::error('Error sending showcase engagement push', [
                'showcase_id' => $showcase->id,
                'kind' => $kind,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * URL изображения для push/email/мессенджеров.
     */
    public function getWatchfaceNotificationImageUrl(Watchface $watchface): ?string
    {
        return $this->getPushImageUrl($watchface);
    }

    /**
     * URL изображения для push/email:
     * 1) отдельная картинка push_notification;
     * 2) иначе баннер с иконкой циферблата в экране часов на шаблоне;
     * 3) иначе icon → banner → screenshot → watch_screenshot.
     * Сборка URL через config (корректно в artisan/cron без HTTP-запроса).
     */
    private function getPushImageUrl(Watchface $watchface): ?string
    {
        $watchface->loadMissing('files.upload');
        $files = $watchface->files ?? collect();

        $pushFiles = \App\Support\WatchfaceLocale::pickLocalizedFiles($files, 'push_notification', \App\Support\WatchfaceLocale::DEFAULT);
        $pushFile = $pushFiles->first();
        if ($pushFile) {
            // Только реальный файл на диске: иначе после «удаления» в UI запись/URL
            // могли остаться и уведомления продолжали слать старую картинку.
            $fromUpload = $this->buildWatchfaceFileImageUrlFromUpload($pushFile);
            $normalized = $this->normalizePushImageUrl($fromUpload);
            if ($normalized) {
                return $normalized;
            }
        }

        // Нет картинки для уведомлений — собираем баннер с иконкой в циферблате часов.
        try {
            $composed = $this->pushBannerComposer->composeForWatchface($watchface);
            $composedUrl = $this->normalizePushImageUrl($composed);
            if ($composedUrl) {
                return $composedUrl;
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to compose push notification banner', [
                'watchface_id' => $watchface->id,
                'error' => $e->getMessage(),
            ]);
        }

        $priority = ['icon', 'watch_screenshot', 'screenshot', 'aod_screenshot'];

        foreach ($priority as $type) {
            $file = $files->firstWhere('type', $type);
            if (! $file) {
                continue;
            }

            $url = $this->resolveWatchfaceFileImageUrl($file);
            if ($url) {
                return $this->normalizePushImageUrl($url);
            }
        }

        return null;
    }

    private function resolveWatchfaceFileImageUrl(\App\Models\WatchfaceFile $file): ?string
    {
        // В cron/CLI accessor url может отдавать localhost — сначала собираем из upload.
        $fromUpload = $this->buildWatchfaceFileImageUrlFromUpload($file);
        if ($fromUpload) {
            return $fromUpload;
        }

        foreach ([
            $file->thumbnail_url ?? null,
            $file->url ?? null,
        ] as $candidate) {
            $normalized = $this->normalizePushImageUrl($candidate);
            if ($normalized) {
                return $normalized;
            }
        }

        return null;
    }

    private function buildWatchfaceFileImageUrlFromUpload(\App\Models\WatchfaceFile $file): ?string
    {
        if (! $file->upload) {
            return null;
        }

        $base = $this->notificationAssetBaseUrl();
        $upload = $file->upload;
        $type = $file->type;
        $isImage = in_array($type, ['icon', 'banner', 'screenshot', 'watch_screenshot', 'aod_screenshot', 'push_notification'], true);

        // FCM/Android надёжно показывает JPEG/PNG; WebP — только fallback.
        $candidates = [];
        if ($isImage && $upload->filename && $this->isFcmFriendlyImageFilename($upload->filename)) {
            $candidates[] = $upload->filename;
        }
        if ($type === 'icon' && $upload->small_thumbnail_filename && $this->isFcmFriendlyImageFilename($upload->small_thumbnail_filename)) {
            $candidates[] = $upload->small_thumbnail_filename;
        }
        if ($isImage && $upload->thumbnail_filename && $this->isFcmFriendlyImageFilename($upload->thumbnail_filename)) {
            $candidates[] = $upload->thumbnail_filename;
        }
        if ($isImage && $upload->optimized_filename) {
            $candidates[] = $upload->optimized_filename;
        }
        if ($upload->filename) {
            $candidates[] = $upload->filename;
        }

        foreach ($candidates as $filename) {
            // Не отдаём URL «мёртвых» файлов (например push_notification удалили с диска, а запись осталась).
            $local = storage_path('app/public/uploads/'.$filename);
            if (! is_file($local)) {
                continue;
            }
            $url = $this->normalizePushImageUrl($base.'/storage/uploads/'.$filename);
            if ($url) {
                return $url;
            }
        }

        return null;
    }

    private function isFcmFriendlyImageFilename(string $filename): bool
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($ext, ['jpg', 'jpeg', 'png', 'bmp'], true);
    }

    /**
     * Публичный HTTPS-URL для FCM/Telegram (переписывает localhost и относительные пути).
     */
    private function normalizePushImageUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $url = trim($url);

        if (preg_match('~/storage/uploads/([^?#]+)~', $url, $matches)) {
            $filename = trim($matches[1]);
            $encoded = rawurlencode(rawurldecode($filename));

            return $this->notificationAssetBaseUrl().'/storage/uploads/'.$encoded;
        }

        if (! Str::startsWith($url, ['http://', 'https://'])) {
            return $this->normalizePushImageUrl($this->ensureAbsoluteUrl($url));
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (! $host || in_array(strtolower($host), ['localhost', '127.0.0.1', '0.0.0.0'], true)) {
            return null;
        }

        return preg_replace('#^http://#i', 'https://', $url) ?? $url;
    }

    private function notificationAssetBaseUrl(): string
    {
        return rtrim(
            config('app.asset_url')
                ?? config('app.frontend_url')
                ?? config('app.url')
                ?? 'https://watchapps.ru',
            '/'
        );
    }

    private function ensureAbsoluteUrl(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        if (Str::startsWith($url, ['http://', 'https://'])) {
            return $url;
        }

        $baseUrl = config('app.url') ?: config('app.frontend_url', 'https://watchapps.ru');

        return rtrim($baseUrl, '/').'/'.ltrim($url, '/');
    }

    private function broadcastToTelegram(Watchface $watchface, User $developer, string $type): void
    {
        try {
            $broadcastBot = $this->getBroadcastBotService();

            if (! $broadcastBot->isEnabled()) {
                Log::info('Telegram broadcast bot is not enabled, skipping', [
                    'watchface_id' => $watchface->id,
                    'type' => $type,
                ]);

                return;
            }

            $watchface->loadMissing('files.upload');
            $imageUrl = $this->getPushImageUrl($watchface);
            $discountPercent = null;
            $discountPriceRub = null;
            if ($type === 'discount') {
                $discountPercent = $watchface->discount_percent ?? $watchface->discountPercentage ?? null;
                if (! $discountPercent && $watchface->discount_price && $watchface->price > 0) {
                    $discountPercent = (int) round((($watchface->price - $watchface->discount_price) / $watchface->price) * 100);
                }
                $discountPriceRub = $watchface->discount_price !== null ? (int) $watchface->discount_price : null;
            }

            $broadcastBot->broadcastWatchface(
                $watchface->title ?? 'Циферблат',
                $developer->brand_name ?? $developer->name ?? 'Разработчик',
                $watchface->slug ?? (string) $watchface->id,
                $developer->id,
                $imageUrl,
                $type,
                $discountPercent,
                $watchface->is_free ?? false,
                $discountPriceRub,
                BroadcastIcon::video($watchface)
            );
        } catch (\Throwable $e) {
            Log::error('Error broadcasting to Telegram', [
                'watchface_id' => $watchface->id,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function getBroadcastBotService(): TelegramBotService
    {
        $token = config('services.telegram.broadcast_bot_token', '');

        return new TelegramBotService($token, 'broadcast');
    }

    /**
     * Переотправить в Telegram пост о последнем опубликованном циферблате (с кнопками).
     */
    public function resendLastWatchfaceToTelegram(): bool
    {
        $watchface = Watchface::where('status', 'published')
            ->whereNotNull('first_published_at')
            ->with(['developer', 'files.upload'])
            ->orderByDesc('first_published_at')
            ->first();

        if (! $watchface || ! $watchface->developer) {
            Log::warning('No published watchface found for Telegram resend');

            return false;
        }

        $type = $watchface->hasActiveDiscount() ? 'discount' : 'new_watchface';
        $this->broadcastToTelegram($watchface, $watchface->developer, $type);
        Log::info('Telegram resend completed', ['watchface_id' => $watchface->id, 'type' => $type]);

        return true;
    }

    public function resendLastWatchfaceToMax(): bool
    {
        $watchface = Watchface::where('status', 'published')
            ->whereNotNull('first_published_at')
            ->with(['developer', 'files.upload'])
            ->orderByDesc('first_published_at')
            ->first();

        if (! $watchface || ! $watchface->developer) {
            Log::warning('No published watchface found for MAX resend');

            return false;
        }

        $type = $watchface->hasActiveDiscount() ? 'discount' : 'new_watchface';
        $this->broadcastToMax($watchface, $watchface->developer, $type);
        Log::info('MAX resend completed', ['watchface_id' => $watchface->id, 'type' => $type]);

        return true;
    }

    private function broadcastToMax(Watchface $watchface, User $developer, string $type): void
    {
        try {
            $broadcastBot = $this->getMaxBroadcastBotService();

            if (! $broadcastBot->isEnabled()) {
                Log::info('MAX bot is not enabled, skipping broadcast', [
                    'watchface_id' => $watchface->id,
                    'type' => $type,
                ]);

                return;
            }

            // Загружаем файлы перед получением изображения
            $watchface->loadMissing('files.upload');
            $imageUrl = $this->getPushImageUrl($watchface);
            $discountPercent = null;
            $discountPriceRub = null;
            if ($type === 'discount') {
                $discountPercent = $watchface->discount_percent ?? $watchface->discountPercentage ?? null;
                if (! $discountPercent && $watchface->discount_price && $watchface->price > 0) {
                    $discountPercent = (int) round((($watchface->price - $watchface->discount_price) / $watchface->price) * 100);
                }
                $discountPriceRub = $watchface->discount_price !== null ? (int) $watchface->discount_price : null;
            }

            Log::info('Broadcasting to MAX', [
                'watchface_id' => $watchface->id,
                'type' => $type,
                'discount_percent' => $discountPercent,
                'discount_price_rub' => $discountPriceRub,
            ]);

            $broadcastBot->broadcastWatchface(
                $watchface->title ?? 'Циферблат',
                $developer->brand_name ?? $developer->name ?? 'Разработчик',
                $watchface->slug ?? (string) $watchface->id,
                $developer->id,
                $imageUrl,
                $type,
                $discountPercent,
                $watchface->is_free ?? false,
                $discountPriceRub,
                BroadcastIcon::video($watchface)
            );

            Log::info('MAX broadcast completed', [
                'watchface_id' => $watchface->id,
                'type' => $type,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error broadcasting to MAX', [
                'watchface_id' => $watchface->id,
                'type' => $type,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    private function getMaxBroadcastBotService(): MaxBotService
    {
        $token = config('services.max.bot_token', '');

        return new MaxBotService($token, 'broadcast');
    }

    private function broadcastToVk(Watchface $watchface, User $developer, string $type): void
    {
        try {
            $vkService = app(VkService::class);

            if (! $vkService->isAvailable()) {
                Log::info('VK service is not available, skipping broadcast', [
                    'watchface_id' => $watchface->id,
                    'type' => $type,
                ]);

                return;
            }

            // Загружаем файлы перед получением изображения
            $watchface->loadMissing('files.upload');
            $imagePath = $this->getVkImagePath($watchface);

            Log::info('VK image path check', [
                'watchface_id' => $watchface->id,
                'image_path' => $imagePath,
                'files_count' => $watchface->files->count(),
                'file_types' => $watchface->files->pluck('type')->toArray(),
            ]);

            $discountPercent = null;
            if ($type === 'discount') {
                $discountPercent = $watchface->discount_percent ?? $watchface->discountPercentage ?? null;
                if (! $discountPercent && $watchface->discount_price && $watchface->price > 0) {
                    $discountPercent = round((($watchface->price - $watchface->discount_price) / $watchface->price) * 100);
                }
            }

            $message = $this->formatVkMessage($watchface, $developer, $type, $discountPercent);

            Log::info('Broadcasting to VK', [
                'watchface_id' => $watchface->id,
                'type' => $type,
                'discount_percent' => $discountPercent,
                'has_image' => ! empty($imagePath),
            ]);

            $gif = BroadcastIcon::gif($watchface);
            $attachment = $gif ? $vkService->uploadAnimation($gif) : null;
            if ($attachment) {
                $result = $vkService->postToWall($message, [$attachment], true);
            } elseif ($imagePath) {
                $result = $vkService->postWithPhoto($message, $imagePath, true);
            } else {
                $result = $vkService->postToWall($message, [], true);
            }

            if ($result) {
                Log::info('VK broadcast completed', [
                    'watchface_id' => $watchface->id,
                    'type' => $type,
                    'post_id' => $result['post_id'] ?? null,
                ]);
            } else {
                Log::warning('VK broadcast failed', [
                    'watchface_id' => $watchface->id,
                    'type' => $type,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Error broadcasting to VK', [
                'watchface_id' => $watchface->id,
                'type' => $type,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Форматирование сообщения для ВК
     */
    private function formatVkMessage(Watchface $watchface, User $developer, string $type, ?int $discountPercent = null): string
    {
        $headline = $type === 'discount'
            ? '🔥 Скидка на циферблат в Watch Apps'
            : '🎨 Новый циферблат в Watch Apps';

        $mainLine = $type === 'discount'
            ? sprintf(
                'Скидка %s на циферблат "%s" от %s доступна в Watch Apps!',
                $discountPercent ? $discountPercent.'%' : 'на',
                e($watchface->title ?? 'Циферблат'),
                e($developer->brand_name ?? $developer->name ?? 'Разработчик')
            )
            : sprintf(
                'Новый циферблат "%s" от %s доступен в Watch Apps!',
                e($watchface->title ?? 'Циферблат'),
                e($developer->brand_name ?? $developer->name ?? 'Разработчик')
            );

        $watchfaceUrl = $this->buildWatchfaceUrl($watchface->slug ?? (string) $watchface->id);
        $developerUrl = $this->buildDeveloperUrl($developer->id);

        $priceInfo = '';
        if ($type === 'discount' && ($watchface->discount_price !== null || $discountPercent !== null)) {
            $parts = [];
            if ($discountPercent !== null) {
                $parts[] = "Скидка: {$discountPercent}%";
            }
            if ($watchface->discount_price !== null && $watchface->price > 0) {
                $parts[] = sprintf('Цена: %s ₽ → %s ₽', $watchface->price, $watchface->discount_price);
            } elseif ($watchface->discount_price !== null) {
                $parts[] = sprintf('Цена со скидкой: %s ₽', $watchface->discount_price);
            }
            $priceInfo = "\n💰 ".implode('. ', $parts);
        } elseif ($watchface->price > 0) {
            $priceInfo = sprintf("\n💰 Цена: %s ₽", $watchface->price);
        } else {
            $priceInfo = "\n💰 Бесплатно";
        }

        $description = '';
        if ($watchface->description) {
            $description = "\n\n".mb_substr(strip_tags($watchface->description), 0, 300);
            if (mb_strlen($watchface->description) > 300) {
                $description .= '...';
            }
        }

        return implode("\n", [
            $headline,
            $mainLine,
            $priceInfo,
            $description,
            "\n📲 Посмотреть циферблат: {$watchfaceUrl}",
            "🔔 Подписаться на автора: {$developerUrl}",
        ]);
    }

    /**
     * Получение пути к изображению для ВК
     */
    private function getVkImagePath(Watchface $watchface): ?string
    {
        if ($custom = BroadcastIcon::customImage($watchface)) {
            return Storage::disk('public')->path('uploads/'.$custom);
        }
        $files = $watchface->files ?? collect();

        try {
            $composedUrl = $this->pushBannerComposer->composeForWatchface($watchface);
            if ($composedUrl && preg_match('~/storage/uploads/([^?#]+)~', $composedUrl, $m)) {
                $path = Storage::disk('public')->path('uploads/'.rawurldecode($m[1]));
                if (is_file($path)) {
                    return $path;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('VK image: compose banner failed', [
                'watchface_id' => $watchface->id,
                'error' => $e->getMessage(),
            ]);
        }

        $file = $files->firstWhere('type', 'icon')
            ?? $files->firstWhere('type', 'watch_screenshot')
            ?? $files->firstWhere('type', 'screenshot');

        if (! $file || ! $file->upload) {
            return null;
        }

        return $this->localPathForUpload($file);
    }

    private function localPathForUpload(\App\Models\WatchfaceFile $file): ?string
    {
        $upload = $file->upload;
        if (! $upload) {
            return null;
        }

        $isImage = in_array($file->type, ['icon', 'banner', 'screenshot', 'watch_screenshot', 'aod_screenshot', 'push_notification'], true);
        if ($isImage && $upload->optimized_filename) {
            $path = Storage::disk('public')->path('uploads/'.$upload->optimized_filename);
            if (file_exists($path)) {
                return $path;
            }
        }

        if ($upload->filename) {
            $path = Storage::disk('public')->path('uploads/'.$upload->filename);
            if (file_exists($path)) {
                return $path;
            }
        }

        if ($upload->thumbnail_filename) {
            $path = Storage::disk('public')->path('uploads/'.$upload->thumbnail_filename);
            if (file_exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Построение URL циферблата
     */
    private function buildWatchfaceUrl(string $slug): string
    {
        $base = config('app.frontend_url') ?? config('app.url');
        $base = rtrim($base ?? 'https://watchapps.ru', '/');

        return $base.'/watchface/'.ltrim($slug, '/');
    }

    /**
     * Построение URL разработчика
     */
    private function buildDeveloperUrl(int $developerId): string
    {
        $base = config('app.frontend_url') ?? config('app.url');
        $base = rtrim($base ?? 'https://watchapps.ru', '/');

        return $base.'/developer/'.$developerId;
    }

    /**
     * FCM + запись в колокольчик (in-app) для владельцев токенов.
     *
     * @param  array<string>  $tokens
     * @param  array<string, mixed>  $data
     */
    private function sendPushWithInbox(
        array $tokens,
        string $title,
        string $body,
        ?string $imageUrl,
        array $data,
        bool $requireImage = false
    ): void {
        $this->pushService->send($tokens, $title, $body, $imageUrl, $data, $requireImage);

        $type = (string) ($data['type'] ?? 'notification');
        try {
            app(InAppNotificationService::class)->notifyByPushTokens(
                $tokens,
                $type,
                $title,
                $body,
                $data,
                $imageUrl
            );
        } catch (\Throwable $e) {
            Log::warning('In-app notification after push failed', [
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
