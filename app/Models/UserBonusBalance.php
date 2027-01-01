<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserBonusBalance extends Model
{
    protected $table = 'user_bonus_balance';

    protected $fillable = [
        'user_id',
        'available_balance',
        'total_credited',
        'total_debited',
    ];

    protected $casts = [
        'available_balance' => 'integer',
        'total_credited' => 'integer',
        'total_debited' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
