<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BonusProgramSettingsHistory extends Model
{
    protected $table = 'bonus_program_settings_history';

    protected $fillable = [
        'bonus_program_settings_id',
        'changed_by_user_id',
        'old_values',
        'new_values',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
    ];

    public function settings()
    {
        return $this->belongsTo(BonusProgramSetting::class, 'bonus_program_settings_id');
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}
