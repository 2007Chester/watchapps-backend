<?php

namespace App\Jobs;

use App\Models\Banner;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SendBannerActivationEmailsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(
        private int $bannerId
    ) {
        $this->onQueue('watchapps');
    }

    private const LOCK_SECONDS = 3900;

    public function handle(NotificationService $notificationService): void
    {
        $banner = Banner::find($this->bannerId);
        if (! $banner) {
            Log::warning('SendBannerActivationEmailsJob: banner not found', ['banner_id' => $this->bannerId]);

            return;
        }

        $lock = Cache::lock('banner_activation_emails_'.$this->bannerId, self::LOCK_SECONDS);
        if (! $lock->get()) {
            Log::info('SendBannerActivationEmailsJob: skip (lock held by another job)', [
                'banner_id' => $this->bannerId,
            ]);

            return;
        }

        try {
            $email = $notificationService->notifyEditorChoiceBannerEmails($banner);
            $this->mergeEmailResult($banner, $email);
            Log::info('Editor choice banner emails sent', [
                'banner_id' => $this->bannerId,
                'email' => $email,
            ]);
        } catch (\Throwable $e) {
            $this->mergeEmailResult($banner, [
                'requested' => true,
                'queued' => false,
                'recipients_count' => 0,
                'sent_count' => 0,
                'errors' => [$e->getMessage()],
            ]);
            Log::error('SendBannerActivationEmailsJob failed', [
                'banner_id' => $this->bannerId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $e): void
    {
        $banner = Banner::find($this->bannerId);
        if (! $banner || ! $e) {
            return;
        }

        $this->mergeEmailResult($banner, [
            'requested' => true,
            'queued' => false,
            'recipients_count' => 0,
            'sent_count' => 0,
            'errors' => [$e->getMessage()],
        ]);
    }

    /**
     * @param  array<string, mixed>  $email
     */
    private function mergeEmailResult(Banner $banner, array $email): void
    {
        $existing = $banner->fresh()?->last_activation_notification_result ?? [];
        $existing['email'] = array_merge($existing['email'] ?? [], $email, ['queued' => false]);
        $banner->update(['last_activation_notification_result' => $existing]);
    }
}
