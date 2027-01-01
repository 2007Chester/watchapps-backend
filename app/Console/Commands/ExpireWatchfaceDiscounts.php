<?php

namespace App\Console\Commands;

use App\Models\Watchface;
use App\Support\CatalogCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ExpireWatchfaceDiscounts extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'watchapps:expire-discounts';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Снимает скидки, срок действия которых истек';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $processed = 0;

        Watchface::query()
            ->whereNotNull('discount_price')
            ->where('discount_price', '>', 0)
            ->whereNotNull('discount_end_at')
            ->chunkById(200, function ($watchfaces) use (&$processed) {
                foreach ($watchfaces as $watchface) {
                    try {
                        if ($watchface->clearStoredDiscountIfExpired()) {
                            $processed++;
                            $this->info("Скидка снята для watchface #{$watchface->id}");
                        }
                    } catch (\Throwable $e) {
                        Log::error('Failed to expire discount', [
                            'watchface_id' => $watchface->id,
                            'error' => $e->getMessage(),
                        ]);
                        $this->error("Ошибка снятия скидки для watchface #{$watchface->id}");
                    }
                }
            });

        if ($processed === 0) {
            $this->info('Нет скидок с истекшим сроком.');
        } else {
            CatalogCache::bump();
            $this->info('Кеш каталога инвалидирован (catalog:data_version).');
        }

        return self::SUCCESS;
    }
}
