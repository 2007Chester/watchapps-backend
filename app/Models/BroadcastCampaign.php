<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BroadcastCampaign extends Model
{
    public const TYPE_EDITOR_CHOICE = 'editor_choice';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'type',
        'watchface_id',
        'title',
        'status',
        'created_by_admin_id',
        'image_url',
        'stats',
        'error_message',
        'sent_at',
    ];

    protected $casts = [
        'stats' => 'array',
        'sent_at' => 'datetime',
    ];

    public function watchface(): BelongsTo
    {
        return $this->belongsTo(Watchface::class);
    }

    public function createdByAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_admin_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(BroadcastCampaignEvent::class);
    }

    /**
     * @return array{opened: int, clicked: int, total: int}
     */
    public function interactionCounts(): array
    {
        $opened = $this->events()->where('event', BroadcastCampaignEvent::EVENT_OPENED)->count();
        $clicked = $this->events()->where('event', BroadcastCampaignEvent::EVENT_CLICKED)->count();

        return [
            'opened' => $opened,
            'clicked' => $clicked,
            'total' => $opened + $clicked,
        ];
    }
}
