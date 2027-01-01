<?php

namespace Tests\Feature;

use App\Models\BonusBatch;
use App\Models\BonusLedger;
use App\Models\BonusProgramSetting;
use App\Models\User;
use App\Models\UserBonusBalance;
use App\Services\BonusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BonusServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchase_with_and_without_bonus_points(): void
    {
        $this->createSettings(accrualPercent: 10, maxRedeemPercent: 50);
        $user = User::factory()->create();
        $service = app(BonusService::class);

        $noBonusPreview = $service->previewRedeem((int) $user->id, 200.0);
        $this->assertSame(0, $noBonusPreview['applied_points']);
        $this->assertSame(200.0, $noBonusPreview['cash_amount']);

        $accrual = $service->applyAccrualForOrder(
            (int) $user->id,
            1000.0,
            'purchase:order-a:accrual',
            'order-a'
        );

        $this->assertSame(100, $accrual['accrued_points']);

        $withBonusPreview = $service->previewRedeem((int) $user->id, 200.0);
        $this->assertSame(100, $withBonusPreview['applied_points']);
        $this->assertSame(100.0, $withBonusPreview['cash_amount']);

        $spend = $service->applySpendForOrder(
            (int) $user->id,
            100,
            'purchase:order-b:spend',
            'order-b'
        );

        $this->assertSame(100, $spend['applied_points']);
        $this->assertSame(0, $spend['available_balance']);
    }

    public function test_redeem_limits_respect_program_percent(): void
    {
        $this->createSettings(accrualPercent: 0, maxRedeemPercent: 30);
        $user = User::factory()->create();
        $service = app(BonusService::class);

        UserBonusBalance::query()->create([
            'user_id' => $user->id,
            'available_balance' => 500,
            'total_credited' => 500,
            'total_debited' => 0,
        ]);

        $preview = $service->previewRedeem((int) $user->id, 1000.0);

        $this->assertTrue($preview['is_enabled']);
        $this->assertSame(300, $preview['max_redeem_points']);
        $this->assertSame(300, $preview['applied_points']);
        $this->assertSame(700.0, $preview['cash_amount']);
    }

    public function test_duplicate_callback_idempotency_for_accrual(): void
    {
        $this->createSettings(accrualPercent: 10, maxRedeemPercent: 50);
        $user = User::factory()->create();
        $service = app(BonusService::class);

        $first = $service->applyAccrualForOrder(
            (int) $user->id,
            1000.0,
            'purchase:dup-order:accrual',
            'dup-order'
        );
        $second = $service->applyAccrualForOrder(
            (int) $user->id,
            1000.0,
            'purchase:dup-order:accrual',
            'dup-order'
        );

        $this->assertFalse($first['idempotent']);
        $this->assertTrue($second['idempotent']);
        $this->assertSame($first['ledger']->id, $second['ledger']->id);
        $this->assertSame(1, BonusLedger::query()->where('idempotency_key', 'purchase:dup-order:accrual')->count());
    }

    public function test_refund_is_idempotent_for_single_and_double_attempts(): void
    {
        $this->createSettings(accrualPercent: 20, maxRedeemPercent: 100);
        $user = User::factory()->create();
        $service = app(BonusService::class);
        $orderId = 'refund-order-1';

        $service->applyAccrualForOrder((int) $user->id, 500.0, "purchase:{$orderId}:accrual", $orderId);
        $service->applySpendForOrder((int) $user->id, 100, "purchase:{$orderId}:spend", $orderId);

        $first = $service->handleRefund(
            (int) $user->id,
            $orderId,
            "refund:{$orderId}:return_spend",
            "refund:{$orderId}:reverse_accrual"
        );
        $second = $service->handleRefund(
            (int) $user->id,
            $orderId,
            "refund:{$orderId}:return_spend",
            "refund:{$orderId}:reverse_accrual"
        );

        $this->assertFalse($first['return_spend']['idempotent']);
        $this->assertFalse($first['reverse_accrual']['idempotent']);
        $this->assertTrue($second['return_spend']['idempotent']);
        $this->assertTrue($second['reverse_accrual']['idempotent']);

        $this->assertSame(1, BonusLedger::query()->where('idempotency_key', "refund:{$orderId}:return_spend")->count());
        $this->assertSame(1, BonusLedger::query()->where('idempotency_key', "refund:{$orderId}:reverse_accrual")->count());
    }

    public function test_refund_allows_negative_internal_balance_after_partial_spend(): void
    {
        $this->createSettings(accrualPercent: 10, maxRedeemPercent: 100);
        $user = User::factory()->create();
        $service = app(BonusService::class);
        $orderId = 'order-main';

        $service->applyAccrualForOrder((int) $user->id, 1000.0, "purchase:{$orderId}:accrual", $orderId);
        $service->applySpendForOrder((int) $user->id, 70, 'purchase:other-order:spend', 'other-order');

        $result = $service->handleRefund(
            (int) $user->id,
            $orderId,
            "refund:{$orderId}:return_spend",
            "refund:{$orderId}:reverse_accrual"
        );

        $balance = UserBonusBalance::query()->where('user_id', $user->id)->firstOrFail();

        $this->assertSame(0, $result['available_balance']);
        $this->assertLessThan(0, $result['raw_available_balance']);
        $this->assertLessThan(0, (int) $balance->available_balance);
    }

    public function test_expire_batches_is_idempotent(): void
    {
        $this->createSettings(accrualPercent: 10, maxRedeemPercent: 100);
        $user = User::factory()->create();
        $service = app(BonusService::class);

        $balance = UserBonusBalance::query()->create([
            'user_id' => $user->id,
            'available_balance' => 25,
            'total_credited' => 25,
            'total_debited' => 0,
        ]);

        $batch = BonusBatch::query()->create([
            'user_id' => $user->id,
            'accrual_ledger_id' => null,
            'amount_total' => 25,
            'amount_spent' => 0,
            'amount_remaining' => 25,
            'status' => BonusBatch::STATUS_ACTIVE,
            'expires_at' => Carbon::now()->subMinute(),
            'consumed_at' => null,
        ]);

        $first = $service->expireBatches((int) $user->id, 50);
        $second = $service->expireBatches((int) $user->id, 50);

        $balance->refresh();
        $batch->refresh();

        $this->assertSame(1, $first['expired_batches']);
        $this->assertSame(25, $first['expired_points']);
        $this->assertSame(0, $second['expired_batches']);
        $this->assertSame(0, $second['expired_points']);
        $this->assertSame(BonusBatch::STATUS_EXPIRED, $batch->status);
        $this->assertSame(0, (int) $batch->amount_remaining);
        $this->assertSame(
            1,
            BonusLedger::query()
                ->where('operation_type', BonusLedger::OPERATION_EXPIRE)
                ->where('idempotency_key', "expire:{$batch->id}")
                ->count()
        );
        $this->assertSame(0, (int) $balance->available_balance);
    }

    private function createSettings(
        bool $enabled = true,
        float $accrualPercent = 10,
        float $maxRedeemPercent = 50,
        int $lifetimeDays = 365
    ): BonusProgramSetting {
        return BonusProgramSetting::query()->create([
            'is_enabled' => $enabled,
            'accrual_percent' => $accrualPercent,
            'max_redeem_percent' => $maxRedeemPercent,
            'points_lifetime_days' => $lifetimeDays,
        ]);
    }
}
