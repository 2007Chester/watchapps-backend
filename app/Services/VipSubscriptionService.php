<?php

namespace App\Services;

use App\Models\TinkoffCallback;
use App\Models\User;
use App\Models\VipSubscription;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VipSubscriptionService
{
    public function __construct(
        private TinkoffPaymentService $tinkoff
    ) {}

    /**
     * @return list<array{id:string,price_rub:float,interval:string,label:string,discount_percent:int|null,full_price_rub:float|null}>
     */
    public function availablePlans(): array
    {
        $month = $this->priceRubForPlan(VipSubscription::PLAN_MONTH);
        $year = $this->priceRubForPlan(VipSubscription::PLAN_YEAR);
        $yearFull = round($month * 12, 2);
        $yearDiscount = $yearFull > 0 && $year < $yearFull
            ? (int) round((1 - ($year / $yearFull)) * 100)
            : null;

        return [
            [
                'id' => VipSubscription::PLAN_MONTH,
                'price_rub' => $month,
                'interval' => 'month',
                'label' => 'Месяц',
                'discount_percent' => null,
                'full_price_rub' => null,
            ],
            [
                'id' => VipSubscription::PLAN_YEAR,
                'price_rub' => $year,
                'interval' => 'year',
                'label' => 'Год',
                'discount_percent' => $yearDiscount,
                'full_price_rub' => $yearDiscount !== null ? $yearFull : null,
            ],
        ];
    }

    public function normalizePlan(?string $plan): string
    {
        $plan = strtolower(trim((string) $plan));
        if ($plan === VipSubscription::PLAN_YEAR || $plan === 'yearly' || $plan === 'annual') {
            return VipSubscription::PLAN_YEAR;
        }

        return VipSubscription::PLAN_MONTH;
    }

    public function priceRubForPlan(string $plan): float
    {
        $plan = $this->normalizePlan($plan);
        if ($plan === VipSubscription::PLAN_YEAR) {
            return (float) config('services.vip.price_year_rub', 840);
        }

        return (float) config(
            'services.vip.price_month_rub',
            config('services.vip.price_rub', 100)
        );
    }

    public function amountKopecksForPlan(string $plan): int
    {
        return (int) round($this->priceRubForPlan($plan) * 100);
    }

    /** @deprecated */
    public function priceRub(): float
    {
        return $this->priceRubForPlan(VipSubscription::PLAN_MONTH);
    }

    /** @deprecated */
    public function amountKopecks(): int
    {
        return $this->amountKopecksForPlan(VipSubscription::PLAN_MONTH);
    }

    public function addPeriod(Carbon $from, string $plan): Carbon
    {
        $plan = $this->normalizePlan($plan);
        if ($plan === VipSubscription::PLAN_YEAR) {
            return $from->copy()->addYear();
        }

        return $from->copy()->addMonth();
    }

    public function currentForUser(User $user): ?VipSubscription
    {
        return VipSubscription::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Статус для API / auth/user.
     */
    public function statusPayload(User $user): array
    {
        $sub = $this->currentForUser($user);
        $plans = $this->availablePlans();
        $monthPrice = $this->priceRubForPlan(VipSubscription::PLAN_MONTH);

        return [
            'is_vip' => $user->isVip(),
            'vip_expires_at' => $user->vip_expires_at?->toIso8601String(),
            'vip_status' => $sub?->status,
            'vip_cancel_at_period_end' => (bool) ($sub?->cancel_at_period_end ?? false),
            'vip_plan' => $sub?->plan ?: null,
            'price_rub' => $monthPrice,
            'plans' => $plans,
            'subscription' => $sub?->toApiArray(),
            'support_email' => 'support@watchapps.ru',
        ];
    }

    /**
     * Создать родительский платёж (Init Recurrent=Y).
     *
     * @return array{success:bool,message?:string,payment_url?:string|null,order_id?:string,code?:int}
     */
    public function startSubscribe(User $user, string $plan = VipSubscription::PLAN_MONTH): array
    {
        $plan = $this->normalizePlan($plan);

        $existing = $this->currentForUser($user);
        if ($existing
            && $existing->status === VipSubscription::STATUS_ACTIVE
            && $existing->current_period_end
            && $existing->current_period_end->isFuture()
            && ! $existing->cancel_at_period_end
        ) {
            return [
                'success' => false,
                'message' => 'VIP-подписка уже активна',
                'code' => 422,
            ];
        }

        $amount = $this->amountKopecksForPlan($plan);
        // OrderId уникален в пределах терминала; time() недостаточно при двойном тапе.
        $orderId = sprintf('vip-user-%d-%s', $user->id, bin2hex(random_bytes(8)));
        $customerKey = 'user-'.$user->id;
        $priceRub = $this->priceRubForPlan($plan);
        $priceLabel = rtrim(rtrim(number_format($priceRub, 2, '.', ''), '0'), '.');

        if ($plan === VipSubscription::PLAN_YEAR) {
            $month = $this->priceRubForPlan(VipSubscription::PLAN_MONTH);
            $yearFull = round($month * 12, 2);
            $discountPct = $yearFull > 0 && $priceRub < $yearFull
                ? (int) round((1 - ($priceRub / $yearFull)) * 100)
                : null;
            $description = $discountPct !== null
                ? sprintf('VIP конструктор Watch Apps, %s ₽/год (−%d%%)', $priceLabel, $discountPct)
                : sprintf('VIP конструктор Watch Apps, %s ₽/год', $priceLabel);
            $receiptName = 'VIP подписка конструктора, 1 год';
        } else {
            $description = sprintf('VIP конструктор Watch Apps, %s ₽/мес', $priceLabel);
            $receiptName = 'VIP подписка конструктора, 1 месяц';
        }

        $init = $this->tinkoff->initPayment([
            'amount_kopecks' => $amount,
            'order_id' => $orderId,
            'description' => $description,
            'email' => $user->email,
            'success_url' => 'https://watchapps.ru/payments/vip/success?order_id='.urlencode($orderId).'&status=success',
            'fail_url' => 'https://watchapps.ru/payments/vip/fail?order_id='.urlencode($orderId).'&status=fail',
            'recurrent' => true,
            'customer_key' => $customerKey,
            // Родительский платёж подписки: CIT CC (сохранение карты).
            'operation_initiator_type' => '1',
            'receipt_item_name' => $receiptName,
        ]);

        if (! $init['success']) {
            return [
                'success' => false,
                'message' => $init['message'] ?? 'Не удалось создать платёж',
                'details' => $init['details'] ?? null,
                'error_code' => $init['error_code'] ?? null,
                'code' => $init['code'] ?? 422,
            ];
        }

        $sub = $existing && in_array($existing->status, [
            VipSubscription::STATUS_PENDING,
            VipSubscription::STATUS_EXPIRED,
            VipSubscription::STATUS_PAST_DUE,
            VipSubscription::STATUS_CANCELLED,
        ], true) ? $existing : new VipSubscription(['user_id' => $user->id]);

        $sub->fill([
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_PENDING,
            'provider' => 'tinkoff',
            'plan' => $plan,
            'customer_key' => $customerKey,
            'parent_order_id' => $orderId,
            'parent_payment_id' => $init['payment_id'] ?? null,
            'amount_kopecks' => $amount,
            'currency' => 'RUB',
            'cancel_at_period_end' => false,
            'cancelled_at' => null,
            'rebill_id' => $sub->rebill_id,
        ]);
        $sub->save();

        if (! empty($init['payment_id'])) {
            TinkoffCallback::create([
                'order_id' => $orderId,
                'payment_id' => $init['payment_id'],
                'status' => 'INIT',
                'success' => true,
                'token' => null,
                'token_valid' => true,
                'amount' => $amount,
                'payload' => [
                    'tinkoff' => $init['data'] ?? null,
                    'vip' => true,
                    'plan' => $plan,
                    'user_id' => $user->id,
                    'subscription_id' => $sub->id,
                ],
                'headers' => [],
                'ip' => request()?->ip(),
            ]);
        }

        return [
            'success' => true,
            'payment_url' => $init['payment_url'] ?? null,
            'order_id' => $orderId,
            'plan' => $plan,
        ];
    }

    /**
     * Активация/продление по callback Тинькофф (order_id начинается с vip-).
     */
    public function handlePaymentSuccess(string $orderId, ?string $paymentId, ?string $rebillId, ?int $amountKopecks = null): void
    {
        $notify = null;

        DB::transaction(function () use ($orderId, $paymentId, $rebillId, $amountKopecks, &$notify) {
            if (str_starts_with($orderId, 'vip-user-')) {
                $notify = $this->activateParentPayment($orderId, $paymentId, $rebillId, $amountKopecks);
            } elseif (str_starts_with($orderId, 'vip-charge-')) {
                $notify = $this->activateChargePayment($orderId, $paymentId, $amountKopecks);
            }
        });

        if ($notify) {
            $this->notifyTelegramVipPurchase(
                $notify['subscription'],
                $notify['order_id'],
                $notify['is_renewal']
            );
            $this->notifyMaxVipPurchase(
                $notify['subscription'],
                $notify['order_id'],
                $notify['is_renewal']
            );
        }
    }

    private function notifyTelegramVipPurchase(VipSubscription $sub, string $orderId, bool $isRenewal): void
    {
        try {
            app(TelegramBotService::class)->notifyVipPurchase($sub, $orderId, $isRenewal);
        } catch (\Throwable $e) {
            Log::warning('VIP Telegram notify failed', [
                'subscription_id' => $sub->id,
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function notifyMaxVipPurchase(VipSubscription $sub, string $orderId, bool $isRenewal): void
    {
        try {
            (new MaxBotService('', 'sales'))->notifyVipPurchase($sub, $orderId, $isRenewal);
        } catch (\Throwable $e) {
            Log::warning('VIP MAX notify failed', [
                'subscription_id' => $sub->id,
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{subscription:VipSubscription,order_id:string,is_renewal:bool}|null
     */
    private function activateParentPayment(string $orderId, ?string $paymentId, ?string $rebillId, ?int $amountKopecks): ?array
    {
        $sub = VipSubscription::query()
            ->where('parent_order_id', $orderId)
            ->lockForUpdate()
            ->first();

        if (! $sub) {
            if (! preg_match('/^vip-user-(\d+)-/', $orderId, $m)) {
                Log::warning('VIP activate: subscription not found', ['order_id' => $orderId]);

                return null;
            }
            $sub = VipSubscription::query()
                ->where('user_id', (int) $m[1])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            if (! $sub) {
                Log::warning('VIP activate: no subscription for user', ['order_id' => $orderId]);

                return null;
            }
        }

        if ($sub->status === VipSubscription::STATUS_ACTIVE
            && $sub->parent_order_id === $orderId
            && $sub->current_period_end
            && $sub->current_period_end->isFuture()
            && $sub->rebill_id
        ) {
            return null;
        }

        $plan = $this->normalizePlan($sub->plan ?: VipSubscription::PLAN_MONTH);
        $now = now();
        $periodEnd = $this->addPeriod($now, $plan);

        $sub->fill([
            'status' => VipSubscription::STATUS_ACTIVE,
            'plan' => $plan,
            'parent_order_id' => $orderId,
            'parent_payment_id' => $paymentId ?: $sub->parent_payment_id,
            'rebill_id' => $rebillId ?: $sub->rebill_id,
            'amount_kopecks' => $amountKopecks ?: $sub->amount_kopecks ?: $this->amountKopecksForPlan($plan),
            'current_period_start' => $now,
            'current_period_end' => $periodEnd,
            'cancel_at_period_end' => false,
            'cancelled_at' => null,
            'last_charge_at' => $now,
            'last_charge_order_id' => $orderId,
        ]);
        $sub->save();

        $user = User::query()->lockForUpdate()->find($sub->user_id);
        if ($user) {
            $user->forceFill([
                'is_vip' => true,
                'vip_expires_at' => $periodEnd,
            ])->save();
        }

        return [
            'subscription' => $sub->fresh(['user']),
            'order_id' => $orderId,
            'is_renewal' => false,
        ];
    }

    /**
     * @return array{subscription:VipSubscription,order_id:string,is_renewal:bool}|null
     */
    private function activateChargePayment(string $orderId, ?string $paymentId, ?int $amountKopecks): ?array
    {
        $sub = VipSubscription::query()
            ->where('last_charge_order_id', $orderId)
            ->lockForUpdate()
            ->first();

        if (! $sub && preg_match('/^vip-charge-(\d+)-/', $orderId, $m)) {
            $sub = VipSubscription::query()
                ->where('id', (int) $m[1])
                ->lockForUpdate()
                ->first();
        }

        if (! $sub) {
            Log::warning('VIP charge activate: subscription not found', ['order_id' => $orderId]);

            return null;
        }

        if ($sub->cancel_at_period_end) {
            return null;
        }

        $plan = $this->normalizePlan($sub->plan ?: VipSubscription::PLAN_MONTH);

        if ($sub->current_period_end && $sub->current_period_end->lte(now())) {
            $periodStart = now();
            $periodEnd = $this->addPeriod(now(), $plan);
        } else {
            $periodStart = $sub->current_period_end ?: now();
            $periodEnd = $this->addPeriod($periodStart, $plan);
        }

        $sub->fill([
            'status' => VipSubscription::STATUS_ACTIVE,
            'plan' => $plan,
            'current_period_start' => $periodStart,
            'current_period_end' => $periodEnd,
            'last_charge_at' => now(),
            'last_charge_order_id' => $orderId,
            'parent_payment_id' => $paymentId ?: $sub->parent_payment_id,
            'amount_kopecks' => $amountKopecks ?: $sub->amount_kopecks ?: $this->amountKopecksForPlan($plan),
        ]);
        $sub->save();

        $user = User::query()->lockForUpdate()->find($sub->user_id);
        if ($user) {
            $user->forceFill([
                'is_vip' => true,
                'vip_expires_at' => $periodEnd,
            ])->save();
        }

        return [
            'subscription' => $sub->fresh(['user']),
            'order_id' => $orderId,
            'is_renewal' => true,
        ];
    }

    public function cancelAtPeriodEnd(User $user): array
    {
        $sub = $this->currentForUser($user);
        if (! $sub || $sub->status !== VipSubscription::STATUS_ACTIVE) {
            return [
                'success' => false,
                'message' => 'Нет активной VIP-подписки',
                'code' => 422,
            ];
        }

        if ($sub->cancel_at_period_end) {
            return [
                'success' => true,
                'message' => 'Автопродление уже отменено',
                'subscription' => $sub->fresh()->toApiArray(),
            ];
        }

        $sub->forceFill([
            'cancel_at_period_end' => true,
            'cancelled_at' => now(),
        ])->save();

        return [
            'success' => true,
            'message' => 'Автопродление отменено. VIP действует до конца оплаченного периода.',
            'subscription' => $sub->fresh()->toApiArray(),
        ];
    }

    public function resume(User $user): array
    {
        $sub = $this->currentForUser($user);
        if (! $sub || $sub->status !== VipSubscription::STATUS_ACTIVE) {
            return [
                'success' => false,
                'message' => 'Нет активной VIP-подписки',
                'code' => 422,
            ];
        }

        if (! $sub->cancel_at_period_end) {
            return [
                'success' => true,
                'message' => 'Автопродление уже включено',
                'subscription' => $sub->toApiArray(),
            ];
        }

        if (! $sub->rebill_id) {
            return [
                'success' => false,
                'message' => 'Невозможно возобновить: нет сохранённого способа оплаты',
                'code' => 422,
            ];
        }

        $sub->forceFill([
            'cancel_at_period_end' => false,
            'cancelled_at' => null,
        ])->save();

        return [
            'success' => true,
            'message' => 'Автопродление возобновлено',
            'subscription' => $sub->fresh()->toApiArray(),
        ];
    }

    /**
     * @return array{charged:int,expired:int,failed:int,skipped:int}
     */
    public function processDueCharges(): array
    {
        $stats = ['charged' => 0, 'expired' => 0, 'failed' => 0, 'skipped' => 0];

        VipSubscription::query()
            ->where('status', VipSubscription::STATUS_ACTIVE)
            ->where('cancel_at_period_end', true)
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '<=', now())
            ->orderBy('id')
            ->chunkById(50, function ($subs) use (&$stats) {
                foreach ($subs as $sub) {
                    $this->expireSubscription($sub);
                    $stats['expired']++;
                }
            });

        VipSubscription::query()
            ->where('status', VipSubscription::STATUS_ACTIVE)
            ->where('cancel_at_period_end', false)
            ->whereNotNull('rebill_id')
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '<=', now())
            ->orderBy('id')
            ->chunkById(50, function ($subs) use (&$stats) {
                foreach ($subs as $sub) {
                    $result = $this->chargeSubscription($sub);
                    if ($result === 'charged') {
                        $stats['charged']++;
                    } elseif ($result === 'failed') {
                        $stats['failed']++;
                    } else {
                        $stats['skipped']++;
                    }
                }
            });

        return $stats;
    }

    private function expireSubscription(VipSubscription $sub): void
    {
        DB::transaction(function () use ($sub) {
            $locked = VipSubscription::query()->lockForUpdate()->find($sub->id);
            if (! $locked) {
                return;
            }
            $locked->forceFill([
                'status' => VipSubscription::STATUS_EXPIRED,
            ])->save();

            $user = User::query()->lockForUpdate()->find($locked->user_id);
            if ($user) {
                $user->forceFill([
                    'is_vip' => false,
                    'vip_expires_at' => $locked->current_period_end,
                ])->save();
            }
        });
    }

    /**
     * @return 'charged'|'failed'|'skipped'
     */
    private function chargeSubscription(VipSubscription $sub): string
    {
        if (! $sub->rebill_id) {
            return 'skipped';
        }

        $plan = $this->normalizePlan($sub->plan ?: VipSubscription::PLAN_MONTH);
        $amount = $sub->amount_kopecks ?: $this->amountKopecksForPlan($plan);
        $orderId = sprintf('vip-charge-%d-%s', $sub->id, bin2hex(random_bytes(6)));
        $priceRub = round($amount / 100, 2);
        $intervalLabel = $plan === VipSubscription::PLAN_YEAR ? 'год' : 'мес';
        $description = sprintf('VIP конструктор Watch Apps, продление %s ₽/%s', $priceRub, $intervalLabel);
        $email = User::query()->whereKey($sub->user_id)->value('email');

        $init = $this->tinkoff->initPayment([
            'amount_kopecks' => $amount,
            'order_id' => $orderId,
            'description' => $description,
            'email' => $email,
            'success_url' => 'https://watchapps.ru/payments/vip/success?order_id='.urlencode($orderId).'&status=success',
            'fail_url' => 'https://watchapps.ru/payments/vip/fail?order_id='.urlencode($orderId).'&status=fail',
            'recurrent' => false,
            // Автопродление: MIT COF Recurring.
            'operation_initiator_type' => 'R',
            'receipt_item_name' => $plan === VipSubscription::PLAN_YEAR
                ? 'VIP подписка конструктора, продление на год'
                : 'VIP подписка конструктора, продление на месяц',
        ]);

        if (! $init['success'] || empty($init['payment_id'])) {
            Log::warning('VIP charge Init failed', [
                'subscription_id' => $sub->id,
                'message' => $init['message'] ?? null,
            ]);
            $this->markPastDue($sub);

            return 'failed';
        }

        $sub->forceFill([
            'last_charge_order_id' => $orderId,
        ])->save();

        TinkoffCallback::create([
            'order_id' => $orderId,
            'payment_id' => $init['payment_id'],
            'status' => 'INIT',
            'success' => true,
            'token_valid' => true,
            'amount' => $amount,
            'payload' => [
                'tinkoff' => $init['data'] ?? null,
                'vip_charge' => true,
                'plan' => $plan,
                'subscription_id' => $sub->id,
            ],
            'headers' => [],
            'ip' => null,
        ]);

        $charge = $this->tinkoff->charge((string) $init['payment_id'], (string) $sub->rebill_id);
        if (! $charge['success']) {
            Log::warning('VIP Charge failed', [
                'subscription_id' => $sub->id,
                'order_id' => $orderId,
                'message' => $charge['message'] ?? null,
            ]);
            $this->markPastDue($sub);

            return 'failed';
        }

        $status = strtoupper((string) ($charge['status'] ?? ''));
        if (in_array($status, ['CONFIRMED', 'AUTHORIZED', 'AUTHORIZED_AND_CONFIRM', ''], true) || $charge['success']) {
            $notify = $this->activateChargePayment($orderId, (string) $init['payment_id'], $amount);
            if ($notify) {
                $this->notifyTelegramVipPurchase(
                    $notify['subscription'],
                    $notify['order_id'],
                    $notify['is_renewal']
                );
                $this->notifyMaxVipPurchase(
                    $notify['subscription'],
                    $notify['order_id'],
                    $notify['is_renewal']
                );
            }

            return 'charged';
        }

        return 'skipped';
    }

    private function markPastDue(VipSubscription $sub): void
    {
        DB::transaction(function () use ($sub) {
            $locked = VipSubscription::query()->lockForUpdate()->find($sub->id);
            if (! $locked) {
                return;
            }
            $locked->forceFill([
                'status' => VipSubscription::STATUS_PAST_DUE,
            ])->save();

            $user = User::query()->lockForUpdate()->find($locked->user_id);
            if ($user) {
                $user->forceFill([
                    'is_vip' => false,
                ])->save();
            }
        });
    }

    /**
     * OrderId для возврата: последнее списание или родительский платёж.
     */
    public function refundableOrderId(VipSubscription $sub): ?string
    {
        $last = trim((string) ($sub->last_charge_order_id ?? ''));
        if ($last !== '') {
            return $last;
        }
        $parent = trim((string) ($sub->parent_order_id ?? ''));

        return $parent !== '' ? $parent : null;
    }

    /**
     * Немедленное отключение VIP с момента возврата: стоп rebill, is_vip=false, vip_expires_at=now().
     *
     * @param  array<string, mixed>  $audit
     */
    public function revokeImmediately(VipSubscription $sub, array $audit = []): void
    {
        DB::transaction(function () use ($sub, $audit) {
            $locked = VipSubscription::query()->lockForUpdate()->find($sub->id);
            if (! $locked) {
                return;
            }

            $now = now();
            $payload = [
                'status' => VipSubscription::STATUS_CANCELLED,
                'rebill_id' => null,
                'cancel_at_period_end' => true,
                'cancelled_at' => $locked->cancelled_at ?? $now,
                'current_period_end' => $now,
            ];
            if (! empty($audit['refunded_at']) || isset($audit['refund_reason']) || isset($audit['refunded_order_id'])) {
                $payload['refunded_at'] = $audit['refunded_at'] ?? $now;
                if (array_key_exists('refund_reason', $audit)) {
                    $payload['refund_reason'] = $audit['refund_reason'];
                }
                if (array_key_exists('refunded_order_id', $audit)) {
                    $payload['refunded_order_id'] = $audit['refunded_order_id'];
                }
                if (array_key_exists('refunded_by_user_id', $audit)) {
                    $payload['refunded_by_user_id'] = $audit['refunded_by_user_id'];
                }
                if (array_key_exists('refunded_by_ip', $audit)) {
                    $payload['refunded_by_ip'] = $audit['refunded_by_ip'];
                }
                if (array_key_exists('refunded_by_user_agent', $audit)) {
                    $payload['refunded_by_user_agent'] = $audit['refunded_by_user_agent'];
                }
            }

            $locked->forceFill($payload)->save();

            $user = User::query()->lockForUpdate()->find($locked->user_id);
            if ($user) {
                $user->forceFill([
                    'is_vip' => false,
                    'vip_expires_at' => $now,
                ])->save();
            }
        });
    }

    /**
     * Callback T‑Bank: возврат по vip-* order — сразу гасим подписку.
     */
    public function handlePaymentRefund(string $orderId, ?string $reason = null): void
    {
        $orderId = trim($orderId);
        if ($orderId === '' || ! str_starts_with($orderId, 'vip-')) {
            return;
        }

        $sub = null;
        if (preg_match('/^vip-charge-(\d+)-/', $orderId, $m)) {
            $sub = VipSubscription::query()->find((int) $m[1]);
        } elseif (preg_match('/^vip-user-(\d+)-/', $orderId, $m)) {
            $sub = VipSubscription::query()
                ->where('user_id', (int) $m[1])
                ->where(function ($q) use ($orderId) {
                    $q->where('parent_order_id', $orderId)
                        ->orWhere('last_charge_order_id', $orderId);
                })
                ->orderByDesc('id')
                ->first();
            if (! $sub) {
                $sub = VipSubscription::query()
                    ->where(function ($q) use ($orderId) {
                        $q->where('parent_order_id', $orderId)
                            ->orWhere('last_charge_order_id', $orderId);
                    })
                    ->orderByDesc('id')
                    ->first();
            }
        } else {
            $sub = VipSubscription::query()
                ->where(function ($q) use ($orderId) {
                    $q->where('parent_order_id', $orderId)
                        ->orWhere('last_charge_order_id', $orderId);
                })
                ->orderByDesc('id')
                ->first();
        }

        if (! $sub) {
            Log::warning('VIP refund: subscription not found', ['order_id' => $orderId]);

            return;
        }

        if ($sub->refunded_at) {
            // Уже обработан админкой — только убедимся, что VIP снят.
            if ($sub->user && $sub->user->is_vip) {
                $this->revokeImmediately($sub, [
                    'refunded_at' => $sub->refunded_at,
                    'refund_reason' => $sub->refund_reason,
                    'refunded_order_id' => $sub->refunded_order_id ?: $orderId,
                ]);
            }

            return;
        }

        $this->revokeImmediately($sub, [
            'refunded_at' => now(),
            'refund_reason' => $reason ?: 'tinkoff_callback_refund',
            'refunded_order_id' => $orderId,
        ]);
    }

    /**
     * Админский возврат: T‑Bank Refund + немедленное отключение VIP.
     *
     * @return array{success:bool,message?:string,code?:int,details?:mixed,error_code?:mixed,data?:mixed,subscription?:VipSubscription}
     */
    public function adminRefund(
        VipSubscription $sub,
        User $actor,
        string $reason,
        ?string $ip = null,
        ?string $userAgent = null
    ): array {
        if ($sub->refunded_at) {
            return ['success' => false, 'message' => 'Возврат уже выполнен', 'code' => 422];
        }

        $orderId = $this->refundableOrderId($sub);
        if ($orderId === null) {
            return [
                'success' => false,
                'message' => 'Не удалось определить order_id для возврата VIP',
                'code' => 422,
            ];
        }

        $amount = (int) ($sub->amount_kopecks ?: 0);
        if ($amount <= 0) {
            return [
                'success' => false,
                'message' => 'Возврат доступен только для оплаченных подписок',
                'code' => 422,
            ];
        }

        Log::warning('Admin VIP refund requested', [
            'subscription_id' => $sub->id,
            'order_id' => $orderId,
            'admin_id' => $actor->id,
            'admin_email' => $actor->email,
            'ip' => $ip,
            'amount' => $amount,
            'reason' => $reason,
        ]);

        $result = $this->tinkoff->refund($orderId, $amount);
        if (! ($result['success'] ?? false)) {
            return [
                'success' => false,
                'message' => $result['message'] ?? 'Не удалось выполнить возврат',
                'code' => $result['code'] ?? 422,
                'details' => $result['details'] ?? null,
                'error_code' => $result['error_code'] ?? null,
            ];
        }

        $this->revokeImmediately($sub, [
            'refunded_at' => now(),
            'refund_reason' => $reason,
            'refunded_order_id' => $orderId,
            'refunded_by_user_id' => $actor->id,
            'refunded_by_ip' => $ip,
            'refunded_by_user_agent' => $userAgent,
        ]);

        $sub->refresh();

        return [
            'success' => true,
            'message' => 'Возврат выполнен, VIP отключён',
            'data' => $result['data'] ?? null,
            'subscription' => $sub,
        ];
    }
}
