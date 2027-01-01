<?php

namespace App\Console\Commands;

use App\Models\TelegramChat;
use App\Models\WatchfaceSale;
use App\Services\TelegramBotService;
use Illuminate\Console\Command;

/**
 * Повторная отправка уведомлений о продажах в sales-бот
 * (например после сбоя прокси к api.telegram.org).
 */
class ResendDeveloperSaleTelegramNotifications extends Command
{
    protected $signature = 'watchapps:resend-sale-telegram
                            {--from= : Дата начала (Y-m-d), по умолчанию −7 дней}
                            {--to= : Дата конца (Y-m-d), по умолчанию сейчас}
                            {--dry-run : Только показать, сколько продаж будет переотправлено}
                            {--force : Сбросить developer_notified_at и отправить заново}';

    protected $description = 'Переотправить уведомления о платных продажах в Telegram sales-бот';

    public function handle(TelegramBotService $bot): int
    {
        $from = $this->option('from')
            ? now()->parse($this->option('from'))->startOfDay()
            : now()->subDays(7)->startOfDay();
        $to = $this->option('to')
            ? now()->parse($this->option('to'))->endOfDay()
            : now();

        $developerIds = TelegramChat::query()
            ->where('bot_type', 'sales')
            ->where('sales_reports_enabled', true)
            ->where('is_active', true)
            ->whereNotNull('developer_id')
            ->pluck('developer_id')
            ->unique()
            ->filter()
            ->values();

        if ($developerIds->isEmpty()) {
            $this->warn('Нет активных подписок sales-бота.');

            return self::SUCCESS;
        }

        $query = WatchfaceSale::query()
            ->active()
            ->withoutAdminGrants()
            ->where('price', '>', 0)
            ->whereIn('developer_id', $developerIds)
            ->whereBetween('created_at', [$from, $to])
            ->orderBy('id');

        if (! $this->option('force')) {
            $query->whereNull('developer_notified_at');
        }

        $total = (clone $query)->count();
        $this->info(sprintf(
            'Найдено платных продаж с подпиской на бот: %d (%s … %s)%s',
            $total,
            $from->toDateTimeString(),
            $to->toDateTimeString(),
            $this->option('force') ? ', --force' : ', только без developer_notified_at'
        ));

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $sent = 0;
        $skipped = 0;
        $force = (bool) $this->option('force');
        $query->chunkById(50, function ($sales) use ($bot, $force, &$sent, &$skipped) {
            foreach ($sales as $sale) {
                if ($force) {
                    $sale->releaseDeveloperNotification();
                }
                try {
                    $bot->notifyDeveloperSale($sale->fresh());
                    if ($sale->fresh()->developer_notified_at) {
                        $sent++;
                        $this->line("OK sale #{$sale->id}");
                    } else {
                        $skipped++;
                        $this->warn("SKIP sale #{$sale->id} (не ушло)");
                    }
                } catch (\Throwable $e) {
                    $skipped++;
                    $this->error("ERR sale #{$sale->id}: ".$e->getMessage());
                }
            }
        });

        $this->info("Готово: отправлено={$sent}, пропущено={$skipped}");

        return self::SUCCESS;
    }
}
