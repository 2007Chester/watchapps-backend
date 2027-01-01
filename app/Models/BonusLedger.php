<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BonusLedger extends Model
{
    public const OPERATION_ACCRUAL = 'accrual';

    public const OPERATION_SPEND = 'spend';

    public const OPERATION_REFUND_RETURN_SPEND = 'refund_return_spend';

    public const OPERATION_REFUND_REVERSE_ACCRUAL = 'refund_reverse_accrual';

    public const OPERATION_EXPIRE = 'expire';

    public const OPERATION_MANUAL_ADJUSTMENT = 'manual_adjustment';

    public const DIRECTION_CREDIT = 'credit';

    public const DIRECTION_DEBIT = 'debit';

    public const OPERATION_TYPES = [
        self::OPERATION_ACCRUAL,
        self::OPERATION_SPEND,
        self::OPERATION_REFUND_RETURN_SPEND,
        self::OPERATION_REFUND_REVERSE_ACCRUAL,
        self::OPERATION_EXPIRE,
        self::OPERATION_MANUAL_ADJUSTMENT,
    ];

    public const DIRECTIONS = [
        self::DIRECTION_CREDIT,
        self::DIRECTION_DEBIT,
    ];

    protected $table = 'bonus_ledger';

    protected $fillable = [
        'user_id',
        'operation_type',
        'direction',
        'amount',
        'balance_before',
        'balance_after',
        'idempotency_key',
        'order_id',
        'meta',
    ];

    protected $casts = [
        'amount' => 'integer',
        'balance_before' => 'integer',
        'balance_after' => 'integer',
        'meta' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function spendAllocations()
    {
        return $this->hasMany(BonusBatchSpend::class, 'spend_ledger_id');
    }
}
