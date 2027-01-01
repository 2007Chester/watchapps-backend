<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class BroadcastCampaignEvent extends Model
{
    public const EVENT_OPENED = 'opened';

    public const EVENT_CLICKED = 'clicked';

    public const EVENTS = [
        self::EVENT_OPENED,
        self::EVENT_CLICKED,
    ];

    protected $fillable = [
        'broadcast_campaign_id',
        'event',
        'channel',
        'user_id',
        'actor_key',
        'meta',
    ];

    protected $casts = [
        'meta' => 'array',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(BroadcastCampaign::class, 'broadcast_campaign_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Записать событие один раз на актёра (пользователь или client id).
     */
    public static function recordOnce(
        BroadcastCampaign $campaign,
        string $event,
        ?User $user,
        ?string $clientId,
        ?string $channel = null,
        ?array $meta = null
    ): bool {
        if (! in_array($event, self::EVENTS, true)) {
            return false;
        }

        $actorKey = self::resolveActorKey($user, $clientId);
        if ($actorKey === null) {
            return false;
        }

        $created = self::query()->firstOrCreate(
            [
                'broadcast_campaign_id' => $campaign->id,
                'event' => $event,
                'actor_key' => $actorKey,
            ],
            [
                'user_id' => $user?->id,
                'channel' => $channel,
                'meta' => $meta,
            ]
        );

        return $created->wasRecentlyCreated;
    }

    public static function resolveActorKey(?User $user, ?string $clientId): ?string
    {
        if ($user !== null) {
            return 'u:'.$user->id;
        }

        $clientId = trim((string) $clientId);
        if ($clientId !== '' && Str::length($clientId) <= 64) {
            return 'c:'.$clientId;
        }

        return null;
    }

    public static function clientIdFromRequest(Request $request): ?string
    {
        $raw = $request->header('X-Client-Id')
            ?: $request->input('client_id');

        if (! is_string($raw)) {
            return null;
        }

        $raw = trim($raw);
        if ($raw === '' || Str::length($raw) > 64) {
            return null;
        }

        if (! preg_match('/^[A-Za-z0-9._:-]+$/', $raw)) {
            return null;
        }

        return $raw;
    }
}
