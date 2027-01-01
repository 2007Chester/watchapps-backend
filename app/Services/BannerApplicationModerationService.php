<?php

namespace App\Services;

use App\Models\BannerApplicationModerationMessage;
use App\Models\BannerWatchfaceApplication;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BannerApplicationModerationService
{
    /**
     * @return array{ok:bool,message:string,application?:BannerWatchfaceApplication}
     */
    public function approve(BannerWatchfaceApplication $application, ?User $moderator = null): array
    {
        if ($application->status === BannerWatchfaceApplication::STATUS_APPROVED) {
            return ['ok' => true, 'message' => 'Уже одобрена', 'application' => $application];
        }

        if ($application->status === BannerWatchfaceApplication::STATUS_REJECTED) {
            return ['ok' => false, 'message' => 'Заявка уже отклонена', 'application' => $application];
        }

        $application->loadMissing(['banner', 'watchface']);

        if (! $application->banner || ! $application->watchface) {
            return ['ok' => false, 'message' => 'Баннер или циферблат не найдены'];
        }

        $rejection = app(BannerApplicationEligibility::class)
            ->rejectionReason($application->banner, $application->watchface);
        if ($rejection !== null) {
            return ['ok' => false, 'message' => $rejection, 'application' => $application];
        }

        DB::transaction(function () use ($application, $moderator) {
            $exists = DB::table('banner_watchface')
                ->where('banner_id', $application->banner_id)
                ->where('watchface_id', $application->watchface_id)
                ->exists();

            if (! $exists) {
                $position = (int) DB::table('banner_watchface')
                    ->where('banner_id', $application->banner_id)
                    ->max('position');
                $position = ($position ?? -1) + 1;

                $application->banner->watchfaces()->attach($application->watchface_id, [
                    'position' => $position,
                ]);
            }

            $application->status = BannerWatchfaceApplication::STATUS_APPROVED;
            $application->admin_comment = null;
            $application->moderated_by = $moderator?->id;
            $application->moderated_at = now();
            $application->save();
        });

        $this->bumpBannerCache();
        $this->deleteBotModerationMessages($application);

        $fresh = $application->fresh(['banner', 'watchface', 'developer']);
        try {
            app(NotificationService::class)->notifyBannerApplicationModerationResult($fresh, 'approved');
        } catch (\Throwable $e) {
            Log::warning('Banner application approve push failed', [
                'application_id' => $application->id,
                'error' => $e->getMessage(),
            ]);
        }

        return ['ok' => true, 'message' => 'Заявка одобрена', 'application' => $fresh];
    }

    /**
     * @return array{ok:bool,message:string,application?:BannerWatchfaceApplication}
     */
    public function reject(
        BannerWatchfaceApplication $application,
        ?User $moderator = null,
        ?string $reason = null
    ): array {
        if ($application->status === BannerWatchfaceApplication::STATUS_REJECTED) {
            return ['ok' => true, 'message' => 'Уже отклонена', 'application' => $application];
        }

        if ($application->status === BannerWatchfaceApplication::STATUS_APPROVED) {
            return ['ok' => false, 'message' => 'Заявка уже одобрена', 'application' => $application];
        }

        DB::transaction(function () use ($application, $moderator, $reason) {
            $application->status = BannerWatchfaceApplication::STATUS_REJECTED;
            $application->admin_comment = $reason;
            $application->moderated_by = $moderator?->id;
            $application->moderated_at = now();
            $application->save();
        });

        $this->deleteBotModerationMessages($application);

        $fresh = $application->fresh(['banner', 'watchface', 'developer']);
        try {
            app(NotificationService::class)->notifyBannerApplicationModerationResult($fresh, 'rejected');
        } catch (\Throwable $e) {
            Log::warning('Banner application reject push failed', [
                'application_id' => $application->id,
                'error' => $e->getMessage(),
            ]);
        }

        return ['ok' => true, 'message' => 'Заявка отклонена', 'application' => $fresh];
    }

    public function deleteBotModerationMessages(BannerWatchfaceApplication $application): void
    {
        $rows = BannerApplicationModerationMessage::query()
            ->where('application_id', $application->id)
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $telegram = null;
        $max = null;

        foreach ($rows as $row) {
            try {
                if ($row->channel === 'telegram') {
                    $telegram ??= app(TelegramBotService::class);
                    $telegram->deleteModerationMessage((string) $row->chat_id, (string) $row->message_id);
                } elseif ($row->channel === 'max') {
                    $max ??= new MaxBotService('', 'sales');
                    $max->deleteModerationMessage((string) $row->message_id);
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to delete banner application moderation message', [
                    'application_id' => $application->id,
                    'channel' => $row->channel,
                    'message_id' => $row->message_id,
                    'error' => $e->getMessage(),
                ]);
            }

            try {
                $row->delete();
            } catch (\Throwable $e) {
                // ignore
            }
        }
    }

    private function bumpBannerCache(): void
    {
        Cache::forever('banners_version', now()->timestamp);
    }
}
