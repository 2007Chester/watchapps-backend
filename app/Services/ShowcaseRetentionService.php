<?php

namespace App\Services;

use App\Models\Showcase;
use Illuminate\Support\Facades\Log;

/**
 * Хранит только последние N обзоров; более старые удаляются.
 * Записи в статусе pending (на модерации) не удаляются.
 */
class ShowcaseRetentionService
{
    public const KEEP_LIMIT = 100;

    /**
     * @return int Число удалённых записей
     */
    public function prune(): int
    {
        $keepIds = Showcase::query()
            ->orderByDesc('id')
            ->limit(self::KEEP_LIMIT)
            ->pluck('id');

        $pendingIds = Showcase::query()
            ->where('status', Showcase::STATUS_PENDING)
            ->pluck('id');

        $protect = $keepIds->merge($pendingIds)->unique()->values();

        if ($protect->isEmpty()) {
            return 0;
        }

        $deleted = Showcase::query()
            ->whereNotIn('id', $protect)
            ->delete();

        if ($deleted > 0) {
            Log::info('Showcase retention pruned old rows', [
                'deleted' => $deleted,
                'kept' => $protect->count(),
            ]);
        }

        return (int) $deleted;
    }
}
