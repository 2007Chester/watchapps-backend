<?php

namespace App\Console\Commands;

use App\Models\BonusBatch;
use App\Models\BonusLedger;
use App\Models\UserBonusBalance;
use App\Models\WatchfaceSale;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AuditRetroBonusAccruals extends Command
{
    protected $signature = 'watchapps:bonus-audit-retro-accrual
                            {--from=2026-03-08 13:42:03 : Время включения корректной схемы начислений}
                            {--limit=0 : Ограничить количество обрабатываемых записей (0 = без лимита)}
                            {--user-id= : Проверять только конкретного пользователя}
                            {--order-id= : Проверять только конкретный order_id}
                            {--apply : Применить корректировки (по умолчанию только dry-run)}
                            {--show-items : Показать подробный список найденных записей}';

    protected $description = 'Аудит и исправление ретро-начислений бонусов за старые покупки';

    public function handle(): int
    {
        $fromRaw = (string) $this->option('from');
        try {
            $from = Carbon::parse($fromRaw);
        } catch (\Throwable) {
            $this->error('Неверный формат --from. Пример: "2026-03-08 13:42:03"');

            return self::FAILURE;
        }

        $limit = max(0, (int) $this->option('limit'));
        $userId = $this->option('user-id');
        $orderId = $this->option('order-id');
        $apply = (bool) $this->option('apply');
        $showItems = (bool) $this->option('show-items');

        $candidates = $this->resolveSuspiciousAccruals($from, $limit, $userId, $orderId);

        if ($candidates->isEmpty()) {
            $this->info('Подозрительных ретро-начислений не найдено.');

            return self::SUCCESS;
        }

        $points = (int) $candidates->sum('amount');
        $usersCount = $candidates->pluck('user_id')->unique()->count();
        $this->info('Найдено записей: '.$candidates->count());
        $this->info('Сумма баллов к корректировке: '.$points);
        $this->info('Затронуто пользователей: '.$usersCount);

        if ($showItems) {
            foreach ($candidates as $row) {
                $this->line(sprintf(
                    '#%d user=%d order=%s amount=%d ledger_at=%s sale_at=%s',
                    (int) $row->id,
                    (int) $row->user_id,
                    (string) $row->order_id,
                    (int) $row->amount,
                    (string) $row->ledger_created_at,
                    (string) $row->sale_created_at
                ));
            }
        }

        if (! $apply) {
            $this->warn('Dry-run: корректировки не применялись. Добавьте --apply для выполнения.');

            return self::SUCCESS;
        }

        $appliedEntries = 0;
        $appliedPoints = 0;
        $skippedEntries = 0;

        foreach ($candidates as $candidate) {
            $result = $this->applyCorrectionForLedger((int) $candidate->id, $from);
            if ($result['applied']) {
                $appliedEntries++;
                $appliedPoints += (int) $result['amount'];
            } else {
                $skippedEntries++;
            }
        }

        $this->info('Корректировка завершена.');
        $this->info('Применено записей: '.$appliedEntries);
        $this->info('Списано баллов: '.$appliedPoints);
        $this->info('Пропущено (уже исправлены/неактуальны): '.$skippedEntries);

        return self::SUCCESS;
    }

    private function resolveSuspiciousAccruals(
        Carbon $from,
        int $limit = 0,
        mixed $userId = null,
        mixed $orderId = null
    ): Collection {
        $query = BonusLedger::query()
            ->from('bonus_ledger as bl')
            ->join('watchface_sales as ws', 'ws.order_id', '=', 'bl.order_id')
            ->where('bl.operation_type', BonusLedger::OPERATION_ACCRUAL)
            ->where('bl.created_at', '>=', $from)
            ->where('ws.created_at', '<', $from)
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('bonus_ledger as fix')
                    ->whereRaw("fix.idempotency_key = CONCAT('fix:retro-accrual:', bl.id)");
            })
            ->select([
                'bl.id',
                'bl.user_id',
                'bl.order_id',
                'bl.amount',
                DB::raw('bl.created_at as ledger_created_at'),
                DB::raw('ws.created_at as sale_created_at'),
            ])
            ->orderBy('bl.id');

        if ($userId !== null && $userId !== '') {
            $query->where('bl.user_id', (int) $userId);
        }

        if ($orderId !== null && $orderId !== '') {
            $query->where('bl.order_id', (string) $orderId);
        }

        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query->get();
    }

    private function applyCorrectionForLedger(int $ledgerId, Carbon $from): array
    {
        return DB::transaction(function () use ($ledgerId, $from) {
            $source = BonusLedger::query()
                ->whereKey($ledgerId)
                ->lockForUpdate()
                ->first();

            if (
                ! $source
                || $source->operation_type !== BonusLedger::OPERATION_ACCRUAL
                || ! $source->order_id
                || $source->created_at->lt($from)
            ) {
                return ['applied' => false, 'amount' => 0];
            }

            $fixIdempotencyKey = 'fix:retro-accrual:'.$source->id;
            $alreadyFixed = BonusLedger::query()
                ->where('idempotency_key', $fixIdempotencyKey)
                ->exists();
            if ($alreadyFixed) {
                return ['applied' => false, 'amount' => 0];
            }

            $sale = WatchfaceSale::query()
                ->where('order_id', $source->order_id)
                ->first();
            if (! $sale || $sale->created_at->gte($from)) {
                return ['applied' => false, 'amount' => 0];
            }

            $amount = (int) $source->amount;
            if ($amount <= 0) {
                return ['applied' => false, 'amount' => 0];
            }

            $balance = UserBonusBalance::query()
                ->where('user_id', $source->user_id)
                ->lockForUpdate()
                ->first();

            if (! $balance) {
                UserBonusBalance::query()->firstOrCreate(
                    ['user_id' => $source->user_id],
                    [
                        'available_balance' => 0,
                        'total_credited' => 0,
                        'total_debited' => 0,
                    ]
                );

                $balance = UserBonusBalance::query()
                    ->where('user_id', $source->user_id)
                    ->lockForUpdate()
                    ->first();
            }

            $remainingToDebitFromBatches = $amount;
            $batches = BonusBatch::query()
                ->where('user_id', $source->user_id)
                ->where('status', BonusBatch::STATUS_ACTIVE)
                ->where('amount_remaining', '>', 0)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($batches as $batch) {
                if ($remainingToDebitFromBatches <= 0) {
                    break;
                }

                $debitAmount = min((int) $batch->amount_remaining, $remainingToDebitFromBatches);
                if ($debitAmount <= 0) {
                    continue;
                }

                $batch->amount_spent = (int) $batch->amount_spent + $debitAmount;
                $batch->amount_remaining = (int) $batch->amount_remaining - $debitAmount;
                if ((int) $batch->amount_remaining === 0) {
                    $batch->status = BonusBatch::STATUS_SPENT;
                    $batch->consumed_at = now();
                }
                $batch->save();

                $remainingToDebitFromBatches -= $debitAmount;
            }

            $balanceBefore = (int) ($balance->available_balance ?? 0);
            $balanceAfter = $balanceBefore - $amount;

            BonusLedger::query()->create([
                'user_id' => $source->user_id,
                'operation_type' => BonusLedger::OPERATION_MANUAL_ADJUSTMENT,
                'direction' => BonusLedger::DIRECTION_DEBIT,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'idempotency_key' => $fixIdempotencyKey,
                'order_id' => $source->order_id,
                'meta' => [
                    'source' => 'bonus_retro_fix',
                    'reason' => 'retroactive_accrual_for_old_sale',
                    'target_ledger_id' => (int) $source->id,
                    'target_order_id' => (string) $source->order_id,
                    'sale_created_at' => optional($sale->created_at)->toIso8601String(),
                    'bonus_enabled_at' => $from->toIso8601String(),
                    'batches_debited' => $amount - $remainingToDebitFromBatches,
                    'unallocated_debit' => $remainingToDebitFromBatches,
                ],
            ]);

            $balance->available_balance = $balanceAfter;
            $balance->total_debited = (int) $balance->total_debited + $amount;
            $balance->save();

            return ['applied' => true, 'amount' => $amount];
        });
    }
}
