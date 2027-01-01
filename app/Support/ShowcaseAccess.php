<?php

namespace App\Support;

use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceSale;

/**
 * Право публиковать обзор: активная покупка или свой циферблат (разработчик).
 */
class ShowcaseAccess
{
    public static function canPublish(?User $user, int $watchfaceId): bool
    {
        if ($user === null) {
            return false;
        }

        if (WatchfaceSale::active()
            ->where('watchface_id', $watchfaceId)
            ->where('user_id', $user->id)
            ->exists()) {
            return true;
        }

        return Watchface::query()
            ->where('id', $watchfaceId)
            ->where('developer_id', $user->id)
            ->exists();
    }
}
