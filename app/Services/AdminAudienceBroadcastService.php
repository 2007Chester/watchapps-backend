<?php

namespace App\Services;

use App\Mail\AdminAudienceBroadcastMail;
use App\Models\MaxChat;
use App\Models\TelegramChat;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class AdminAudienceBroadcastService
{
    public function __construct(
        private PushNotificationService $pushService,
        private InAppNotificationService $inbox,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function send(string $audience, string $title, string $body, ?string $url, ?string $imageUrl): array
    {
        $url = $this->blankToNull($url);
        $imageUrl = $this->blankToNull($imageUrl);
        $data = array_filter([
            'type' => 'admin_broadcast',
            'url' => $url,
        ]);

        $tokens = $this->pushTokens($audience);
        if ($tokens !== []) {
            $this->pushService->send($tokens, $title, $body, $imageUrl, $data);
        }

        $emailSent = $this->sendEmails($audience, $title, $body, $url, $imageUrl);
        $inApp = $this->inbox->notifyMany(
            $this->recipientIds($audience),
            'admin_broadcast',
            $title,
            $body,
            $data,
            $imageUrl
        );

        $groups = $audience === 'all'
            ? $this->sendToGroups($title, $body, $url, $imageUrl)
            : ['telegram_chats' => 0, 'max_chats' => 0, 'vk' => false];
        $reportBots = $audience === 'developers'
            ? $this->sendToDeveloperReportBots($title, $body, $url, $imageUrl)
            : ['telegram_chats' => 0, 'max_chats' => 0];

        $stats = [
            'audience' => $audience,
            'push_tokens' => count($tokens),
            'email_sent' => $emailSent,
            'in_app' => $inApp,
            'groups' => $audience === 'all',
            'report_bots' => $audience === 'developers',
            'telegram_chats' => $audience === 'developers' ? $reportBots['telegram_chats'] : $groups['telegram_chats'],
            'max_chats' => $audience === 'developers' ? $reportBots['max_chats'] : $groups['max_chats'],
            'vk' => $groups['vk'],
        ];

        Log::info('Admin audience broadcast finished', $stats);

        return $stats;
    }

    /**
     * @return list<string>
     */
    private function pushTokens(string $audience): array
    {
        $query = UserDevice::query()
            ->whereNotNull('user_devices.push_token')
            ->where('user_devices.push_token', '!=', '')
            ->join('users', 'users.id', '=', 'user_devices.user_id')
            ->whereNull('users.banned_at');

        $this->applyAudience($query, $audience, forPush: true);

        return $query
            ->pluck('user_devices.push_token')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function sendEmails(string $audience, string $title, string $body, ?string $url, ?string $imageUrl): int
    {
        $sent = 0;

        $this->emailQuery($audience)
            ->select(['users.id', 'users.email'])
            ->orderBy('users.id')
            ->chunkById(200, function ($users) use (&$sent, $title, $body, $url, $imageUrl) {
                foreach ($users as $user) {
                    if (! is_string($user->email) || $user->email === '') {
                        continue;
                    }
                    try {
                        Mail::to($user->email)->send(new AdminAudienceBroadcastMail(
                            title: $title,
                            bodyText: $body,
                            url: $url,
                            imageUrl: $imageUrl,
                        ));
                        $sent++;
                    } catch (\Throwable $e) {
                        Log::error('Admin audience broadcast email failed', [
                            'user_id' => $user->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }, 'users.id', 'id');

        return $sent;
    }

    /**
     * @return list<int>
     */
    private function recipientIds(string $audience): array
    {
        $query = User::query()->whereNull('banned_at');
        $this->applyAudience($query, $audience, forPush: false);

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function emailQuery(string $audience): Builder
    {
        $query = User::query()
            ->whereNull('users.banned_at')
            ->whereNotNull('users.email')
            ->where('users.email', '!=', '')
            ->whereNull('users.email_marketing_opted_out_at');

        if ($audience === 'all') {
            $query->whereNotNull('users.email_verified_at')
                ->whereIn('users.notification_subscription_method', ['email', 'both']);
        } else {
            $this->applyDeveloper($query);
        }

        return $query;
    }

    private function applyAudience(Builder $query, string $audience, bool $forPush): void
    {
        if ($audience === 'developers') {
            $this->applyDeveloper($query);

            return;
        }

        if ($forPush) {
            $query->whereIn('users.notification_subscription_method', ['push', 'both']);
        }
    }

    private function applyDeveloper(Builder $query): void
    {
        $query->whereNull('users.developer_banned_at')
            ->whereExists(function ($roles) {
                $roles->selectRaw('1')
                    ->from('user_roles')
                    ->whereColumn('user_roles.user_id', 'users.id')
                    ->where('user_roles.role', 'developer');
            });
    }

    /**
     * Боты отчётов разработчиков (Telegram и MAX, bot_type sales).
     *
     * @return array{telegram_chats: int, max_chats: int}
     */
    public function sendToDeveloperReportBots(string $title, string $body, ?string $url, ?string $imageUrl): array
    {
        if (app()->environment('testing')) {
            return ['telegram_chats' => 0, 'max_chats' => 0];
        }

        $text = $title."\n\n".$body;
        $html = '<b>'.e($title)."</b>\n\n".e($body);
        $markup = null;
        if ($url) {
            $text .= "\n\n".$url;
            $html .= "\n\n".e($url);
            $markup = [
                'inline_keyboard' => [
                    [['text' => 'Открыть', 'url' => $url]],
                ],
            ];
        }

        return [
            'telegram_chats' => $this->sendTelegramReports($html, $imageUrl, $markup),
            'max_chats' => $this->sendMaxReports($text, $imageUrl, $url),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $markup
     */
    private function sendTelegramReports(string $html, ?string $imageUrl, ?array $markup): int
    {
        $bot = app(TelegramBotService::class);
        if (! $bot->isEnabled()) {
            return 0;
        }

        $sent = 0;
        foreach ($this->developerReportChats(TelegramChat::class) as $chat) {
            try {
                if ($bot->sendDirectMessage($chat, $html, $imageUrl, true, $markup)) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                Log::error('Admin audience broadcast Telegram report failed', [
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    private function sendMaxReports(string $text, ?string $imageUrl, ?string $url): int
    {
        $bot = app(SalesMaxBot::class);
        if (! $bot->isEnabled()) {
            return 0;
        }

        $buttons = $url ? [['text' => 'Открыть', 'url' => $url]] : [];
        $sent = 0;
        foreach ($this->developerReportChats(MaxChat::class) as $chat) {
            try {
                if ($bot->sendDirectMessageWithLinks($chat, $text, $imageUrl, $buttons)) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                Log::error('Admin audience broadcast MAX report failed', [
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    /**
     * @param  class-string<TelegramChat|MaxChat>  $model
     * @return \Illuminate\Support\Collection<int, TelegramChat|MaxChat>
     */
    private function developerReportChats(string $model)
    {
        $developerIds = User::query()
            ->whereNull('banned_at')
            ->whereNull('developer_banned_at')
            ->whereExists(function ($roles) {
                $roles->selectRaw('1')
                    ->from('user_roles')
                    ->whereColumn('user_roles.user_id', 'users.id')
                    ->where('user_roles.role', 'developer');
            })
            ->select('id');

        return $model::query()
            ->where('bot_type', 'sales')
            ->where('is_active', true)
            ->where('sales_reports_enabled', true)
            ->whereIn('developer_id', $developerIds)
            ->get();
    }

    /**
     * @return array{telegram_chats: int, max_chats: int, vk: bool}
     */
    private function sendToGroups(string $title, string $body, ?string $url, ?string $imageUrl): array
    {
        if (app()->environment('testing')) {
            return ['telegram_chats' => 0, 'max_chats' => 0, 'vk' => false];
        }

        return [
            'telegram_chats' => $this->sendTelegram($title, $body, $url, $imageUrl),
            'max_chats' => $this->sendMax($title, $body, $url, $imageUrl),
            'vk' => $this->sendVk($title, $body, $url, $imageUrl),
        ];
    }

    private function sendTelegram(string $title, string $body, ?string $url, ?string $imageUrl): int
    {
        $token = (string) config('services.telegram.broadcast_bot_token', '');
        if ($token === '') {
            return 0;
        }

        $bot = new TelegramBotService($token, 'broadcast');
        if (! $bot->isEnabled()) {
            return 0;
        }

        $text = '<b>'.e($title)."</b>\n\n".e($body);
        $markup = null;
        if ($url) {
            $text .= "\n\n".e($url);
            $markup = [
                'inline_keyboard' => [
                    [['text' => 'Открыть', 'url' => $url]],
                ],
            ];
        }

        $sent = 0;
        $chats = TelegramChat::query()
            ->where('bot_type', 'broadcast')
            ->where('is_active', true)
            ->get();

        foreach ($chats as $chat) {
            try {
                $bot->sendDirectMessage($chat, $text, $imageUrl, true, $markup);
                $sent++;
            } catch (\Throwable $e) {
                Log::error('Admin audience broadcast Telegram failed', [
                    'chat_id' => $chat->chat_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    private function sendMax(string $title, string $body, ?string $url, ?string $imageUrl): int
    {
        $token = (string) config('services.max.bot_token', '');
        if ($token === '') {
            return 0;
        }

        $bot = new MaxBotService($token, 'broadcast');
        $buttons = $url ? [['text' => 'Открыть', 'url' => $url]] : [];

        return $bot->broadcastAnnouncement("{$title}\n\n{$body}", $imageUrl, $buttons);
    }

    private function sendVk(string $title, string $body, ?string $url, ?string $imageUrl): bool
    {
        $token = (string) config('services.vk.access_token', '');
        $groupId = (int) config('services.vk.group_id', 0);
        if ($token === '' || $groupId === 0) {
            return false;
        }

        $message = $title."\n\n".$body;
        if ($url) {
            $message .= "\n\n".$url;
        }

        $attachments = [];
        $localImage = $imageUrl ? $this->localUploadPath($imageUrl) : null;
        if ($localImage) {
            try {
                $photo = app(VkService::class)->uploadPhoto($localImage);
                if (is_string($photo) && $photo !== '') {
                    $attachments[] = $photo;
                }
            } catch (\Throwable $e) {
                Log::warning('Admin audience broadcast VK photo failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $result = app(VkService::class)->postToWall($message, $attachments);

        return is_array($result);
    }

    private function localUploadPath(string $imageUrl): ?string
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

    private function blankToNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
