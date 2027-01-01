<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class InAppMessageEvent extends Model
{
    public const EVENT_DELIVERED = 'delivered';

    public const EVENT_VIEWED = 'viewed';

    public const EVENT_CTA = 'cta';

    public const EVENT_CLOSED = 'closed';

    public const EVENTS = [
        self::EVENT_DELIVERED,
        self::EVENT_VIEWED,
        self::EVENT_CTA,
        self::EVENT_CLOSED,
    ];

    protected $fillable = [
        'in_app_message_id',
        'event',
        'user_id',
        'actor_key',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(InAppMessage::class, 'in_app_message_id');
    }

    /**
     * Записать событие один раз на актёра (пользователь или client id).
     */
    public static function recordOnce(
        InAppMessage $message,
        string $event,
        ?User $user,
        ?string $clientId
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
                'in_app_message_id' => $message->id,
                'event' => $event,
                'actor_key' => $actorKey,
            ],
            [
                'user_id' => $user?->id,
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
