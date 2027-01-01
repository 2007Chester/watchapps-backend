<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Какие поля можно массово заполнять.
     */
    protected $fillable = [
        'name',
        'email',
        'country_code',
        'contact_email',
        'telegram_username',
        'telegram_link_token_hash',
        'telegram_link_token_expires_at',
        'max_username',
        'max_link_token_hash',
        'max_link_token_expires_at',
        'tc001_token_hash',
        'tc001_token_created_at',
        'tc001_token_revoked_at',
        'tc001_last_used_at',
        'tc001_last_used_ip',
        'tc001_last_used_user_agent',
        'awtrix_mqtt_username',
        'awtrix_mqtt_password',
        'awtrix_mqtt_prefix',
        'awtrix_mqtt_enabled',
        'awtrix_mqtt_last_pushed_at',
        'awtrix_mqtt_last_error',
        'awtrix_host',
        'awtrix_app_id',
        'awtrix_enabled',
        'awtrix_username',
        'awtrix_password',
        'awtrix_last_pushed_at',
        'awtrix_last_status_code',
        'awtrix_last_error',
        'password',
        'brand_name',
        'portfolio_url',
        'logo_upload_id',
        'onboarding_completed',
        'developer_verified_by_admin',
        'developer_request_status',
        'developer_request_submitted_at',
        'developer_request_rejected_at',
        'developer_request_next_available_at',
        'developer_banned_at',
        'developer_ban_reason',
        'banned_at',
        'ban_reason',
        'payment_details',
        'contract_upload_id',
        'payment_sent_for_approval',
        'payment_approved_by_admin',
        'notification_subscription_method',
        'notify_showcase_engagement',
        'notify_watchface_showcase',
        'registration_bonus_eligible',
        'registration_bonus_awarded_at',
        'is_vip',
        'vip_expires_at',
    ];

    /**
     * Скрытые поля.
     */
    protected $hidden = [
        'password',
        'remember_token',
        'awtrix_password',
        'awtrix_mqtt_password',
    ];

    /**
     * Приведение типов.
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'onboarding_completed' => 'boolean',
        'developer_verified_by_admin' => 'boolean',
        'developer_request_submitted_at' => 'datetime',
        'developer_request_rejected_at' => 'datetime',
        'developer_request_next_available_at' => 'datetime',
        'developer_banned_at' => 'datetime',
        'banned_at' => 'datetime',
        'payment_details' => 'array',
        'payment_sent_for_approval' => 'boolean',
        'payment_approved_by_admin' => 'boolean',
        'notify_showcase_engagement' => 'boolean',
        'notify_watchface_showcase' => 'boolean',
        'telegram_link_token_expires_at' => 'datetime',
        'max_link_token_expires_at' => 'datetime',
        'tc001_token_created_at' => 'datetime',
        'tc001_token_revoked_at' => 'datetime',
        'tc001_last_used_at' => 'datetime',
        'awtrix_mqtt_enabled' => 'boolean',
        'awtrix_mqtt_last_pushed_at' => 'datetime',
        'awtrix_enabled' => 'boolean',
        'awtrix_last_pushed_at' => 'datetime',
        'awtrix_last_status_code' => 'integer',
        'registration_bonus_eligible' => 'boolean',
        'registration_bonus_awarded_at' => 'datetime',
        'is_vip' => 'boolean',
        'vip_expires_at' => 'datetime',
    ];

    /**
     * VIP-доступ: флаг подписки и не истёкший срок (`vip_expires_at`).
     * Роль admin сама по себе VIP не даёт.
     */
    public function isVip(): bool
    {
        if (! (bool) $this->is_vip) {
            return false;
        }
        if ($this->vip_expires_at === null) {
            return true;
        }

        return $this->vip_expires_at->isFuture();
    }

    public function vipSubscription()
    {
        return $this->hasOne(VipSubscription::class)->latestOfMany();
    }

    /**
     * Связь: пользователь → список ролей.
     */
    public function roles()
    {
        return $this->hasMany(UserRole::class);
    }

    public function showcases()
    {
        return $this->hasMany(Showcase::class);
    }

    /**
     * Возвращает массив всех ролей пользователя.
     *
     * Пример:
     * ["user", "developer"]
     */
    public function getRoleNames()
    {
        return $this->roles()->pluck('role')->toArray();
    }

    /**
     * Основная роль пользователя.
     *
     * Логика приоритетов:
     * admin → developer → user
     */
    public function getPrimaryRoleAttribute()
    {
        $roles = $this->getRoleNames();

        if (in_array('admin', $roles)) {
            return 'admin';
        }

        if (in_array('developer', $roles)) {
            return 'developer';
        }

        return 'user';
    }

    /**
     * Связь: пользователь → логотип (upload)
     */
    public function logo()
    {
        return $this->belongsTo(Upload::class, 'logo_upload_id');
    }

    /**
     * Связь: пользователь → договор (upload)
     */
    public function contract()
    {
        return $this->belongsTo(Upload::class, 'contract_upload_id');
    }

    /**
     * Связь: разработчик → циферблаты
     */
    public function watchfaces()
    {
        return $this->hasMany(Watchface::class, 'developer_id');
    }

    public function getAwtrixPasswordAttribute($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function setAwtrixPasswordAttribute($value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['awtrix_password'] = null;

            return;
        }

        $this->attributes['awtrix_password'] = Crypt::encryptString($value);
    }

    public function getAwtrixMqttPasswordAttribute($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function setAwtrixMqttPasswordAttribute($value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['awtrix_mqtt_password'] = null;

            return;
        }

        $this->attributes['awtrix_mqtt_password'] = Crypt::encryptString($value);
    }

    /**
     * Проверка наличия хотя бы одной из указанных ролей
     */
    public function hasAnyRole(array $roles): bool
    {
        $userRoles = $this->getRoleNames();

        return ! empty(array_intersect($roles, $userRoles));
    }

    public function isBlogger(): bool
    {
        return $this->hasAnyRole(['blogger']);
    }
}
