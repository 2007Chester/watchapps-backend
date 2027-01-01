<?php

namespace App\Http\Controllers;

use App\Models\UserNotification;
use App\Services\InAppNotificationService;
use Illuminate\Http\Request;

class UserNotificationController extends Controller
{
    public function index(Request $request, InAppNotificationService $service)
    {
        $user = $request->user();
        $perPage = min(50, max(1, (int) $request->query('per_page', 30)));

        $paginator = UserNotification::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->paginate($perPage);

        $unreadCount = UserNotification::query()
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'data' => $service->serializeMany($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'unread_count' => $unreadCount,
                'retention' => [
                    'unread_days' => UserNotification::RETENTION_UNREAD_DAYS,
                    'read_days' => UserNotification::RETENTION_READ_DAYS,
                    'max_per_user' => UserNotification::MAX_PER_USER,
                ],
            ],
        ]);
    }

    public function unreadCount(Request $request)
    {
        $count = UserNotification::query()
            ->where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->count();

        return response()->json(['unread_count' => $count])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->header('Pragma', 'no-cache');
    }

    public function markRead(Request $request, $id)
    {
        $notification = UserNotification::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        if ($notification->read_at === null) {
            $notification->read_at = now();
            $notification->save();
        }

        return response()->json([
            'message' => 'Прочитано',
            'notification' => app(InAppNotificationService::class)->serialize($notification),
            'unread_count' => UserNotification::query()
                ->where('user_id', $request->user()->id)
                ->whereNull('read_at')
                ->count(),
        ]);
    }

    public function markAllRead(Request $request)
    {
        UserNotification::query()
            ->where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'message' => 'Все уведомления прочитаны',
            'unread_count' => 0,
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $deleted = UserNotification::query()
            ->where('user_id', $request->user()->id)
            ->where('id', $id)
            ->delete();

        if (! $deleted) {
            abort(404);
        }

        return response()->json([
            'message' => 'Удалено',
            'unread_count' => UserNotification::query()
                ->where('user_id', $request->user()->id)
                ->whereNull('read_at')
                ->count(),
        ]);
    }

    /**
     * Удалить все прочитанные (колокольчик «очистить»).
     */
    public function clearRead(Request $request)
    {
        $deleted = UserNotification::query()
            ->where('user_id', $request->user()->id)
            ->whereNotNull('read_at')
            ->delete();

        return response()->json([
            'message' => 'Прочитанные удалены',
            'deleted' => $deleted,
            'unread_count' => UserNotification::query()
                ->where('user_id', $request->user()->id)
                ->whereNull('read_at')
                ->count(),
        ]);
    }
}
