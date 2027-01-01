<?php

namespace App\Console\Commands;

use App\Mail\DeveloperOfferUpdatedNotification;
use App\Models\DeveloperOfferAcceptance;
use App\Models\DeveloperOfferDocument;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendDeveloperOfferReminders extends Command
{
    protected $signature = 'watchapps:developer-offer-remind
                            {--offer-version= : Версия оферты (по умолчанию активная)}
                            {--limit=0 : Ограничить кол-во получателей (0 = без лимита)}
                            {--dry-run : Только показать получателей без отправки}';

    protected $description = 'Отправляет напоминание об оферте только разработчикам, не принявшим выбранную версию';

    public function handle(): int
    {
        $versionOption = $this->option('offer-version');
        $limit = max(0, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        $offerQuery = DeveloperOfferDocument::query()->with('upload');
        if ($versionOption !== null && $versionOption !== '') {
            $offerQuery->where('version', (int) $versionOption);
        } else {
            $offerQuery->where('is_active', true)->orderByDesc('version');
        }

        $offer = $offerQuery->first();
        if (! $offer) {
            $this->error('Версия оферты не найдена.');

            return self::FAILURE;
        }

        $acceptedUserIds = DeveloperOfferAcceptance::query()
            ->where('developer_offer_document_id', $offer->id)
            ->pluck('user_id');

        $developersQuery = User::query()
            ->whereHas('roles', fn ($q) => $q->where('role', 'developer'))
            ->where('developer_verified_by_admin', true)
            ->whereNull('developer_banned_at')
            ->where('payment_approved_by_admin', true)
            ->whereNotNull('email')
            ->where('email', '!=', '');

        if ($acceptedUserIds->isNotEmpty()) {
            $developersQuery->whereNotIn('id', $acceptedUserIds);
        }

        if ($limit > 0) {
            $developersQuery->limit($limit);
        }

        $developers = $developersQuery
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'brand_name']);

        $this->info('Версия оферты: '.(int) $offer->version);
        $this->info('Получателей (еще не приняли): '.$developers->count());

        if ($developers->isEmpty()) {
            $this->info('Отправлять нечего: все подходящие разработчики уже приняли эту оферту.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            foreach ($developers as $developer) {
                $this->line("#{$developer->id} {$developer->email}");
            }
            $this->info('Dry-run завершен, письма не отправлялись.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        foreach ($developers as $developer) {
            try {
                Mail::to($developer->email)->send(
                    new DeveloperOfferUpdatedNotification($developer, (int) $offer->version)
                );
                $sent++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Failed to send developer offer reminder', [
                    'developer_id' => (int) $developer->id,
                    'developer_email' => $developer->email,
                    'offer_version' => (int) $offer->version,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Готово. Отправлено: {$sent}, ошибок: {$failed}");

        Log::info('Developer offer reminders processed', [
            'offer_version' => (int) $offer->version,
            'total_recipients' => $developers->count(),
            'sent' => $sent,
            'failed' => $failed,
        ]);

        return self::SUCCESS;
    }
}
