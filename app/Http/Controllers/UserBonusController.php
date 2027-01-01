<?php

namespace App\Http\Controllers;

use App\Models\BonusBatch;
use App\Models\BonusLedger;
use App\Models\BonusProgramSetting;
use App\Models\UserBonusBalance;
use App\Models\Watchface;
use App\Services\BonusService;
use App\Support\WatchfacePricing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserBonusController extends Controller
{
    public function __construct(private BonusService $bonusService) {}

    public function show(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $balance = UserBonusBalance::query()->where('user_id', $userId)->first();
        $settings = $this->resolveCurrentSettings();
        $nextExpiryBatch = BonusBatch::query()
            ->where('user_id', $userId)
            ->where('status', BonusBatch::STATUS_ACTIVE)
            ->where('amount_remaining', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->orderBy('expires_at')
            ->first();

        $rawBalance = (int) ($balance?->available_balance ?? 0);
        $nextExpiringPoints = 0;
        $nextExpiringAt = null;

        if ($nextExpiryBatch && $nextExpiryBatch->expires_at) {
            // Показываем именно "первые" баллы: ближайший batch по FIFO,
            // а не сумму всех batch-ей с одинаковой датой.
            $nextExpiringAt = $nextExpiryBatch->expires_at->toIso8601String();
            $nextExpiringPoints = (int) $nextExpiryBatch->amount_remaining;
        }

        return response()->json([
            'available_balance' => max(0, $rawBalance),
            'raw_available_balance' => $rawBalance,
            'total_credited' => (int) ($balance?->total_credited ?? 0),
            'total_debited' => (int) ($balance?->total_debited ?? 0),
            'next_expiring_points' => max(0, $nextExpiringPoints),
            'next_expiring_at' => $nextExpiringAt,
            'program' => $settings,
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);

        $ledger = BonusLedger::query()
            ->where('user_id', $userId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $items = $ledger->getCollection()->map(function (BonusLedger $entry) {
            $rawBalanceAfter = (int) $entry->balance_after;

            return [
                'id' => (int) $entry->id,
                'operation_type' => $entry->operation_type,
                'direction' => $entry->direction,
                'amount' => (int) $entry->amount,
                'balance_before' => (int) $entry->balance_before,
                'balance_after' => $rawBalanceAfter,
                'available_balance' => max(0, $rawBalanceAfter),
                'raw_available_balance' => $rawBalanceAfter,
                'order_id' => $entry->order_id,
                'meta' => $entry->meta ?? [],
                'created_at' => optional($entry->created_at)->toIso8601String(),
            ];
        })->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $ledger->currentPage(),
                'per_page' => $ledger->perPage(),
                'total' => $ledger->total(),
                'last_page' => $ledger->lastPage(),
            ],
        ]);
    }

    public function previewProduct(Request $request, int $id): JsonResponse
    {
        $watchface = Watchface::query()->with('prices')->findOrFail($id);
        $user = $request->user();
        $payable = WatchfacePricing::payable($watchface);
        $finalPrice = (float) $payable['amount'];
        $currency = $payable['currency'];
        $hasActiveDiscount = $payable['discount_price'] !== null;
        $bonusInLocalCurrency = $currency === WatchfacePricing::DEFAULT_CURRENCY;

        $settings = $this->resolveCurrentSettings();
        $preview = $bonusInLocalCurrency
            ? $this->bonusService->previewRedeem((int) $user->id, $finalPrice)
            : [
                'is_enabled' => false,
                'available_balance' => 0,
                'max_redeem_points' => 0,
                'applied_points' => 0,
                'cash_amount' => round(max(0, $finalPrice), 2),
            ];
        if ($hasActiveDiscount || ! $bonusInLocalCurrency) {
            $rawBalance = (int) (UserBonusBalance::query()
                ->where('user_id', (int) $user->id)
                ->value('available_balance') ?? 0);
            $preview = [
                'is_enabled' => false,
                'available_balance' => max(0, $rawBalance),
                'max_redeem_points' => 0,
                'applied_points' => 0,
                'cash_amount' => round(max(0, $finalPrice), 2),
            ];
        }
        $isEmailVerified = (bool) $user->email_verified_at;

        $maxRedeemPercent = ($hasActiveDiscount || ! $bonusInLocalCurrency)
            ? 0.0
            : (float) ($settings['max_redeem_percent'] ?? 0);

        return response()->json([
            'product_id' => (int) $watchface->id,
            'price' => round($finalPrice, 2),
            'currency' => $currency,
            'accrual_percent' => (float) ($settings['accrual_percent'] ?? 0),
            'can_accrue_bonus' => $isEmailVerified && $bonusInLocalCurrency,
            'accrual_requires_email_verification' => ! $isEmailVerified,
            'can_spend_bonus' => ! $hasActiveDiscount && $bonusInLocalCurrency,
            'spend_blocked_by_discount' => $hasActiveDiscount,
            'max_redeem_percent' => $maxRedeemPercent,
            'bonus_preview' => $preview,
        ]);
    }

    public function publicPromoSettings(): JsonResponse
    {
        $settings = $this->resolveCurrentSettings();

        return response()->json([
            'registration_bonus_points' => max(0, (int) ($settings['registration_bonus_points'] ?? 0)),
        ]);
    }

    private function resolveCurrentSettings(): array
    {
        $settings = BonusProgramSetting::query()->latest('id')->first();

        return [
            'is_enabled' => (bool) ($settings?->is_enabled ?? true),
            'accrual_percent' => round((float) ($settings?->accrual_percent ?? 0), 2),
            'max_redeem_percent' => round((float) ($settings?->max_redeem_percent ?? 0), 2),
            'points_lifetime_days' => (int) ($settings?->points_lifetime_days ?? BonusProgramSetting::DEFAULT_POINTS_LIFETIME_DAYS),
            'registration_bonus_points' => (int) ($settings?->registration_bonus_points ?? 0),
            'updated_at' => optional($settings?->updated_at)->toIso8601String(),
        ];
    }
}
