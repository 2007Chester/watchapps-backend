<?php

namespace App\Jobs;

use App\Models\BroadcastCampaign;
use App\Services\EditorChoiceBroadcastService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SendEditorChoiceBroadcastJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public int $tries = 1;

    private const LOCK_SECONDS = 3900;

    public function __construct(
        private int $campaignId
    ) {
        $this->onQueue('watchapps');
    }

    public function handle(EditorChoiceBroadcastService $service): void
    {
        @set_time_limit(0);

        $lock = Cache::lock('editor_choice_broadcast_job_'.$this->campaignId, self::LOCK_SECONDS);
        if (! $lock->get()) {
            Log::info('SendEditorChoiceBroadcastJob: skip (lock held)', [
                'campaign_id' => $this->campaignId,
            ]);

            return;
        }

        try {
            $campaign = BroadcastCampaign::query()->find($this->campaignId);
            if (! $campaign) {
                Log::warning('SendEditorChoiceBroadcastJob: campaign not found', [
                    'campaign_id' => $this->campaignId,
                ]);

                return;
            }

            if ($campaign->status === BroadcastCampaign::STATUS_SENT) {
                Log::info('SendEditorChoiceBroadcastJob: already sent', [
                    'campaign_id' => $this->campaignId,
                ]);

                return;
            }

            $service->processCampaign($campaign);
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $e): void
    {
        $campaign = BroadcastCampaign::query()->find($this->campaignId);
        if (! $campaign || $campaign->status === BroadcastCampaign::STATUS_SENT) {
            return;
        }

        $campaign->update([
            'status' => BroadcastCampaign::STATUS_FAILED,
            'error_message' => $e?->getMessage() ?: 'Ошибка фоновой рассылки',
        ]);

        Log::error('SendEditorChoiceBroadcastJob failed', [
            'campaign_id' => $this->campaignId,
            'error' => $e?->getMessage(),
        ]);
    }
}
