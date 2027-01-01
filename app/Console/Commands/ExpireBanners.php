<?php

namespace App\Console\Commands;

use App\Models\Banner;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class ExpireBanners extends Command
{
    protected $signature = 'watchapps:expire-banners';

    protected $description = 'Снимает публикацию баннеров с истекшим сроком';

    public function handle(): int
    {
        $now = Carbon::now(config('app.timezone'));
        $processed = 0;

        Banner::query()
            ->where('is_active', true)
            ->whereNotNull('active_until')
            ->where('active_until', '<', $now)
            ->chunkById(200, function ($banners) use (&$processed) {
                foreach ($banners as $banner) {
                    try {
                        $banner->forceFill([
                            'is_active' => false,
                        ])->save();
                        $processed++;
                    } catch (\Throwable $e) {
                        Log::error('Failed to expire banner', [
                            'banner_id' => $banner->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        if ($processed === 0) {
            $this->info('Нет баннеров с истекшим сроком.');
        }

        return self::SUCCESS;
    }
}
