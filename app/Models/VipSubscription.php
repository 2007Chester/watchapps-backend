<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VipSubscription extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_PAST_DUE = 'past_due';

    public const PLAN_MONTH = 'month';

    public const PLAN_YEAR = 'year';

    protected $fillable = [
        'user_id',
        'status',
        'provider',
        'plan',
        'customer_key',
        'rebill_id',
        'parent_order_id',
        'parent_payment_id',
        'amount_kopecks',
        'currency',
        'current_period_start',
        'current_period_end',
        'cancel_at_period_end',
        'cancelled_at',
        'last_charge_at',
        'last_charge_order_id',
        'telegram_notified_order_id',
        'max_notified_order_id',
        'refunded_at',
        'refund_reason',
        'refunded_order_id',
        'refunded_by_user_id',
        'refunded_by_ip',
        'refunded_by_user_agent',
    ];

    protected $casts = [
        'amount_kopecks' => 'integer',
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'cancel_at_period_end' => 'boolean',
        'cancelled_at' => 'datetime',
        'last_charge_at' => 'datetime',
        'refunded_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by_user_id');
    }

    public function isYearly(): bool
    {
        return $this->plan === self::PLAN_YEAR;
    }

    /** Будет ли списание в конце текущего периода (активная подписка без отмены автоплатежа). */
    public function willAutoRenew(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ! $this->cancel_at_period_end
            && $this->refunded_at === null
            && ! empty($this->rebill_id);
    }

    /** Короткая подпись для админки: автопродление включено / отменено / не применимо. */
    public function autoRenewalAdminLabel(): string
    {
        if ($this->refunded_at !== null) {
            return 'Возврат — не продлится';
        }

        if ($this->status !== self::STATUS_ACTIVE) {
            return 'Не продлится';
        }

        if ($this->cancel_at_period_end) {
            return 'Автоплатёж отменён';
        }

        if (empty($this->rebill_id)) {
            return 'Нет rebill — не продлится';
        }

        return 'Автопродление включено';
    }

    /**
     * Атомарно «забирает» право отправить Telegram-уведомление (один раз на order_id).
     */
    public function claimTelegramNotification(string $orderId): bool
    {
        $orderId = trim($orderId);
        if ($orderId === '') {
            return false;
        }

        if ($this->telegram_notified_order_id === $orderId) {
            return false;
        }

        $claimed = (bool) static::query()
            ->whereKey($this->id)
            ->where(function ($q) use ($orderId) {
                $q->whereNull('telegram_notified_order_id')
                    ->orWhere('telegram_notified_order_id', '!=', $orderId);
            })
            ->update(['telegram_notified_order_id' => $orderId]);

        if ($claimed) {
            $this->telegram_notified_order_id = $orderId;
        }

        return $claimed;
    }

    /**
     * Атомарно «забирает» право отправить MAX-уведомление (один раз на order_id).
     */
    public function claimMaxNotification(string $orderId): bool
    {
        $orderId = trim($orderId);
        if ($orderId === '') {
            return false;
        }

        if ($this->max_notified_order_id === $orderId) {
            return false;
        }

        $claimed = (bool) static::query()
            ->whereKey($this->id)
            ->where(function ($q) use ($orderId) {
                $q->whereNull('max_notified_order_id')
                    ->orWhere('max_notified_order_id', '!=', $orderId);
            })
            ->update(['max_notified_order_id' => $orderId]);

        if ($claimed) {
            $this->max_notified_order_id = $orderId;
        }

        return $claimed;
    }

    public function toApiArray(): array
    {
        return [
            'status' => $this->status,
            'plan' => $this->plan ?: self::PLAN_MONTH,
            'price_rub' => round($this->amount_kopecks / 100, 2),
            'currency' => $this->currency,
            'current_period_start' => $this->current_period_start?->toIso8601String(),
            'current_period_end' => $this->current_period_end?->toIso8601String(),
            'cancel_at_period_end' => (bool) $this->cancel_at_period_end,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'is_active' => $this->status === self::STATUS_ACTIVE
                && $this->current_period_end
                && $this->current_period_end->isFuture(),
        ];
    }
}
