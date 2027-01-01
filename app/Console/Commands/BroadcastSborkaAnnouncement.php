<?php

namespace App\Console\Commands;

use App\Mail\AppAnnouncementNotification;
use App\Models\TelegramChat;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\InAppNotificationService;
use App\Services\MaxBotService;
use App\Services\PushNotificationService;
use App\Services\TelegramBotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Рассылка о новом разделе «Сборка».
 * Сначала: --test (только админу), после подтверждения — без флага (всем).
 */
class BroadcastSborkaAnnouncement extends Command
{
    protected $signature = 'watchapps:broadcast-sborka
                            {--test : Отправить только тестовому админу (email 2007chester@mail.ru)}
                            {--admin-email=2007chester@mail.ru : Email получателя теста}
                            {--skip-push : Не слать push}
                            {--skip-email : Не слать email}
                            {--skip-telegram : Не слать в Telegram broadcast-чаты}
                            {--skip-max : Не слать в MAX broadcast-чаты}
                            {--only-max : Только MAX (без push/email/Telegram)}';

    protected $description = 'Рассылка: новая версия Watch Apps — раздел «Сборка»';

    public function handle(PushNotificationService $pushService, InAppNotificationService $inbox): int
    {
        // Картинка от заказчика (новый URL — без кэша старых версий).
        $imageUrl = 'https://watchapps.ru/storage/uploads/broadcasts/sborka-promo-user-v2-20260722.jpg';
        $ctaUrl = 'https://watchapps.ru/constructor';
        $playStoreUrl = 'https://play.google.com/store/apps/details?id=com.watchapps.app';
        $title = 'Новая версия Watch Apps: раздел «Сборка»';
        $body = 'Обновите приложение и откройте вкладку «Сборка» — создавайте собственные циферблаты для Wear OS.';
        $emailIntro = 'В Watch Apps появился новый раздел «Сборка» — встроенный конструктор циферблатов. Обновите приложение в Google Play, затем создавайте уникальные watch face и устанавливайте их на часы.';

        $isTest = (bool) $this->option('test');
        $onlyMax = (bool) $this->option('only-max');
        if ($onlyMax) {
            $this->input->setOption('skip-push', true);
            $this->input->setOption('skip-email', true);
            $this->input->setOption('skip-telegram', true);
        }

        $this->info($isTest ? 'РЕЖИМ ТЕСТА — только админу' : 'РЕЖИМ ПОЛНОЙ РАССЫЛКИ');

        $pushSent = 0;
        $emailSent = 0;
        $telegramSent = 0;
        $maxSent = 0;

        if (! $this->option('skip-push')) {
            $tokensQuery = UserDevice::query()
                ->whereNotNull('push_token')
                ->join('users', 'users.id', '=', 'user_devices.user_id')
                ->whereIn('users.notification_subscription_method', ['push', 'both']);

            if ($isTest) {
                $tokensQuery->where('users.email', $this->option('admin-email'));
            }

            $tokens = $tokensQuery
                ->pluck('user_devices.push_token')
                ->filter()
                ->unique()
                ->values()
                ->all();

            $pushData = [
                'type' => 'app_announcement',
                'url' => $playStoreUrl,
                'deep_link' => 'watchapps://constructor',
                'play_store_url' => $playStoreUrl,
            ];

            $pushService->send(
                $tokens,
                $title,
                $body,
                $imageUrl,
                $pushData,
                requireImage: true
            );
            $inbox->notifyByPushTokens($tokens, 'app_announcement', $title, $body, $pushData, $imageUrl);
            $pushSent = count($tokens);
            $this->info("Push: {$pushSent}");
        }

        if (! $this->option('skip-email')) {
            $usersQuery = User::query()
                ->whereNotNull('email')
                ->whereNotNull('email_verified_at')
                ->whereNull('email_marketing_opted_out_at')
                ->whereIn('notification_subscription_method', ['email', 'both']);

            if ($isTest) {
                $usersQuery = User::query()->where('email', $this->option('admin-email'));
            }

            $users = $usersQuery->get(['id', 'email']);
            foreach ($users as $user) {
                try {
                    Mail::to($user->email)->send(new AppAnnouncementNotification(
                        headline: $title,
                        intro: $emailIntro,
                        imageUrl: $imageUrl,
                        ctaUrl: $ctaUrl,
                        ctaLabel: 'Открыть «Сборку»',
                        updateUrl: $playStoreUrl,
                        updateLabel: 'Обновить приложение',
                        featuresTitle: 'Во вкладке «Сборка» вы можете:',
                        features: [
                            'создавать собственные циферблаты для Wear OS',
                            'настраивать фон, индексы, стрелки и усложнения',
                            'сохранять работы и устанавливать их на часы',
                        ],
                        footerNote: 'Сначала обновите приложение в Google Play, затем откройте вкладку «Сборка».',
                        imageAlt: 'Сборка',
                    ));
                    $emailSent++;
                } catch (\Throwable $e) {
                    $this->error("Email fail {$user->email}: ".$e->getMessage());
                }
            }
            $this->info("Email: {$emailSent}");
        }

        if (! $this->option('skip-telegram')) {
            $broadcastBot = new TelegramBotService(
                config('services.telegram.broadcast_bot_token', ''),
                'broadcast'
            );
            if ($broadcastBot->isEnabled()) {
                $text = "<b>{$title}</b>\n\n{$body}";
                $replyMarkup = [
                    'inline_keyboard' => [
                        [['text' => 'Обновить приложение', 'url' => $playStoreUrl]],
                        [['text' => 'Открыть «Сборку»', 'url' => $ctaUrl]],
                    ],
                ];

                // Промо только в broadcast-бота (каналы/группы рассылки).
                // В sales-бот отчётов по продажам — никогда.
                if ($isTest) {
                    $this->warn('Telegram: тест без мессенджера (sales-бот не используем; broadcast — только при полной рассылке)');
                } else {
                    $chats = TelegramChat::query()
                        ->where('bot_type', 'broadcast')
                        ->where('is_active', true)
                        ->get();
                    foreach ($chats as $chat) {
                        try {
                            $broadcastBot->sendDirectMessage($chat, $text, $imageUrl, true, $replyMarkup);
                            $telegramSent++;
                        } catch (\Throwable $e) {
                            $this->error('Telegram fail chat '.$chat->chat_id.': '.$e->getMessage());
                        }
                    }
                    $this->info("Telegram broadcast chats: {$telegramSent}");
                }
            } else {
                $this->warn('Telegram broadcast bot disabled');
            }
        }

        if (! $this->option('skip-max')) {
            if ($isTest) {
                $this->warn('MAX: тест без мессенджера (полная рассылка — в broadcast-чаты MAX)');
            } else {
                $maxBot = new MaxBotService(
                    (string) config('services.max.bot_token', ''),
                    'broadcast'
                );
                if ($maxBot->isEnabled()) {
                    $text = "{$title}\n\n{$body}";
                    $maxSent = $maxBot->broadcastAnnouncement($text, $imageUrl, [
                        ['text' => 'Обновить приложение', 'url' => $playStoreUrl],
                        ['text' => 'Открыть «Сборку»', 'url' => $ctaUrl],
                    ]);
                    $this->info("MAX broadcast chats: {$maxSent}");
                } else {
                    $this->warn('MAX broadcast bot disabled');
                }
            }
        }

        $this->info("Итого: push={$pushSent}, email={$emailSent}, telegram={$telegramSent}, max={$maxSent}");
        $this->line('Картинка: '.$imageUrl);
        $this->line('Google Play: '.$playStoreUrl);

        return self::SUCCESS;
    }
}
