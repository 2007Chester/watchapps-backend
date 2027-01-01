<?php

namespace App\Jobs;

use App\Models\Banner;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendBannerApplicationsOpenNotificationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public int $tries = 2;

    public int $backoff = 60;

    public function __construct(
        private int $bannerId
    ) {
        $this->onQueue('watchapps');
    }

    public function handle(NotificationService $notificationService): void
    {
        $banner = Banner::find($this->bannerId);
        if (! $banner || ! $banner->accepts_applications || ! $banner->notify_developers_on_applications) {
            Log::info('SendBannerApplicationsOpenNotificationsJob: skip', [
                'banner_id' => $this->bannerId,
            ]);

            return;
        }

        $notificationService->notifyBannerApplicationsOpened($banner);
    }
}
