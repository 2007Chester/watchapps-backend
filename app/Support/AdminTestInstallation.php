<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Телефон опрашивает статус, а часы могут ответить уже после выключения режима.
 * Отдельный префикс не даёт позднему ответу создать обычную установку даже после истечения кеша.
 */
final class AdminTestInstallation
{
    private const PREFIX = 'admin-test-';

    public static function matches(string $id): bool
    {
        return str_starts_with($id, self::PREFIX);
    }

    public static function start(User $user, string $uuid): string
    {
        $id = self::PREFIX.$uuid;
        self::save($user, $id, 'requested', null);

        return $id;
    }

    public static function status(User $user, string $id): ?array
    {
        return Cache::get(self::key($user, $id));
    }

    public static function update(User $user, string $id, string $status, ?string $error): array
    {
        abort_if(self::status($user, $id) === null, 404);

        return self::save($user, $id, $status, $error);
    }

    private static function save(User $user, string $id, string $status, ?string $error): array
    {
        $data = [
            'install_id' => $id,
            'status' => $status,
            'error' => $error,
            'updated_at' => now()->toISOString(),
        ];
        Cache::put(self::key($user, $id), $data, now()->addHour());

        return $data;
    }

    private static function key(User $user, string $id): string
    {
        return 'admin-install:'.$user->id.':'.$id;
    }
}
