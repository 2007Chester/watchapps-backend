<?php

namespace App\Http\Controllers;

use App\Models\InAppMessage;
use App\Models\InAppMessageDismissal;
use App\Models\InAppMessageEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class InAppMessageController extends Controller
{
    /**
     * GET /api/in-app-messages/active
     * Одно активное сообщение для текущей аудитории (auth опционален).
     */
    public function active(Request $request): JsonResponse
    {
        $user = $request->user('sanctum') ?? Auth::guard('sanctum')->user();
        $clientId = InAppMessageEvent::clientIdFromRequest($request);

        $query = InAppMessage::query()
            ->currentlyActive()
            ->orderByDesc('priority')
            ->orderByDesc('id');

        if ($user) {
            $dismissedIds = InAppMessageDismissal::query()
                ->where('user_id', $user->id)
                ->pluck('in_app_message_id');
            if ($dismissedIds->isNotEmpty()) {
                $query->whereNotIn('id', $dismissedIds);
            }
        }

        $candidates = $query->limit(50)->get();
        $message = $candidates->first(fn (InAppMessage $m) => $m->matchesAudience($user));

        if ($message) {
            InAppMessageEvent::recordOnce(
                $message,
                InAppMessageEvent::EVENT_DELIVERED,
                $user,
                $clientId
            );
        }

        return response()->json([
            'item' => $message?->toPublicArray(),
        ]);
    }

    /**
     * POST /api/in-app-messages/{id}/event
     * События воронки: viewed | cta | closed (auth опционален, нужен X-Client-Id для гостей).
     */
    public function event(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'event' => ['required', 'string', Rule::in([
                InAppMessageEvent::EVENT_VIEWED,
                InAppMessageEvent::EVENT_CTA,
                InAppMessageEvent::EVENT_CLOSED,
            ])],
        ]);

        $user = $request->user('sanctum') ?? Auth::guard('sanctum')->user();
        $clientId = InAppMessageEvent::clientIdFromRequest($request);

        if (InAppMessageEvent::resolveActorKey($user, $clientId) === null) {
            return response()->json([
                'error' => 'client_id_required',
                'message' => 'Нужна авторизация или заголовок X-Client-Id',
            ], 422);
        }

        $message = InAppMessage::query()->find($id);
        if (! $message) {
            return response()->json(['error' => 'not_found', 'message' => 'Сообщение не найдено'], 404);
        }

        $event = $data['event'];
        InAppMessageEvent::recordOnce($message, $event, $user, $clientId);

        // CTA и закрытие — больше не показывать авторизованному.
        if ($user && in_array($event, [InAppMessageEvent::EVENT_CTA, InAppMessageEvent::EVENT_CLOSED], true)) {
            InAppMessageDismissal::query()->firstOrCreate([
                'user_id' => $user->id,
                'in_app_message_id' => $message->id,
            ]);
        }

        return response()->json([
            'success' => true,
            'event' => $event,
        ]);
    }

    /**
     * POST /api/in-app-messages/{id}/dismiss
     */
    public function dismiss(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $message = InAppMessage::query()->find($id);
        if (! $message) {
            return response()->json(['error' => 'not_found', 'message' => 'Сообщение не найдено'], 404);
        }

        InAppMessageDismissal::query()->firstOrCreate([
            'user_id' => $user->id,
            'in_app_message_id' => $message->id,
        ]);

        $clientId = InAppMessageEvent::clientIdFromRequest($request);
        InAppMessageEvent::recordOnce(
            $message,
            InAppMessageEvent::EVENT_CLOSED,
            $user,
            $clientId
        );

        return response()->json([
            'success' => true,
            'message' => 'Сообщение скрыто',
        ]);
    }
}
