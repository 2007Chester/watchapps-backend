<?php

namespace App\Http\Controllers;

use App\Jobs\SendAdminAudienceBroadcastJob;
use App\Models\UserDevice;
use App\Services\BestWatchfaceBroadcastService;
use App\Services\InAppNotificationService;
use App\Services\PushNotificationService;
use Illuminate\Http\Request;

class AdminNotificationController extends Controller
{
    public function sendWeeklyBestWatchface(Request $request, BestWatchfaceBroadcastService $broadcastService)
    {
        $validated = $request->validate([
            'force' => ['sometimes', 'boolean'],
        ]);

        $result = $broadcastService->sendWeekly((bool) ($validated['force'] ?? false));

        $status = ($result['success'] ?? false) || ($result['already_sent'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    public function sendMonthlyBestWatchface(Request $request, BestWatchfaceBroadcastService $broadcastService)
    {
        $validated = $request->validate([
            'force' => ['sometimes', 'boolean'],
        ]);

        $result = $broadcastService->sendMonthly((bool) ($validated['force'] ?? false));

        $status = ($result['success'] ?? false) || ($result['already_sent'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    public function broadcastPush(Request $request, PushNotificationService $pushService, InAppNotificationService $inbox)
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:2000'],
            'image_url' => ['nullable', 'string', 'url', 'max:2048'],
        ]);

        $tokens = UserDevice::query()
            ->whereNotNull('push_token')
            ->join('users', 'users.id', '=', 'user_devices.user_id')
            ->whereIn('users.notification_subscription_method', ['push', 'both'])
            ->pluck('user_devices.push_token')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $data = ['type' => 'admin_broadcast'];

        $pushService->send(
            $tokens,
            $validated['title'],
            $validated['body'],
            $validated['image_url'] ?? null,
            $data
        );

        $inbox->notifyByPushTokens(
            $tokens,
            'admin_broadcast',
            $validated['title'],
            $validated['body'],
            $data,
            $validated['image_url'] ?? null
        );

        return response()->json([
            'success' => true,
            'sent' => count($tokens),
        ]);
    }

    public function broadcastAudience(Request $request)
    {
        $validated = $request->validate([
            'audience' => ['required', 'in:all,developers'],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:5000'],
            'url' => ['nullable', 'url', 'max:2048'],
            'image_url' => ['nullable', 'url', 'max:2048'],
        ]);

        $audience = $validated['audience'];
        SendAdminAudienceBroadcastJob::dispatch(
            $audience,
            $validated['title'],
            $validated['body'],
            $validated['url'] ?? null,
            $validated['image_url'] ?? null,
        );

        $message = $audience === 'developers'
            ? 'Рассылка разработчикам поставлена в очередь: push, email и боты отчётов Telegram и MAX.'
            : 'Рассылка всем поставлена в очередь: push, email и группы.';

        return response()->json([
            'success' => true,
            'queued' => true,
            'message' => $message,
        ]);
    }
}
