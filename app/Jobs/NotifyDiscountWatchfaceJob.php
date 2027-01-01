<?php

namespace App\Jobs;

use App\Models\Watchface;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class NotifyDiscountWatchfaceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    public function __construct(
        private int $watchfaceId
    ) {
        $this->onQueue('watchapps');
    }

    public function handle(NotificationService $notifications): void
    {
        $watchface = Watchface::query()->find($this->watchfaceId);
        if (! $watchface) {
            return;
        }

        try {
            $notifications->notifyDiscountIfNotSent($watchface);
        } catch (\Throwable $e) {
            Log::error('NotifyDiscountWatchfaceJob failed', [
                'watchface_id' => $this->watchfaceId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}
