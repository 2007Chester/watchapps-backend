<?php

namespace App\Console\Commands;

use App\Models\Watchface;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class SendActiveDiscountNotifications extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'watchapps:notify-active-discounts';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Отправляет уведомления подписчикам, когда скидка становится активной';

    public function __construct(private NotificationService $notificationService)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     * Отправляет уведомления о скидках, которые активируются в 00:00 по московскому времени.
     */
    public function handle(): int
    {
        // Используем московское время для проверки активации скидок
        $nowMoscow = Carbon::now('Europe/Moscow');
        $now = Carbon::now();

        $processed = 0;

        Watchface::query()
            ->where('status', 'published')
            ->whereNull('banned_at')
            ->whereNull('discount_notified_at')
            ->whereNotNull('discount_price')
            ->where('discount_price', '>', 0)
            ->whereNotNull('discount_start_at')
            ->chunkById(100, function ($watchfaces) use (&$processed, $nowMoscow) {
                foreach ($watchfaces as $watchface) {
                    try {
                        // Проверяем, активировалась ли скидка в 00:00 по МСК сегодня
                        $startDateMoscow = $watchface->discount_start_at->copy()->setTimezone('Europe/Moscow');
                        $startDateOnly = $startDateMoscow->format('Y-m-d');
                        $todayMoscow = $nowMoscow->format('Y-m-d');

                        // Проверяем, что скидка начинается сегодня или ранее
                        $startsTodayOrEarlier = ($startDateOnly <= $todayMoscow);

                        // Проверяем, что скидка активна (не закончилась)
                        $isActive = $watchface->hasActiveDiscount();

                        // Отправляем уведомление, если:
                        // 1. Скидка начинается сегодня или ранее
                        // 2. Скидка активна (не закончилась)
                        // 3. Уведомление еще не отправлялось
                        if ($startsTodayOrEarlier && $isActive) {
                            if ($this->notificationService->notifyDiscountIfNotSent($watchface)) {
                                $this->info("Уведомления отправлены для watchface #{$watchface->id} ({$watchface->title})");
                                $processed++;
                            }
                        }
                    } catch (\Throwable $e) {
                        Log::error('Failed to send scheduled discount notification', [
                            'watchface_id' => $watchface->id,
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                        ]);
                        $this->error("Ошибка отправки уведомлений для watchface #{$watchface->id}");
                    }
                }
            });

        if ($processed === 0) {
            $this->info('Нет активных скидок, требующих уведомлений.');
        }

        return self::SUCCESS;
    }
}
