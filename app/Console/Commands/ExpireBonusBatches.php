<?php

namespace App\Console\Commands;

use App\Jobs\ExpireBonusBatchesJob;
use App\Services\BonusService;
use Illuminate\Console\Command;

class ExpireBonusBatches extends Command
{
    protected $signature = 'watchapps:expire-bonus-batches
                            {--limit=500 : Number of batches processed per chunk}
                            {--max-iterations=20 : Maximum amount of chunk iterations}
                            {--queued : Dispatch to queue instead of sync execution}';

    protected $description = 'Сжигает просроченные бонусные партии c идемпотентной обработкой';

    public function handle(BonusService $bonusService): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $maxIterations = max(1, (int) $this->option('max-iterations'));
        $queued = (bool) $this->option('queued');

        if ($queued) {
            ExpireBonusBatchesJob::dispatch($limit, $maxIterations);
            $this->info('Задача сгорания бонусов отправлена в очередь.');

            return self::SUCCESS;
        }

        $this->info('Запуск синхронного сгорания бонусных партий...');

        $totalExpiredBatches = 0;
        $totalExpiredPoints = 0;
        $iterations = 0;

        while ($iterations < $maxIterations) {
            $iterations++;
            $result = $bonusService->expireBatches(null, $limit);

            $expiredBatches = (int) ($result['expired_batches'] ?? 0);
            $expiredPoints = (int) ($result['expired_points'] ?? 0);
            $totalExpiredBatches += $expiredBatches;
            $totalExpiredPoints += $expiredPoints;

            if ($expiredBatches === 0) {
                break;
            }
        }

        $this->info("Готово. Итераций: {$iterations}");
        $this->info("Сгоревших партий: {$totalExpiredBatches}");
        $this->info("Сгоревших баллов: {$totalExpiredPoints}");

        if ($iterations >= $maxIterations) {
            $this->warn('Достигнут лимит итераций. Если есть больше просроченных партий, следующий запуск продолжит обработку.');
        }

        return self::SUCCESS;
    }
}
