<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BonusProgramSetting extends Model
{
    public const DEFAULT_POINTS_LIFETIME_DAYS = 365;

    public const MIN_PERCENT = 0.00;

    public const MAX_PERCENT = 100.00;

    protected $table = 'bonus_program_settings';

    protected $fillable = [
        'is_enabled',
        'accrual_percent',
        'max_redeem_percent',
        'points_lifetime_days',
        'registration_bonus_points',
        'updated_by_user_id',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'accrual_percent' => 'decimal:2',
        'max_redeem_percent' => 'decimal:2',
        'points_lifetime_days' => 'integer',
        'registration_bonus_points' => 'integer',
    ];

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    public function history()
    {
        return $this->hasMany(BonusProgramSettingsHistory::class, 'bonus_program_settings_id');
    }
}
