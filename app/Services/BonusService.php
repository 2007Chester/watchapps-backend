<?php

namespace App\Services;

use App\Models\BonusBatch;
use App\Models\BonusBatchSpend;
use App\Models\BonusLedger;
use App\Models\BonusProgramSetting;
use App\Models\UserBonusBalance;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class BonusService
{
    public function previewRedeem(int $userId, float $productPrice): array
    {
        $settings = $this->getProgramSettings();
        $availableBalance = max(0, $this->getRawBalance($userId));

        if (! $settings['is_enabled'] || $productPrice <= 0 || $availableBalance <= 0) {
            return [
                'is_enabled' => (bool) $settings['is_enabled'],
                'available_balance' => $availableBalance,
                'max_redeem_points' => 0,
                'applied_points' => 0,
                'cash_amount' => round(max(0, $productPrice), 2),
            ];
        }

        $maxByPercent = (int) floor($productPrice * ($settings['max_redeem_percent'] / 100));
        $appliedPoints = max(0, min($availableBalance, $maxByPercent));

        return [
            'is_enabled' => true,
            'available_balance' => $availableBalance,
            'max_redeem_points' => $maxByPercent,
            'applied_points' => $appliedPoints,
            'cash_amount' => round(max(0, $productPrice - $appliedPoints), 2),
        ];
    }

    public function applySpendForOrder(
        int $userId,
        int $requestedPoints,
        string $idempotencyKey,
        ?string $orderId = null,
        array $meta = []
    ): array {
        if ($requestedPoints <= 0) {
            return [
                'applied_points' => 0,
                'ledger' => null,
                'allocations' => [],
                'available_balance' => max(0, $this->getRawBalance($userId)),
                'idempotent' => false,
            ];
        }

        try {
            return DB::transaction(function () use ($userId, $requestedPoints, $idempotencyKey, $orderId, $meta) {
                $existing = BonusLedger::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    $this->audit('bonus.spend.idempotent', [
                        'bonus_event_id' => $idempotencyKey,
                        'user_id' => $userId,
                        'order_id' => $orderId,
                        'idempotency_key' => $idempotencyKey,
                        'amount' => (int) $existing->amount,
                    ]);

                    return $this->buildSpendResponse($existing, true);
                }

                $balance = $this->lockUserBalance($userId);
                $spendAmount = min(max(0, $balance->available_balance), $requestedPoints);

                if ($spendAmount <= 0) {
                    return [
                        'applied_points' => 0,
                        'ledger' => null,
                        'allocations' => [],
                        'available_balance' => max(0, $balance->available_balance),
                        'idempotent' => false,
                    ];
                }

                $balanceBefore = (int) $balance->available_balance;
                $balanceAfter = $balanceBefore - $spendAmount;
                $remainingToAllocate = $spendAmount;

                $batches = $this->activeBatchesQuery($userId)->get();
                $allocations = [];

                foreach ($batches as $batch) {
                    if ($remainingToAllocate <= 0) {
                        break;
                    }

                    $canSpendFromBatch = min((int) $batch->amount_remaining, $remainingToAllocate);
                    if ($canSpendFromBatch <= 0) {
                        continue;
                    }

                    $batch->amount_spent = (int) $batch->amount_spent + $canSpendFromBatch;
                    $batch->amount_remaining = (int) $batch->amount_remaining - $canSpendFromBatch;
                    if ((int) $batch->amount_remaining === 0) {
                        $batch->status = BonusBatch::STATUS_SPENT;
                        $batch->consumed_at = now();
                    }
                    $batch->save();

                    $allocations[] = [
                        'batch_id' => (int) $batch->id,
                        'amount' => $canSpendFromBatch,
                    ];

                    $remainingToAllocate -= $canSpendFromBatch;
                }

                if ($remainingToAllocate > 0) {
                    throw new RuntimeException('Недостаточно активных бонусных партий для списания.');
                }

                $ledger = BonusLedger::query()->create([
                    'user_id' => $userId,
                    'operation_type' => BonusLedger::OPERATION_SPEND,
                    'direction' => BonusLedger::DIRECTION_DEBIT,
                    'amount' => $spendAmount,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'idempotency_key' => $idempotencyKey,
                    'order_id' => $orderId,
                    'meta' => $meta,
                ]);

                foreach ($allocations as $allocation) {
                    BonusBatchSpend::query()->create([
                        'batch_id' => $allocation['batch_id'],
                        'spend_ledger_id' => $ledger->id,
                        'amount' => $allocation['amount'],
                    ]);
                }

                $balance->available_balance = $balanceAfter;
                $balance->total_debited = (int) $balance->total_debited + $spendAmount;
                $balance->save();

                $this->audit('bonus.spend.applied', [
                    'bonus_event_id' => $idempotencyKey,
                    'user_id' => $userId,
                    'order_id' => $orderId,
                    'idempotency_key' => $idempotencyKey,
                    'amount' => $spendAmount,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'allocations' => $allocations,
                ]);

                return $this->buildSpendResponse($ledger, false);
            });
        } catch (QueryException $e) {
            if ($this->isDuplicateKeyError($e)) {
                $existing = BonusLedger::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing) {
                    return $this->buildSpendResponse($existing, true);
                }
            }

            throw $e;
        }
    }

    public function applyAccrualForOrder(
        int $userId,
        float $cashAmount,
        string $idempotencyKey,
        ?string $orderId = null,
        array $meta = []
    ): array {
        $settings = $this->getProgramSettings();
        $accrualPoints = $this->calculateAccrualPoints($cashAmount, $settings['accrual_percent']);
        if (! $settings['is_enabled'] || $accrualPoints <= 0) {
            return [
                'accrued_points' => 0,
                'ledger' => null,
                'batch' => null,
                'available_balance' => max(0, $this->getRawBalance($userId)),
                'idempotent' => false,
            ];
        }

        try {
            return DB::transaction(function () use ($userId, $accrualPoints, $idempotencyKey, $orderId, $meta, $settings) {
                $existing = BonusLedger::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing) {
                    $this->audit('bonus.accrual.idempotent', [
                        'bonus_event_id' => $idempotencyKey,
                        'user_id' => $userId,
                        'order_id' => $orderId,
                        'idempotency_key' => $idempotencyKey,
                        'amount' => (int) $existing->amount,
                    ]);

                    return $this->buildAccrualResponse($existing, true);
                }

                $balance = $this->lockUserBalance($userId);
                $balanceBefore = (int) $balance->available_balance;
                $balanceAfter = $balanceBefore + $accrualPoints;

                $ledger = BonusLedger::query()->create([
                    'user_id' => $userId,
                    'operation_type' => BonusLedger::OPERATION_ACCRUAL,
                    'direction' => BonusLedger::DIRECTION_CREDIT,
                    'amount' => $accrualPoints,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'idempotency_key' => $idempotencyKey,
                    'order_id' => $orderId,
                    'meta' => $meta,
                ]);

                $batch = BonusBatch::query()->create([
                    'user_id' => $userId,
                    'accrual_ledger_id' => $ledger->id,
                    'amount_total' => $accrualPoints,
                    'amount_spent' => 0,
                    'amount_remaining' => $accrualPoints,
                    'status' => BonusBatch::STATUS_ACTIVE,
                    'expires_at' => $this->buildExpiresAt($settings['points_lifetime_days']),
                ]);

                $balance->available_balance = $balanceAfter;
                $balance->total_credited = (int) $balance->total_credited + $accrualPoints;
                $balance->save();

                $this->audit('bonus.accrual.applied', [
                    'bonus_event_id' => $idempotencyKey,
                    'user_id' => $userId,
                    'order_id' => $orderId,
                    'idempotency_key' => $idempotencyKey,
                    'amount' => $accrualPoints,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'batch_id' => (int) $batch->id,
                ]);

                return $this->buildAccrualResponse($ledger, false, $batch);
            });
        } catch (QueryException $e) {
            if ($this->isDuplicateKeyError($e)) {
                $existing = BonusLedger::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing) {
                    return $this->buildAccrualResponse($existing, true);
                }
            }

            throw $e;
        }
    }

    public function applyRegistrationBonus(
        int $userId,
        int $bonusPoints,
        string $idempotencyKey,
        array $meta = []
    ): array {
        if ($bonusPoints <= 0) {
            return [
                'accrued_points' => 0,
                'ledger' => null,
                'batch' => null,
                'available_balance' => max(0, $this->getRawBalance($userId)),
                'idempotent' => false,
            ];
        }

        $settings = $this->getProgramSettings();
        if (! $settings['is_enabled']) {
            return [
                'accrued_points' => 0,
                'ledger' => null,
                'batch' => null,
                'available_balance' => max(0, $this->getRawBalance($userId)),
                'idempotent' => false,
            ];
        }

        try {
            return DB::transaction(function () use ($userId, $bonusPoints, $idempotencyKey, $meta, $settings) {
                $existing = BonusLedger::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing) {
                    $this->audit('bonus.registration.idempotent', [
                        'bonus_event_id' => $idempotencyKey,
                        'user_id' => $userId,
                        'idempotency_key' => $idempotencyKey,
                        'amount' => (int) $existing->amount,
                    ]);

                    return $this->buildAccrualResponse($existing, true);
                }

                $balance = $this->lockUserBalance($userId);
                $balanceBefore = (int) $balance->available_balance;
                $balanceAfter = $balanceBefore + $bonusPoints;

                $ledger = BonusLedger::query()->create([
                    'user_id' => $userId,
                    'operation_type' => BonusLedger::OPERATION_MANUAL_ADJUSTMENT,
                    'direction' => BonusLedger::DIRECTION_CREDIT,
                    'amount' => $bonusPoints,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'idempotency_key' => $idempotencyKey,
                    'order_id' => null,
                    'meta' => $meta,
                ]);

                $batch = BonusBatch::query()->create([
                    'user_id' => $userId,
                    'accrual_ledger_id' => $ledger->id,
                    'amount_total' => $bonusPoints,
                    'amount_spent' => 0,
                    'amount_remaining' => $bonusPoints,
                    'status' => BonusBatch::STATUS_ACTIVE,
                    'expires_at' => $this->buildExpiresAt($settings['points_lifetime_days']),
                ]);

                $balance->available_balance = $balanceAfter;
                $balance->total_credited = (int) $balance->total_credited + $bonusPoints;
                $balance->save();

                $this->audit('bonus.registration.applied', [
                    'bonus_event_id' => $idempotencyKey,
                    'user_id' => $userId,
                    'idempotency_key' => $idempotencyKey,
                    'amount' => $bonusPoints,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'batch_id' => (int) $batch->id,
                ]);

                return $this->buildAccrualResponse($ledger, false, $batch);
            });
        } catch (QueryException $e) {
            if ($this->isDuplicateKeyError($e)) {
                $existing = BonusLedger::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing) {
                    return $this->buildAccrualResponse($existing, true);
                }
            }

            throw $e;
        }
    }

    public function handleRefund(
        int $userId,
        string $orderId,
        string $returnSpendIdempotencyKey,
        string $reverseAccrualIdempotencyKey,
        array $meta = []
    ): array {
        return DB::transaction(function () use (
            $userId,
            $orderId,
            $returnSpendIdempotencyKey,
            $reverseAccrualIdempotencyKey,
            $meta
        ) {
            $balance = $this->lockUserBalance($userId);

            $returnSpendResult = $this->applyRefundReturnSpend(
                $userId,
                $orderId,
                $returnSpendIdempotencyKey,
                $meta,
                $balance
            );

            $reverseAccrualResult = $this->applyRefundReverseAccrual(
                $userId,
                $orderId,
                $reverseAccrualIdempotencyKey,
                $meta,
                $balance
            );

            $this->audit('bonus.refund.processed', [
                'bonus_event_id' => sprintf('refund:%s', $orderId),
                'user_id' => $userId,
                'order_id' => $orderId,
                'return_spend_idempotency_key' => $returnSpendIdempotencyKey,
                'reverse_accrual_idempotency_key' => $reverseAccrualIdempotencyKey,
                'return_spend_amount' => (int) ($returnSpendResult['amount'] ?? 0),
                'reverse_accrual_amount' => (int) ($reverseAccrualResult['amount'] ?? 0),
                'return_spend_idempotent' => (bool) ($returnSpendResult['idempotent'] ?? false),
                'reverse_accrual_idempotent' => (bool) ($reverseAccrualResult['idempotent'] ?? false),
                'raw_available_balance' => (int) $balance->available_balance,
                'available_balance' => max(0, (int) $balance->available_balance),
            ]);

            return [
                'order_id' => $orderId,
                'return_spend' => $returnSpendResult,
                'reverse_accrual' => $reverseAccrualResult,
                'available_balance' => max(0, (int) $balance->available_balance),
                'raw_available_balance' => (int) $balance->available_balance,
            ];
        });
    }

    public function expireBatches(?int $userId = null, int $limit = 500): array
    {
        $now = now();
        $query = BonusBatch::query()
            ->where('status', BonusBatch::STATUS_ACTIVE)
            ->where('amount_remaining', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->orderBy('expires_at')
            ->orderBy('id')
            ->limit(max(1, $limit));

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $candidateBatchIds = $query->pluck('id');
        $expiredCount = 0;
        $expiredAmount = 0;

        foreach ($candidateBatchIds as $batchId) {
            $result = DB::transaction(function () use ($batchId, $now) {
                $batch = BonusBatch::query()
                    ->whereKey($batchId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $batch
                    || $batch->status !== BonusBatch::STATUS_ACTIVE
                    || (int) $batch->amount_remaining <= 0
                    || ! $batch->expires_at
                    || $batch->expires_at->gt($now)
                ) {
                    return ['expired' => false, 'amount' => 0];
                }

                $idempotencyKey = sprintf('expire:%d', $batch->id);
                $existingLedger = BonusLedger::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existingLedger) {
                    return ['expired' => false, 'amount' => 0];
                }

                $balance = $this->lockUserBalance((int) $batch->user_id);
                $amount = (int) $batch->amount_remaining;

                $balanceBefore = (int) $balance->available_balance;
                $balanceAfter = max(0, $balanceBefore - $amount);

                BonusLedger::query()->create([
                    'user_id' => $batch->user_id,
                    'operation_type' => BonusLedger::OPERATION_EXPIRE,
                    'direction' => BonusLedger::DIRECTION_DEBIT,
                    'amount' => $amount,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'idempotency_key' => $idempotencyKey,
                    'order_id' => null,
                    'meta' => [
                        'batch_id' => $batch->id,
                        'expires_at' => optional($batch->expires_at)->toIso8601String(),
                    ],
                ]);

                $batch->amount_spent = (int) $batch->amount_spent + $amount;
                $batch->amount_remaining = 0;
                $batch->status = BonusBatch::STATUS_EXPIRED;
                $batch->consumed_at = $now;
                $batch->save();

                $balance->available_balance = $balanceAfter;
                $balance->total_debited = (int) $balance->total_debited + $amount;
                $balance->save();

                $this->audit('bonus.expire.batch', [
                    'bonus_event_id' => $idempotencyKey,
                    'user_id' => (int) $batch->user_id,
                    'batch_id' => (int) $batch->id,
                    'idempotency_key' => $idempotencyKey,
                    'amount' => $amount,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'expires_at' => optional($batch->expires_at)->toIso8601String(),
                ]);

                return ['expired' => true, 'amount' => $amount];
            });

            if ($result['expired']) {
                $expiredCount++;
                $expiredAmount += (int) $result['amount'];
            }
        }

        $summary = [
            'expired_batches' => $expiredCount,
            'expired_points' => $expiredAmount,
        ];

        $this->audit('bonus.expire.summary', [
            'bonus_event_id' => sprintf('expire-run:%s', now()->format('YmdHisv')),
            'user_id' => $userId,
            'expired_batches' => $expiredCount,
            'expired_points' => $expiredAmount,
            'limit' => max(1, $limit),
        ]);

        return $summary;
    }

    private function applyRefundReturnSpend(
        int $userId,
        string $orderId,
        string $idempotencyKey,
        array $meta,
        UserBonusBalance $balance
    ): array {
        $existing = BonusLedger::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing) {
            return [
                'ledger' => $existing,
                'amount' => (int) $existing->amount,
                'idempotent' => true,
            ];
        }

        $amountToReturn = (int) BonusLedger::query()
            ->where('user_id', $userId)
            ->where('order_id', $orderId)
            ->where('operation_type', BonusLedger::OPERATION_SPEND)
            ->sum('amount');

        if ($amountToReturn <= 0) {
            return [
                'ledger' => null,
                'amount' => 0,
                'idempotent' => false,
            ];
        }

        $settings = $this->getProgramSettings();
        $balanceBefore = (int) $balance->available_balance;
        $balanceAfter = $balanceBefore + $amountToReturn;

        $ledger = BonusLedger::query()->create([
            'user_id' => $userId,
            'operation_type' => BonusLedger::OPERATION_REFUND_RETURN_SPEND,
            'direction' => BonusLedger::DIRECTION_CREDIT,
            'amount' => $amountToReturn,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'idempotency_key' => $idempotencyKey,
            'order_id' => $orderId,
            'meta' => $meta,
        ]);

        BonusBatch::query()->create([
            'user_id' => $userId,
            'accrual_ledger_id' => $ledger->id,
            'amount_total' => $amountToReturn,
            'amount_spent' => 0,
            'amount_remaining' => $amountToReturn,
            'status' => BonusBatch::STATUS_ACTIVE,
            'expires_at' => $this->buildExpiresAt($settings['points_lifetime_days']),
        ]);

        $balance->available_balance = $balanceAfter;
        $balance->total_credited = (int) $balance->total_credited + $amountToReturn;
        $balance->save();

        return [
            'ledger' => $ledger,
            'amount' => $amountToReturn,
            'idempotent' => false,
        ];
    }

    private function applyRefundReverseAccrual(
        int $userId,
        string $orderId,
        string $idempotencyKey,
        array $meta,
        UserBonusBalance $balance
    ): array {
        $existing = BonusLedger::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing) {
            return [
                'ledger' => $existing,
                'amount' => (int) $existing->amount,
                'idempotent' => true,
            ];
        }

        $amountToReverse = (int) BonusLedger::query()
            ->where('user_id', $userId)
            ->where('order_id', $orderId)
            ->where('operation_type', BonusLedger::OPERATION_ACCRUAL)
            ->sum('amount');

        if ($amountToReverse <= 0) {
            return [
                'ledger' => null,
                'amount' => 0,
                'idempotent' => false,
            ];
        }

        $balanceBefore = (int) $balance->available_balance;
        $safeAvailable = max(0, $balanceBefore);
        $amountToReverse = min($amountToReverse, $safeAvailable);
        if ($amountToReverse <= 0) {
            return [
                'ledger' => null,
                'amount' => 0,
                'idempotent' => false,
            ];
        }

        $this->debitActiveBatchesFifo($userId, $amountToReverse);

        $balanceAfter = $balanceBefore - $amountToReverse;

        $ledger = BonusLedger::query()->create([
            'user_id' => $userId,
            'operation_type' => BonusLedger::OPERATION_REFUND_REVERSE_ACCRUAL,
            'direction' => BonusLedger::DIRECTION_DEBIT,
            'amount' => $amountToReverse,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'idempotency_key' => $idempotencyKey,
            'order_id' => $orderId,
            'meta' => $meta,
        ]);

        $balance->available_balance = $balanceAfter;
        $balance->total_debited = (int) $balance->total_debited + $amountToReverse;
        $balance->save();

        return [
            'ledger' => $ledger,
            'amount' => $amountToReverse,
            'idempotent' => false,
        ];
    }

    private function debitActiveBatchesFifo(int $userId, int $amount): void
    {
        $remaining = max(0, $amount);
        if ($remaining === 0) {
            return;
        }

        $batches = $this->activeBatchesQuery($userId)->get();
        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $debitAmount = min((int) $batch->amount_remaining, $remaining);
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

            $remaining -= $debitAmount;
        }
    }

    private function lockUserBalance(int $userId): UserBonusBalance
    {
        $balance = UserBonusBalance::query()
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->first();

        if ($balance) {
            if ((int) $balance->available_balance < 0) {
                // Нормализуем исторические артефакты: в системе не допускаем минусовой баланс.
                $balance->available_balance = 0;
                $balance->save();
            }

            return $balance;
        }

        UserBonusBalance::query()->firstOrCreate(
            ['user_id' => $userId],
            [
                'available_balance' => 0,
                'total_credited' => 0,
                'total_debited' => 0,
            ]
        );

        return UserBonusBalance::query()
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function activeBatchesQuery(int $userId)
    {
        return BonusBatch::query()
            ->where('user_id', $userId)
            ->where('status', BonusBatch::STATUS_ACTIVE)
            ->where('amount_remaining', '>', 0)
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate();
    }

    private function getProgramSettings(): array
    {
        $settings = BonusProgramSetting::query()->latest('id')->first();

        return [
            'is_enabled' => $settings?->is_enabled ?? true,
            'accrual_percent' => (float) ($settings?->accrual_percent ?? 0),
            'max_redeem_percent' => (float) ($settings?->max_redeem_percent ?? 0),
            'points_lifetime_days' => (int) ($settings?->points_lifetime_days ?? 365),
            'registration_bonus_points' => (int) ($settings?->registration_bonus_points ?? 0),
        ];
    }

    private function buildExpiresAt(int $lifetimeDays): ?CarbonInterface
    {
        if ($lifetimeDays <= 0) {
            return null;
        }

        return Carbon::now()->addDays($lifetimeDays);
    }

    private function calculateAccrualPoints(float $cashAmount, float $accrualPercent): int
    {
        if ($cashAmount <= 0 || $accrualPercent <= 0) {
            return 0;
        }

        return (int) floor($cashAmount * ($accrualPercent / 100));
    }

    private function getRawBalance(int $userId): int
    {
        $balance = UserBonusBalance::query()->where('user_id', $userId)->first();

        return (int) ($balance?->available_balance ?? 0);
    }

    private function isDuplicateKeyError(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000';
    }

    private function buildSpendResponse(BonusLedger $ledger, bool $idempotent): array
    {
        $allocations = BonusBatchSpend::query()
            ->where('spend_ledger_id', $ledger->id)
            ->orderBy('id')
            ->get(['batch_id', 'amount'])
            ->map(fn (BonusBatchSpend $spend) => [
                'batch_id' => (int) $spend->batch_id,
                'amount' => (int) $spend->amount,
            ])
            ->all();

        return [
            'applied_points' => (int) $ledger->amount,
            'ledger' => $ledger,
            'allocations' => $allocations,
            'available_balance' => max(0, (int) $ledger->balance_after),
            'raw_available_balance' => (int) $ledger->balance_after,
            'idempotent' => $idempotent,
        ];
    }

    private function buildAccrualResponse(BonusLedger $ledger, bool $idempotent, ?BonusBatch $batch = null): array
    {
        if (! $batch) {
            $batch = BonusBatch::query()
                ->where('accrual_ledger_id', $ledger->id)
                ->orderByDesc('id')
                ->first();
        }

        return [
            'accrued_points' => (int) $ledger->amount,
            'ledger' => $ledger,
            'batch' => $batch,
            'available_balance' => max(0, (int) $ledger->balance_after),
            'raw_available_balance' => (int) $ledger->balance_after,
            'idempotent' => $idempotent,
        ];
    }

    private function audit(string $event, array $context = []): void
    {
        Log::info($event, $context);
    }
}
