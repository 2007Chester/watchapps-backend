<?php

namespace App\Services;

use App\Jobs\SendEditorChoiceBroadcastJob;
use App\Models\BroadcastCampaign;
use App\Models\User;
use App\Models\Watchface;
use App\Support\WatchfaceLocale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EditorChoiceBroadcastService
{
    public function __construct(
        private NotificationService $notificationService,
    ) {}

    /**
     * Создаёт кампанию и рассылает «Выбор редакции» всем пользователям.
     *
     * @return array<string, mixed>
     */
    public function send(Watchface $watchface, ?User $admin = null): array
    {
        $watchface->loadMissing(['files.upload', 'developer', 'translations']);

        if ($watchface->status !== 'published') {
            return [
                'success' => false,
                'message' => 'Можно рассылать только опубликованные циферблаты.',
            ];
        }

        if (! $watchface->developer) {
            return [
                'success' => false,
                'message' => 'У циферблата нет разработчика.',
            ];
        }

        $campaign = BroadcastCampaign::create([
            'type' => BroadcastCampaign::TYPE_EDITOR_CHOICE,
            'watchface_id' => $watchface->id,
            'title' => 'Выбор редакции: '.(WatchfaceLocale::localizedTitle($watchface) ?: $watchface->title),
            'status' => BroadcastCampaign::STATUS_SENDING,
            'created_by_admin_id' => $admin?->id,
        ]);

        SendEditorChoiceBroadcastJob::dispatch($campaign->id);

        Log::info('Editor choice broadcast queued', [
            'campaign_id' => $campaign->id,
            'watchface_id' => $watchface->id,
        ]);

        return [
            'success' => true,
            'message' => 'Рассылка запущена. Статус и статистика обновятся после завершения.',
            'campaign' => $this->formatCampaign($campaign->fresh(['watchface.developer', 'watchface.translations', 'watchface.files.upload'])),
        ];
    }

    /**
     * Выполняет рассылку для уже созданной кампании (из очереди).
     */
    public function processCampaign(BroadcastCampaign $campaign): void
    {
        $campaign->refresh();
        if ($campaign->status === BroadcastCampaign::STATUS_SENT) {
            return;
        }

        $campaign->loadMissing(['watchface.files.upload', 'watchface.developer', 'watchface.translations']);
        $watchface = $campaign->watchface;

        if (! $watchface) {
            $campaign->update([
                'status' => BroadcastCampaign::STATUS_FAILED,
                'error_message' => 'Циферблат не найден.',
            ]);

            return;
        }

        try {
            $stats = $this->notificationService->notifyEditorChoiceWatchface($watchface, $campaign->id);

            if ($stats['skipped_no_image'] ?? false) {
                $campaign->update([
                    'status' => BroadcastCampaign::STATUS_FAILED,
                    'stats' => $stats,
                    'error_message' => 'У циферблата нет push-картинки или иконки — рассылка не отправлена.',
                    'image_url' => null,
                ]);

                return;
            }

            $campaign->update([
                'status' => BroadcastCampaign::STATUS_SENT,
                'stats' => $stats,
                'image_url' => $stats['image_url'] ?? null,
                'sent_at' => now(),
                'error_message' => null,
            ]);

            Log::info('Editor choice broadcast completed', [
                'campaign_id' => $campaign->id,
                'watchface_id' => $watchface->id,
                'stats' => $stats,
            ]);
        } catch (\Throwable $e) {
            $campaign->update([
                'status' => BroadcastCampaign::STATUS_FAILED,
                'error_message' => $e->getMessage(),
            ]);

            Log::error('Editor choice broadcast failed', [
                'campaign_id' => $campaign->id,
                'watchface_id' => $watchface->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function formatCampaign(BroadcastCampaign $campaign): array
    {
        $campaign->loadMissing(['watchface.developer', 'watchface.translations', 'watchface.files.upload', 'createdByAdmin']);

        $interactions = [
            'opened' => (int) $campaign->events()->where('event', 'opened')->count(),
            'clicked' => (int) $campaign->events()->where('event', 'clicked')->count(),
        ];
        $interactions['total'] = $interactions['opened'] + $interactions['clicked'];

        $byChannel = $campaign->events()
            ->select('channel', DB::raw('count(*) as cnt'))
            ->whereNotNull('channel')
            ->groupBy('channel')
            ->pluck('cnt', 'channel')
            ->map(fn ($v) => (int) $v)
            ->all();

        $stats = is_array($campaign->stats) ? $campaign->stats : [];

        return [
            'id' => $campaign->id,
            'type' => $campaign->type,
            'title' => $campaign->title,
            'status' => $campaign->status,
            'sent_at' => $campaign->sent_at?->toIso8601String(),
            'created_at' => $campaign->created_at?->toIso8601String(),
            'error_message' => $campaign->error_message,
            'image_url' => $campaign->image_url,
            'watchface' => $campaign->watchface ? [
                'id' => $campaign->watchface->id,
                'title' => WatchfaceLocale::localizedTitle($campaign->watchface),
                'slug' => $campaign->watchface->slug,
                'status' => $campaign->watchface->status,
                'developer' => $campaign->watchface->developer ? [
                    'id' => $campaign->watchface->developer->id,
                    'name' => $campaign->watchface->developer->brand_name
                        ?? $campaign->watchface->developer->name,
                ] : null,
            ] : null,
            'created_by' => $campaign->createdByAdmin ? [
                'id' => $campaign->createdByAdmin->id,
                'name' => $campaign->createdByAdmin->name,
                'email' => $campaign->createdByAdmin->email,
            ] : null,
            'sent' => [
                'push_tokens' => (int) ($stats['push_tokens'] ?? 0),
                'email_sent' => (int) ($stats['email_sent'] ?? 0),
                'telegram_chats' => (int) ($stats['telegram_chats'] ?? 0),
                'max_chats' => (int) ($stats['max_chats'] ?? 0),
                'telegram_sent' => (bool) ($stats['telegram_sent'] ?? false),
                'max_sent' => (bool) ($stats['max_sent'] ?? false),
                'errors' => (int) ($stats['errors'] ?? 0),
                'telegram_error' => $stats['telegram_error'] ?? null,
                'max_error' => $stats['max_error'] ?? null,
            ],
            'interactions' => $interactions,
            'interactions_by_channel' => $byChannel,
            'stats_raw' => $stats,
        ];
    }
}
