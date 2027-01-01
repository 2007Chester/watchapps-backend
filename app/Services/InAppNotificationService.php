<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * In-app колокольчик.
 *
 * Политика хранения:
 * - непрочитанные: до 30 дней с created_at;
 * - прочитанные: 7 дней после read_at (но не дольше 30 дней с создания);
 * - на пользователя не больше 100 штук (лишние — самые старые).
 *
 * Показ: новые сверху; непрочитанные с бейджем; тап → прочитано + action.
 */
class InAppNotificationService
{
    /**
     * Создать уведомление одному пользователю.
     *
     * @param  array<string, mixed>  $data
     */
    public function notify(
        User|int $user,
        string $type,
        string $title,
        string $body,
        array $data = [],
        ?string $imageUrl = null
    ): ?UserNotification {
        $userId = $user instanceof User ? (int) $user->id : (int) $user;
        if ($userId <= 0) {
            return null;
        }

        try {
            $notification = UserNotification::create([
                'user_id' => $userId,
                'type' => $type,
                'title' => mb_substr(trim($title), 0, 255),
                'body' => trim($body),
                'image_url' => $imageUrl ? mb_substr(trim($imageUrl), 0, 2048) : null,
                'data' => $this->stringifyData($data),
            ]);
            $this->enforceUserCap($userId);

            return $notification;
        } catch (\Throwable $e) {
            Log::error('InAppNotification create failed', [
                'user_id' => $userId,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Массовое создание (пакетно).
     *
     * @param  array<int>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function notifyMany(
        array $userIds,
        string $type,
        string $title,
        string $body,
        array $data = [],
        ?string $imageUrl = null
    ): int {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($ids === []) {
            return 0;
        }

        $now = Carbon::now();
        $payload = [
            'type' => $type,
            'title' => mb_substr(trim($title), 0, 255),
            'body' => trim($body),
            'image_url' => $imageUrl ? mb_substr(trim($imageUrl), 0, 2048) : null,
            'data' => json_encode($this->stringifyData($data), JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $created = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = [];
            foreach ($chunk as $userId) {
                $rows[] = array_merge($payload, ['user_id' => $userId]);
            }
            try {
                UserNotification::query()->insert($rows);
                $created += count($rows);
            } catch (\Throwable $e) {
                Log::error('InAppNotification bulk insert failed', [
                    'count' => count($rows),
                    'type' => $type,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Лимит на пользователя — отдельно, чанками (не блокируем рассылку)
        foreach (array_chunk($ids, 100) as $chunk) {
            foreach ($chunk as $userId) {
                $this->enforceUserCap((int) $userId);
            }
        }

        return $created;
    }

    /**
     * Создать уведомления для владельцев данных push-токенов.
     *
     * @param  array<string>  $tokens
     * @param  array<string, mixed>  $data
     */
    public function notifyByPushTokens(
        array $tokens,
        string $type,
        string $title,
        string $body,
        array $data = [],
        ?string $imageUrl = null
    ): int {
        $tokens = array_values(array_unique(array_filter($tokens)));
        if ($tokens === []) {
            return 0;
        }

        $userIds = UserDevice::query()
            ->whereIn('push_token', $tokens)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $this->notifyMany($userIds, $type, $title, $body, $data, $imageUrl);
    }

    /**
     * Очистка по политике хранения + обрезка сверх лимита.
     */
    public function pruneExpired(): int
    {
        $now = Carbon::now();
        $unreadBefore = $now->copy()->subDays(UserNotification::RETENTION_UNREAD_DAYS);
        $readBefore = $now->copy()->subDays(UserNotification::RETENTION_READ_DAYS);

        $deleted = 0;

        // 1) Всё старше 30 дней
        $deleted += UserNotification::query()
            ->where('created_at', '<', $unreadBefore)
            ->delete();

        // 2) Прочитанные старше 7 дней с момента прочтения
        $deleted += UserNotification::query()
            ->whereNotNull('read_at')
            ->where('read_at', '<', $readBefore)
            ->delete();

        // 3) Сверх лимита на пользователя
        $deleted += $this->pruneExcessForAllUsers();

        return $deleted;
    }

    /**
     * Оставить не больше MAX_PER_USER у пользователя (сначала режем старые прочитанные).
     */
    public function enforceUserCap(int $userId): int
    {
        $max = UserNotification::MAX_PER_USER;
        $count = UserNotification::query()->where('user_id', $userId)->count();
        if ($count <= $max) {
            return 0;
        }

        $overflow = $count - $max;

        // Сначала самые старые уже прочитанные
        $readIds = UserNotification::query()
            ->where('user_id', $userId)
            ->whereNotNull('read_at')
            ->orderBy('id')
            ->limit($overflow)
            ->pluck('id')
            ->all();

        $deleted = 0;
        if ($readIds !== []) {
            $deleted += UserNotification::query()->whereIn('id', $readIds)->delete();
            $overflow -= count($readIds);
        }

        if ($overflow > 0) {
            $oldIds = UserNotification::query()
                ->where('user_id', $userId)
                ->orderBy('id')
                ->limit($overflow)
                ->pluck('id')
                ->all();
            if ($oldIds !== []) {
                $deleted += UserNotification::query()->whereIn('id', $oldIds)->delete();
            }
        }

        return $deleted;
    }

    private function pruneExcessForAllUsers(): int
    {
        $max = UserNotification::MAX_PER_USER;
        $overUsers = UserNotification::query()
            ->select('user_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('user_id')
            ->having('cnt', '>', $max)
            ->pluck('user_id');

        $deleted = 0;
        foreach ($overUsers as $userId) {
            $deleted += $this->enforceUserCap((int) $userId);
        }

        return $deleted;
    }

    /**
     * @param  Collection<int, UserNotification>|array<int, UserNotification>  $items
     * @return array<int, array<string, mixed>>
     */
    public function serializeMany($items): array
    {
        return collect($items)->map(fn (UserNotification $n) => $this->serialize($n))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(UserNotification $n): array
    {
        return [
            'id' => $n->id,
            'type' => $n->type,
            'title' => $n->title,
            'body' => $n->body,
            'image_url' => $n->image_url,
            'data' => $n->data ?? [],
            'action' => $this->resolveAction($n),
            'read_at' => optional($n->read_at)?->toIso8601String(),
            'created_at' => optional($n->created_at)?->toIso8601String(),
            'is_read' => $n->isRead(),
        ];
    }

    /**
     * Куда вести по тапу (единый источник для web/Android).
     *
     * @return array{kind: string, path: ?string, id?: int, slug?: string}
     */
    public function resolveAction(UserNotification $n): array
    {
        $data = $n->data ?? [];
        $type = (string) $n->type;
        $navigateTo = (string) ($data['navigate_to'] ?? '');

        if ($navigateTo === 'my_showcases') {
            return ['kind' => 'my_showcases', 'path' => '/dashboard/showcases'];
        }

        if ($navigateTo === 'showcase' && ! empty($data['showcase_id'])) {
            $id = (int) $data['showcase_id'];

            return ['kind' => 'showcase', 'path' => '/showcases/'.$id, 'id' => $id];
        }

        // Обзоры: приоритет showcase_id над slug циферблата
        if (
            ! empty($data['showcase_id'])
            && (str_starts_with($type, 'showcase_') || $type === 'watchface_showcase')
        ) {
            $id = (int) $data['showcase_id'];

            return ['kind' => 'showcase', 'path' => '/showcases/'.$id, 'id' => $id];
        }

        if (in_array($type, ['review_complaint_approved', 'review_complaint_rejected'], true)) {
            $url = is_string($data['url'] ?? null) && $data['url'] !== ''
                ? $data['url']
                : \App\Support\ReviewComplaintNotice::REVIEWS_URL;

            return ['kind' => 'url', 'path' => $url];
        }

        if ($type === 'admin_broadcast' && is_string($data['url'] ?? null) && $data['url'] !== '') {
            return ['kind' => 'url', 'path' => $data['url']];
        }

        if ($type === 'banner_applications_open') {
            $url = is_string($data['url'] ?? null) && $data['url'] !== ''
                ? $data['url']
                : \App\Support\BannerApplicationsNotice::APPLY_URL;

            return ['kind' => 'url', 'path' => $url];
        }

        if (! empty($data['banner_slug'])) {
            $slug = (string) $data['banner_slug'];

            return ['kind' => 'banner', 'path' => '/banner/'.$slug, 'slug' => $slug];
        }

        $slug = $data['slug'] ?? $data['watchface_slug'] ?? null;
        if (! empty($slug)) {
            return ['kind' => 'watchface', 'path' => '/watchface/'.$slug, 'slug' => (string) $slug];
        }

        if (! empty($data['developer_id'])) {
            $id = (int) $data['developer_id'];

            return ['kind' => 'developer', 'path' => '/developer/'.$id, 'id' => $id];
        }

        if (! empty($data['deep_link']) && is_string($data['deep_link'])) {
            $deep = $data['deep_link'];
            if (str_starts_with($deep, 'https://watchapps.ru/')) {
                $path = parse_url($deep, PHP_URL_PATH) ?: '/';

                return ['kind' => 'url', 'path' => $path];
            }
            if (str_starts_with($deep, 'watchapps://')) {
                $path = '/'.ltrim(substr($deep, strlen('watchapps://')), '/');

                return ['kind' => 'url', 'path' => $path === '/' ? '/constructor' : $path];
            }
        }

        if (in_array($type, ['admin_message', 'admin_broadcast', 'notification'], true)) {
            return ['kind' => 'none', 'path' => null];
        }

        return ['kind' => 'none', 'path' => null];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function stringifyData(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $out[(string) $key] = is_scalar($value) ? (string) $value : json_encode($value);
        }

        return $out;
    }
}
