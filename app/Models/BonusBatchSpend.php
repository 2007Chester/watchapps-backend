<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BonusBatchSpend extends Model
{
    protected $table = 'bonus_batch_spends';

    protected $fillable = [
        'batch_id',
        'spend_ledger_id',
        'amount',
    ];

    protected $casts = [
        'amount' => 'integer',
    ];

    public function batch()
    {
        return $this->belongsTo(BonusBatch::class, 'batch_id');
    }

    public function spendLedger()
    {
        return $this->belongsTo(BonusLedger::class, 'spend_ledger_id');
    }
}
