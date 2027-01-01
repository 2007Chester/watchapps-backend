<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InAppMessage extends Model
{
    public const AUDIENCE_ALL = 'all';

    public const AUDIENCE_AUTH = 'auth';

    public const AUDIENCE_VIP = 'vip';

    /** Только указанный пользователь (тест из админки). */
    public const AUDIENCE_SELF = 'self';

    public const AUDIENCES = [
        self::AUDIENCE_ALL,
        self::AUDIENCE_AUTH,
        self::AUDIENCE_VIP,
        self::AUDIENCE_SELF,
    ];

    protected $fillable = [
        'title',
        'body',
        'image_url',
        'cta_label',
        'cta_url',
        'audience',
        'target_user_id',
        'is_active',
        'active_from',
        'active_until',
        'priority',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'active_from' => 'datetime',
        'active_until' => 'datetime',
        'priority' => 'integer',
        'target_user_id' => 'integer',
    ];

    public function dismissals(): HasMany
    {
        return $this->hasMany(InAppMessageDismissal::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(InAppMessageEvent::class);
    }

    public function scopeCurrentlyActive(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where('is_active', true)
            ->where(function (Builder $q) use ($now) {
                $q->whereNull('active_from')->orWhere('active_from', '<=', $now);
            })
            ->where(function (Builder $q) use ($now) {
                $q->whereNull('active_until')->orWhere('active_until', '>=', $now);
            });
    }

    public function matchesAudience(?User $user): bool
    {
        return match ($this->audience) {
            self::AUDIENCE_ALL => true,
            self::AUDIENCE_AUTH => $user !== null,
            self::AUDIENCE_VIP => $user !== null && $user->isVip(),
            self::AUDIENCE_SELF => $user !== null
                && $this->target_user_id !== null
                && (int) $user->id === (int) $this->target_user_id,
            default => false,
        };
    }

    /**
     * Статистика воронки (уникальные актёры на событие).
     *
     * @return array{sent: int, viewed: int, cta: int, closed: int}
     */
    public function statsCounts(): array
    {
        $rows = $this->events()
            ->selectRaw('event, COUNT(*) as c')
            ->groupBy('event')
            ->pluck('c', 'event');

        return [
            'sent' => (int) ($rows[InAppMessageEvent::EVENT_DELIVERED] ?? 0),
            'viewed' => (int) ($rows[InAppMessageEvent::EVENT_VIEWED] ?? 0),
            'cta' => (int) ($rows[InAppMessageEvent::EVENT_CTA] ?? 0),
            'closed' => (int) ($rows[InAppMessageEvent::EVENT_CLOSED] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'image_url' => $this->image_url,
            'cta_label' => $this->cta_label,
            'cta_url' => $this->cta_url,
            'audience' => $this->audience,
            'priority' => $this->priority,
        ];
    }

    /**
     * @param  array{sent?: int, viewed?: int, cta?: int, closed?: int}|null  $stats
     * @return array<string, mixed>
     */
    public function toAdminArray(?array $stats = null): array
    {
        $stats = $stats ?? $this->statsCounts();

        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'image_url' => $this->image_url,
            'cta_label' => $this->cta_label,
            'cta_url' => $this->cta_url,
            'audience' => $this->audience,
            'target_user_id' => $this->target_user_id,
            'is_active' => $this->is_active,
            'active_from' => optional($this->active_from)?->toIso8601String(),
            'active_until' => optional($this->active_until)?->toIso8601String(),
            'priority' => $this->priority,
            'stats' => [
                'sent' => (int) ($stats['sent'] ?? 0),
                'viewed' => (int) ($stats['viewed'] ?? 0),
                'cta' => (int) ($stats['cta'] ?? 0),
                'closed' => (int) ($stats['closed'] ?? 0),
            ],
            'created_at' => optional($this->created_at)?->toIso8601String(),
            'updated_at' => optional($this->updated_at)?->toIso8601String(),
        ];
    }
}
