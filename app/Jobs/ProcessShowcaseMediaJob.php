<?php

namespace App\Jobs;

use App\Models\Showcase;
use App\Services\MaxBotService;
use App\Services\ShowcaseMediaOptimizeService;
use App\Services\ShowcaseRetentionService;
use App\Services\TelegramBotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Оптимизация медиа обзора + уведомления модерации — вне HTTP-ответа.
 */
class ProcessShowcaseMediaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(
        public int $showcaseId,
        public ?float $trimStart = null,
        public ?float $trimEnd = null,
    ) {}

    public function handle(
        ShowcaseMediaOptimizeService $optimizer,
        TelegramBotService $telegram
    ): void {
        $showcase = Showcase::query()
            ->with([
                'user:id,name,email',
                'watchface:id,title,slug,developer_id',
                'watchface.developer:id,brand_name,name',
                'watchface.files' => fn ($q) => $q->where('type', 'icon')->with('upload')->limit(1),
                'upload',
            ])
            ->find($this->showcaseId);

        if (! $showcase || ! $showcase->upload) {
            return;
        }

        // Уже отклонили/удалили — не трогаем
        if ($showcase->status === Showcase::STATUS_REJECTED) {
            return;
        }

        $ok = $optimizer->optimizeUpload(
            $showcase->upload,
            $this->trimStart,
            $this->trimEnd
        );

        if (! $ok) {
            Log::error('Showcase media optimize failed in job', [
                'showcase_id' => $showcase->id,
                'upload_id' => $showcase->upload_id,
            ]);
            $showcase->update([
                'status' => Showcase::STATUS_REJECTED,
                'rejection_reason' => 'Не удалось обработать медиа. Попробуйте другой файл.',
                'moderated_at' => now(),
            ]);

            try {
                app(\App\Services\NotificationService::class)
                    ->notifyShowcaseModerationResult($showcase->fresh(), 'rejected');
            } catch (\Throwable $e) {
                Log::warning('Showcase media-fail push failed', [
                    'showcase_id' => $showcase->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return;
        }

        $showcase->load([
            'user:id,name,email',
            'watchface:id,title,slug,developer_id',
            'watchface.developer:id,brand_name,name',
            'watchface.files' => fn ($q) => $q->where('type', 'icon')->with('upload')->limit(1),
            'upload',
        ]);

        try {
            $telegram->notifyShowcaseModeration($showcase);
        } catch (\Throwable $e) {
            Log::error('Showcase Telegram notify failed', [
                'showcase_id' => $showcase->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            (new MaxBotService('', 'sales'))->notifyShowcaseModeration($showcase);
        } catch (\Throwable $e) {
            Log::error('Showcase MAX notify failed', [
                'showcase_id' => $showcase->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            app(ShowcaseRetentionService::class)->prune();
        } catch (\Throwable $e) {
            Log::warning('Showcase retention prune failed', [
                'showcase_id' => $showcase->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
