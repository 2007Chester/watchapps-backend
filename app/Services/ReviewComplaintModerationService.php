<?php

namespace App\Services;

use App\Models\ReviewComplaintModerationMessage;
use App\Models\User;
use App\Models\WatchfaceRating;
use App\Models\WatchfaceRatingComplaint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReviewComplaintModerationService
{
    /**
     * @return array{ok:bool,message:string,complaint?:WatchfaceRatingComplaint}
     */
    public function approve(WatchfaceRatingComplaint $complaint, ?User $moderator = null, ?string $comment = null): array
    {
        $updated = $this->resolve($complaint, WatchfaceRatingComplaint::STATUS_APPROVED, $moderator, $comment, true);
        if (! $updated) {
            return ['ok' => false, 'message' => 'Жалоба уже рассмотрена', 'complaint' => $complaint->fresh()];
        }

        $fresh = $updated->fresh(['watchface', 'developer']);
        $this->deleteBotModerationMessages($fresh);
        $this->notifyDeveloper($fresh);

        return ['ok' => true, 'message' => 'Отзыв удалён', 'complaint' => $fresh];
    }

    /**
     * @return array{ok:bool,message:string,complaint?:WatchfaceRatingComplaint}
     */
    public function reject(WatchfaceRatingComplaint $complaint, ?User $moderator = null, ?string $comment = null): array
    {
        $comment = trim((string) $comment);
        if ($comment === '') {
            $comment = 'Жалоба отклонена. Отзыв оставлен без изменений.';
        }

        $updated = $this->resolve($complaint, WatchfaceRatingComplaint::STATUS_REJECTED, $moderator, $comment, false);
        if (! $updated) {
            return ['ok' => false, 'message' => 'Жалоба уже рассмотрена', 'complaint' => $complaint->fresh()];
        }

        $fresh = $updated->fresh(['watchface', 'developer']);
        $this->deleteBotModerationMessages($fresh);
        $this->notifyDeveloper($fresh);

        return ['ok' => true, 'message' => 'Жалоба отклонена', 'complaint' => $fresh];
    }

    public function deleteBotModerationMessages(WatchfaceRatingComplaint $complaint): void
    {
        $rows = ReviewComplaintModerationMessage::query()
            ->where('complaint_id', $complaint->id)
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
                    $max ??= app(SalesMaxBot::class);
                    $max->deleteModerationMessage((string) $row->message_id);
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to delete review complaint moderation message', [
                    'complaint_id' => $complaint->id,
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

    private function resolve(
        WatchfaceRatingComplaint $complaint,
        string $status,
        ?User $moderator,
        ?string $comment,
        bool $deleteRating
    ): ?WatchfaceRatingComplaint {
        return DB::transaction(function () use ($complaint, $status, $moderator, $comment, $deleteRating) {
            $locked = WatchfaceRatingComplaint::query()->lockForUpdate()->find($complaint->id);
            if (! $locked || $locked->status !== WatchfaceRatingComplaint::STATUS_PENDING) {
                return null;
            }

            if ($deleteRating && $locked->rating_id) {
                WatchfaceRating::query()->where('id', $locked->rating_id)->delete();
            }

            $locked->update([
                'status' => $status,
                'admin_id' => $moderator?->id,
                'admin_comment' => $comment,
                'resolved_at' => now(),
            ]);

            return $locked;
        });
    }

    private function notifyDeveloper(WatchfaceRatingComplaint $complaint): void
    {
        try {
            app(NotificationService::class)->notifyReviewComplaintResult($complaint);
        } catch (\Throwable $e) {
            Log::warning('Review complaint result notify failed', [
                'complaint_id' => $complaint->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
