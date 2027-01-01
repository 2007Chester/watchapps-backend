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

class SendBannerActivationNotificationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        private int $bannerId
    ) {
        $this->onQueue('watchapps');
    }

    /** Не отправлять повторно, если по этому баннеру уже отправляли в последние 10 минут. */
    private const DUPLICATE_WINDOW_MINUTES = 10;

    /** Блокировка на время рассылки push/Telegram/MAX по одному баннеру. */
    private const LOCK_SECONDS = 2100;

    public function handle(NotificationService $notificationService): void
    {
        $banner = Banner::with(['watchfaces.files.upload', 'watchfaces.developer'])->find($this->bannerId);
        if (! $banner) {
            Log::warning('SendBannerActivationNotificationsJob: banner not found', ['banner_id' => $this->bannerId]);

            return;
        }

        $lockKey = 'banner_activation_notification_'.$this->bannerId;
        $lock = Cache::lock($lockKey, self::LOCK_SECONDS);
        if (! $lock->get()) {
            Log::info('SendBannerActivationNotificationsJob: skip (lock held by another job)', ['banner_id' => $this->bannerId]);

            return;
        }

        try {
            $existing = $banner->fresh()->last_activation_notification_result;
            if (is_array($existing) && ! empty($existing['sent_at'])) {
                try {
                    $sentAt = new \DateTimeImmutable($existing['sent_at']);
                    if ($sentAt->modify('+'.self::DUPLICATE_WINDOW_MINUTES.' minutes') > new \DateTimeImmutable) {
                        Log::info('SendBannerActivationNotificationsJob: skip duplicate', [
                            'banner_id' => $this->bannerId,
                            'sent_at' => $existing['sent_at'],
                        ]);

                        return;
                    }
                } catch (\Throwable $e) {
                    // неверный формат sent_at — продолжаем отправку
                }
            }

            $result = $notificationService->notifyEditorChoiceBannerActivated($banner);
            $banner->update(['last_activation_notification_result' => $result]);

            if ($result['email']['requested'] ?? false) {
                SendBannerActivationEmailsJob::dispatch($this->bannerId);
            }
        } catch (\Throwable $e) {
            $banner->update([
                'last_activation_notification_result' => [
                    'sent_at' => now()->toIso8601String(),
                    'general_error' => $e->getMessage(),
                    'push' => ['requested' => false, 'tokens_count' => 0, 'success' => false, 'error' => null],
                    'email' => ['requested' => false, 'recipients_count' => 0, 'sent_count' => 0, 'errors' => []],
                    'telegram' => ['requested' => false, 'sent' => false, 'error' => null],
                    'max' => ['requested' => false, 'sent' => false, 'error' => null],
                ],
            ]);
            Log::error('SendBannerActivationNotificationsJob failed', [
                'banner_id' => $this->bannerId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $e): void
    {
        $banner = Banner::find($this->bannerId);
        if ($banner && $e) {
            $banner->update([
                'last_activation_notification_result' => [
                    'sent_at' => now()->toIso8601String(),
                    'general_error' => $e->getMessage(),
                    'push' => ['requested' => false, 'tokens_count' => 0, 'success' => false, 'error' => null],
                    'email' => ['requested' => false, 'recipients_count' => 0, 'sent_count' => 0, 'errors' => []],
                    'telegram' => ['requested' => false, 'sent' => false, 'error' => null],
                    'max' => ['requested' => false, 'sent' => false, 'error' => null],
                ],
            ]);
        }
    }
}
