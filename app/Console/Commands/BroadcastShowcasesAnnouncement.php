<?php

namespace App\Console\Commands;

use App\Mail\AppAnnouncementNotification;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\InAppNotificationService;
use App\Services\PushNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Рассылка о новом разделе «Обзоры».
 * Каналы: push + email. Telegram и MAX не используются.
 * Сначала: --test (только админу), после подтверждения — без флага (всем).
 */
class BroadcastShowcasesAnnouncement extends Command
{
    protected $signature = 'watchapps:broadcast-showcases
                            {--test : Отправить только тестовому админу (email 2007chester@mail.ru)}
                            {--admin-email=2007chester@mail.ru : Email получателя теста}
                            {--skip-push : Не слать push}
                            {--skip-email : Не слать email}';

    protected $description = 'Рассылка: новый раздел «Обзоры» в Watch Apps (push + email)';

    public function handle(PushNotificationService $pushService, InAppNotificationService $inbox): int
    {
        $imageUrl = 'https://watchapps.ru/storage/uploads/broadcasts/showcases-promo-20260915.jpg';
        $ctaUrl = 'https://watchapps.ru/showcases';
        $playStoreUrl = 'https://play.google.com/store/apps/details?id=com.watchapps.app';

        $pushTitle = 'Новый раздел «Обзоры»';
        $pushBody = 'Фото и короткие видео циферблатов на реальных часах. Обновите приложение и делитесь впечатлениями!';

        $emailHeadline = 'В Watch Apps появился раздел «Обзоры»';
        $emailIntro = "Друзья, всем привет!\n\n"
            ."Мы часто получаем от вас сообщения с просьбой показать, как тот или иной циферблат выглядит на реальных часах: прислать фото, снять видео или поделиться впечатлениями после установки.\n\n"
            ."Мы стараемся прислушиваться к вашим пожеланиям, поэтому это обновление сделали специально для вас!\n\n"
            ."Теперь вы и разработчики сможете публиковать короткие видео или фотографии любого скачанного в Watch Apps циферблата и делиться своими впечатлениями о нём.\n\n"
            ."Так другим пользователям будет намного проще увидеть, как циферблат выглядит на настоящих часах, и понять, подходит ли он именно им.\n\n"
            .'Watch Apps — это не просто время. Это стиль ваших часов!';

        $featuresTitle = 'В разделе «Обзоры» вы можете:';
        $features = [
            'смотреть фото и короткие видео циферблатов на реальных часах',
            'публиковать свои обзоры к скачанным циферблатам',
            'делитьсяться впечатлениями и помогать другим выбрать стиль',
        ];
        $footerNote = 'Сначала обновите приложение в Google Play, затем откройте вкладку «Обзоры».';

        $isTest = (bool) $this->option('test');

        $this->info($isTest ? 'РЕЖИМ ТЕСТА — только админу' : 'РЕЖИМ ПОЛНОЙ РАССЫЛКИ (push + email, без Telegram/MAX)');

        $pushSent = 0;
        $emailSent = 0;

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
                'deep_link' => 'https://watchapps.ru/showcases',
                'play_store_url' => $playStoreUrl,
            ];

            $pushService->send(
                $tokens,
                $pushTitle,
                $pushBody,
                $imageUrl,
                $pushData,
                requireImage: true
            );
            $inbox->notifyByPushTokens($tokens, 'app_announcement', $pushTitle, $pushBody, $pushData, $imageUrl);
            $pushSent = count($tokens);
            $this->info("Push: {$pushSent}");
            $this->line("Push title: {$pushTitle}");
            $this->line("Push body: {$pushBody}");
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
            $bar = $this->output->createProgressBar($users->count());
            $bar->start();

            foreach ($users as $user) {
                try {
                    Mail::to($user->email)->send(new AppAnnouncementNotification(
                        headline: $emailHeadline,
                        intro: $emailIntro,
                        imageUrl: $imageUrl,
                        ctaUrl: $ctaUrl,
                        ctaLabel: 'Открыть «Обзоры»',
                        updateUrl: $playStoreUrl,
                        updateLabel: 'Обновить приложение',
                        featuresTitle: $featuresTitle,
                        features: $features,
                        footerNote: $footerNote,
                        imageAlt: 'Раздел «Обзоры» в Watch Apps',
                    ));
                    $emailSent++;
                } catch (\Throwable $e) {
                    $this->newLine();
                    $this->error("Email fail {$user->email}: ".$e->getMessage());
                }
                $bar->advance();
            }

            $bar->finish();
            $this->newLine();
            $this->info("Email: {$emailSent}");
        }

        $this->info("Итого: push={$pushSent}, email={$emailSent}");
        $this->line('Картинка: '.$imageUrl);
        $this->line('Google Play: '.$playStoreUrl);

        return self::SUCCESS;
    }
}
