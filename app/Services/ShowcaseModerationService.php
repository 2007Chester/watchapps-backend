<?php

namespace App\Services;

use App\Models\Showcase;
use App\Models\ShowcaseModerationMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ShowcaseModerationService
{
    /**
     * @return array{ok:bool,message:string,showcase?:Showcase}
     */
    public function approve(Showcase $showcase, ?User $moderator = null): array
    {
        if ($showcase->status === Showcase::STATUS_APPROVED) {
            return ['ok' => true, 'message' => 'Уже одобрен', 'showcase' => $showcase];
        }

        if ($showcase->status === Showcase::STATUS_REJECTED) {
            return ['ok' => false, 'message' => 'Обзор уже отклонён', 'showcase' => $showcase];
        }

        DB::transaction(function () use ($showcase, $moderator) {
            $showcase->status = Showcase::STATUS_APPROVED;
            $showcase->rejection_reason = null;
            $showcase->moderated_by = $moderator?->id;
            $showcase->moderated_at = now();
            $showcase->save();
        });

        $this->deleteBotModerationMessages($showcase);

        try {
            app(ShowcaseRetentionService::class)->prune();
        } catch (\Throwable $e) {
            // не блокируем модерацию
        }

        $fresh = $showcase->fresh();
        try {
            app(NotificationService::class)->notifyShowcaseModerationResult($fresh, 'approved');
        } catch (\Throwable $e) {
            Log::warning('Showcase approve push failed', [
                'showcase_id' => $showcase->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            app(NotificationService::class)->notifyDeveloperWatchfaceShowcase($fresh);
        } catch (\Throwable $e) {
            Log::warning('Showcase developer push failed', [
                'showcase_id' => $showcase->id,
                'error' => $e->getMessage(),
            ]);
        }

        return ['ok' => true, 'message' => 'Обзор одобрен', 'showcase' => $fresh];
    }

    /**
     * @return array{ok:bool,message:string,showcase?:Showcase}
     */
    public function reject(Showcase $showcase, ?User $moderator = null, ?string $reason = null): array
    {
        if ($showcase->status === Showcase::STATUS_REJECTED) {
            return ['ok' => true, 'message' => 'Уже отклонён', 'showcase' => $showcase];
        }

        if ($showcase->status === Showcase::STATUS_APPROVED) {
            return ['ok' => false, 'message' => 'Обзор уже опубликован', 'showcase' => $showcase];
        }

        DB::transaction(function () use ($showcase, $moderator, $reason) {
            $showcase->status = Showcase::STATUS_REJECTED;
            $showcase->rejection_reason = $reason;
            $showcase->moderated_by = $moderator?->id;
            $showcase->moderated_at = now();
            $showcase->save();
        });

        $this->deleteBotModerationMessages($showcase);

        $fresh = $showcase->fresh();
        try {
            app(NotificationService::class)->notifyShowcaseModerationResult($fresh, 'rejected');
        } catch (\Throwable $e) {
            Log::warning('Showcase reject push failed', [
                'showcase_id' => $showcase->id,
                'error' => $e->getMessage(),
            ]);
        }

        return ['ok' => true, 'message' => 'Обзор отклонён', 'showcase' => $fresh];
    }

    /**
     * Удаляет сообщения модерации в Telegram и MAX после approve/reject.
     */
    public function deleteBotModerationMessages(Showcase $showcase): void
    {
        $rows = ShowcaseModerationMessage::query()
            ->where('showcase_id', $showcase->id)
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
                Log::warning('Failed to delete showcase moderation message', [
                    'showcase_id' => $showcase->id,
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
}
