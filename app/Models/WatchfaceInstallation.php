<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WatchfaceInstallation extends Model
{
    protected $fillable = [
        'install_id',
        'user_id',
        'watchface_id',
        'watchface_file_id',
        'status',
        'error',
        'device_sdk',
        'wear_os_version',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function watchface()
    {
        return $this->belongsTo(Watchface::class);
    }

    public function watchfaceFile()
    {
        return $this->belongsTo(WatchfaceFile::class);
    }

    /**
     * Исключает установки пользователей с ролью blogger (не учитываются в статистике разработчиков).
     */
    public function scopeExcludingBloggers($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('user_id')
                ->orWhereNotIn('user_id', function ($sub) {
                    $sub->select('user_id')
                        ->from('user_roles')
                        ->where('role', 'blogger');
                });
        });
    }
}
