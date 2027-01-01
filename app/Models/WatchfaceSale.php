<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class WatchfaceSale extends Model
{
    protected $fillable = [
        'watchface_id',
        'user_id',
        'developer_id',
        'price',
        'currency',
        'order_id',
        'bonus_spent_points',
        'developer_revenue',
        'platform_revenue',
        'platform_fee_percent',
        'confirmed_at',
        'restored_at',
        'developer_notified_at',
        'developer_max_notified_at',
        'refunded_at',
        'refund_reason',
        'refunded_by_user_id',
        'refunded_by_ip',
        'refunded_by_user_agent',
        'is_admin_grant',
    ];

    protected $casts = [
        'price' => 'float',
        'bonus_spent_points' => 'integer',
        'developer_revenue' => 'float',
        'platform_revenue' => 'float',
        'platform_fee_percent' => 'float',
        'confirmed_at' => 'datetime',
        'restored_at' => 'datetime',
        'developer_notified_at' => 'datetime',
        'developer_max_notified_at' => 'datetime',
        'refunded_at' => 'datetime',
        'is_admin_grant' => 'boolean',
    ];

    public function scopeActive($query)
    {
        return $query->whereNull('refunded_at');
    }

    public function scopeWithoutAdminGrants($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('is_admin_grant')->orWhere('is_admin_grant', false);
        });
    }

    public static function calculateRevenueParts(float $price): array
    {
        $fee = (float) config('watchapps.platform_fee', 0.30);
        $fee = max(0.0, min(1.0, $fee));
        $developerRevenue = round($price * (1 - $fee), 2);
        $platformRevenue = round($price - $developerRevenue, 2);

        return [$developerRevenue, $platformRevenue, $fee];
    }

    public function watchface()
    {
        return $this->belongsTo(Watchface::class);
    }

    public function developer()
    {
        return $this->belongsTo(User::class, 'developer_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function refundedBy()
    {
        return $this->belongsTo(User::class, 'refunded_by_user_id');
    }

    /**
     * Время оплаты: timestamp из order_id (wf-{id}-user-{id}-{digits}), иначе confirmed_at/created_at.
     *
     * digits: unix-секунды (10) или с 2026-10-08 — миллисекунды + 3 случайные цифры (обычно 16),
     * чтобы OrderId не конфликтовал при двойном тапе в ту же секунду.
     */
    public function resolvePaymentAt(): Carbon
    {
        if (! empty($this->order_id) && preg_match('/-(\d{10,})$/', $this->order_id, $matches)) {
            $seconds = self::paymentUnixSecondsFromOrderDigits($matches[1]);
            if ($seconds !== null) {
                return Carbon::createFromTimestamp($seconds, config('app.timezone'));
            }
        }

        return $this->confirmed_at ?? $this->created_at ?? now();
    }

    /**
     * Из хвоста OrderId достать unix-секунды. null — если разобрать нельзя.
     */
    public static function paymentUnixSecondsFromOrderDigits(string $digits): ?int
    {
        $len = strlen($digits);
        if ($len < 10 || ! ctype_digit($digits)) {
            return null;
        }

        // Новый формат: {milliseconds}{random 100..999} — 13+3 цифр (до смены разрядности ms).
        if ($len >= 16) {
            $ms = (int) substr($digits, 0, -3);

            return (int) floor($ms / 1000);
        }

        // Миллисекунды без random-суффикса.
        if ($len >= 13) {
            return (int) floor(((int) $digits) / 1000);
        }

        return (int) $digits;
    }

    /**
     * Доход разработчика за календарный месяц на момент этой продажи
     * (нарастающий итог — чтобы при отложенной/повторной отправке «Баланс» рос от сообщения к сообщению).
     */
    public function monthDeveloperBalanceAsOfSale(): float
    {
        if (! $this->developer_id || ! $this->id) {
            return 0.0;
        }

        $paymentAt = $this->resolvePaymentAt();
        $startOfMonth = $paymentAt->copy()->startOfMonth();
        $endOfMonth = $paymentAt->copy()->endOfMonth();

        $fee = (float) config('watchapps.platform_fee', 0.30);
        $fee = max(0.0, min(1.0, $fee));
        $netFactor = 1 - $fee;

        $total = static::active()
            ->withoutAdminGrants()
            ->where('developer_id', $this->developer_id)
            ->whereBetween('created_at', [$startOfMonth, $endOfMonth])
            ->where('id', '<=', $this->id)
            ->selectRaw('COALESCE(SUM(COALESCE(developer_revenue, price * ?)), 0) as total', [$netFactor])
            ->value('total');

        return round((float) $total, 2);
    }

    /**
     * Атомарно «забирает» право отправить уведомление разработчику (один раз на order_id).
     */
    public function claimDeveloperNotification(): bool
    {
        if ($this->developer_notified_at) {
            return false;
        }

        if (! empty($this->order_id)) {
            $alreadyNotified = static::query()
                ->where('order_id', $this->order_id)
                ->whereNotNull('developer_notified_at')
                ->exists();

            if ($alreadyNotified) {
                return false;
            }
        }

        $claimed = (bool) static::query()
            ->whereKey($this->id)
            ->whereNull('developer_notified_at')
            ->update(['developer_notified_at' => now()]);

        if ($claimed) {
            $this->developer_notified_at = now();
        }

        return $claimed;
    }

    /**
     * Сбросить флаг уведомления MAX (если отправка не удалась).
     */
    public function releaseMaxDeveloperNotification(): void
    {
        static::query()
            ->whereKey($this->id)
            ->whereNotNull('developer_max_notified_at')
            ->update(['developer_max_notified_at' => null]);

        $this->developer_max_notified_at = null;
    }

    /**
     * Сбросить флаг уведомления (если отправка в Telegram/MAX не удалась).
     */
    public function releaseDeveloperNotification(): void
    {
        static::query()
            ->whereKey($this->id)
            ->whereNotNull('developer_notified_at')
            ->update(['developer_notified_at' => null]);

        $this->developer_notified_at = null;
    }
}
