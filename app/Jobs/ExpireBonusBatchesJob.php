<?php

namespace App\Jobs;

use App\Services\BonusService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ExpireBonusBatchesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        private int $limitPerChunk = 500,
        private int $maxIterations = 20
    ) {}

    public function handle(BonusService $bonusService): void
    {
        $totalExpiredBatches = 0;
        $totalExpiredPoints = 0;
        $iterations = 0;

        while ($iterations < $this->maxIterations) {
            $iterations++;
            $result = $bonusService->expireBatches(null, $this->limitPerChunk);

            $expiredBatches = (int) ($result['expired_batches'] ?? 0);
            $expiredPoints = (int) ($result['expired_points'] ?? 0);
            $totalExpiredBatches += $expiredBatches;
            $totalExpiredPoints += $expiredPoints;

            if ($expiredBatches === 0) {
                break;
            }
        }

        Log::info('Bonus expiration job finished', [
            'iterations' => $iterations,
            'limit_per_chunk' => $this->limitPerChunk,
            'max_iterations' => $this->maxIterations,
            'expired_batches' => $totalExpiredBatches,
            'expired_points' => $totalExpiredPoints,
        ]);
    }
}
