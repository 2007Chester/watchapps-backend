<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BonusBatch extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SPENT = 'spent';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_SPENT,
        self::STATUS_EXPIRED,
    ];

    protected $table = 'bonus_batches';

    protected $fillable = [
        'user_id',
        'accrual_ledger_id',
        'amount_total',
        'amount_spent',
        'amount_remaining',
        'status',
        'expires_at',
        'consumed_at',
    ];

    protected $casts = [
        'amount_total' => 'integer',
        'amount_spent' => 'integer',
        'amount_remaining' => 'integer',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function accrualLedger()
    {
        return $this->belongsTo(BonusLedger::class, 'accrual_ledger_id');
    }

    public function spends()
    {
        return $this->hasMany(BonusBatchSpend::class, 'batch_id');
    }
}
