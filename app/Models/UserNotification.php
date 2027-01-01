<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserNotification extends Model
{
    /** Непрочитанные (и любые) хранятся не дольше этого срока с момента создания. */
    public const RETENTION_UNREAD_DAYS = 30;

    /** Прочитанные удаляются через столько дней после read_at. */
    public const RETENTION_READ_DAYS = 7;

    /** Максимум уведомлений на пользователя (лишние — самые старые). */
    public const MAX_PER_USER = 100;

    /** @deprecated используйте RETENTION_UNREAD_DAYS */
    public const RETENTION_DAYS = self::RETENTION_UNREAD_DAYS;

    protected $fillable = [
        'user_id',
        'type',
        'title',
        'body',
        'image_url',
        'data',
        'read_at',
    ];

    protected $casts = [
        'data' => 'array',
        'read_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isRead(): bool
    {
        return $this->read_at !== null;
    }
}
