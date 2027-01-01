<?php

namespace App\Http\Controllers;

use App\Models\BroadcastCampaign;
use App\Models\BroadcastCampaignEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class BroadcastCampaignEventController extends Controller
{
    public function store(Request $request, int $id)
    {
        $validated = $request->validate([
            'event' => ['required', 'string', 'in:opened,clicked'],
            'channel' => ['nullable', 'string', 'max:32'],
            'client_id' => ['nullable', 'string', 'max:64'],
        ]);

        $user = $request->user('sanctum') ?? Auth::guard('sanctum')->user();
        $clientId = BroadcastCampaignEvent::clientIdFromRequest($request);

        if (BroadcastCampaignEvent::resolveActorKey($user, $clientId) === null) {
            return response()->json([
                'error' => 'client_id_required',
                'message' => 'Нужна авторизация или заголовок X-Client-Id',
            ], 422);
        }

        $campaign = BroadcastCampaign::query()->find($id);
        if (! $campaign) {
            return response()->json(['error' => 'not_found', 'message' => 'Рассылка не найдена'], 404);
        }

        $channel = isset($validated['channel']) ? trim((string) $validated['channel']) : null;
        if ($channel === '') {
            $channel = null;
        }

        $created = BroadcastCampaignEvent::recordOnce(
            $campaign,
            $validated['event'],
            $user,
            $clientId,
            $channel,
            [
                'user_agent' => substr((string) $request->userAgent(), 0, 255) ?: null,
            ]
        );

        return response()->json([
            'success' => true,
            'recorded' => $created,
        ]);
    }
}
