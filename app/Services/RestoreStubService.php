<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RestoreStubService
{
    public function ensureUnknownDeveloper(): int
    {
        $email = (string) config('restore.unknown_developer_email', 'restored-developer-unknown@internal.watchapps');
        $existing = User::query()->where('email', $email)->first();
        if ($existing) {
            $this->ensureDeveloperRole($existing->id);

            return (int) $existing->id;
        }

        $configuredId = config('restore.unknown_developer_id');
        if ($configuredId && User::query()->whereKey((int) $configuredId)->exists()) {
            $developerId = (int) $configuredId;
        } else {
            $developerId = (int) (User::query()->max('id') + 1);
        }

        $now = now();
        $name = (string) config('restore.unknown_developer_name', 'Неизвестный разработчик (восстановление)');

        DB::table('users')->insert([
            'id' => $developerId,
            'name' => $name,
            'brand_name' => $name,
            'email' => $email,
            'password' => Hash::make(Str::password(32)),
            'developer_verified_by_admin' => 0,
            'onboarding_completed' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->ensureDeveloperRole($developerId);
        $this->syncAutoIncrement('users', $developerId);

        return $developerId;
    }

    public function resolveStubWatchfaceDeveloperId(int $watchfaceId): ?int
    {
        $override = config("restore.stub_watchface_developers.{$watchfaceId}");
        if ($override === null) {
            $neighborDeveloperId = Watchface::query()
                ->where('id', '<', $watchfaceId)
                ->orderByDesc('id')
                ->value('developer_id');

            return $neighborDeveloperId ? (int) $neighborDeveloperId : null;
        }

        if ($override === 'unknown') {
            return $this->ensureUnknownDeveloper();
        }

        return (int) $override;
    }

    /**
     * @return array{watchface_id: int, old_developer_id: int|null, new_developer_id: int, sales_updated: int}
     */
    public function reassignWatchfaceDeveloper(int $watchfaceId, int $developerId): array
    {
        $watchface = Watchface::query()->findOrFail($watchfaceId);
        $oldDeveloperId = $watchface->developer_id ? (int) $watchface->developer_id : null;

        DB::transaction(function () use ($watchface, $developerId, &$salesUpdated) {
            $watchface->developer_id = $developerId;
            $watchface->save();

            $salesUpdated = WatchfaceSale::query()
                ->where('watchface_id', $watchface->id)
                ->update(['developer_id' => $developerId]);
        });

        return [
            'watchface_id' => $watchfaceId,
            'old_developer_id' => $oldDeveloperId,
            'new_developer_id' => $developerId,
            'sales_updated' => $salesUpdated ?? 0,
        ];
    }

    private function ensureDeveloperRole(int $userId): void
    {
        UserRole::query()->firstOrCreate([
            'user_id' => $userId,
            'role' => 'developer',
        ]);
    }

    private function syncAutoIncrement(string $table, int $insertedId): void
    {
        $next = $insertedId + 1;
        DB::statement("ALTER TABLE `{$table}` AUTO_INCREMENT = {$next}");
    }
}
