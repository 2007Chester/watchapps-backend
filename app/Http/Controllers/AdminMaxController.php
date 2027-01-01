<?php

namespace App\Http\Controllers;

use App\Models\MaxChat;
use App\Services\MaxBotService;
use Illuminate\Http\Request;

class AdminMaxController extends Controller
{
    public function index()
    {
        $chats = MaxChat::where('bot_type', 'broadcast')
            ->orderByDesc('updated_at')
            ->get();

        return response()->json([
            'data' => $chats,
        ]);
    }

    public function toggle(Request $request, MaxChat $chat)
    {
        $chat->is_active = (bool) $request->boolean('is_active', !$chat->is_active);
        $chat->save();

        return response()->json([
            'success' => true,
            'chat' => $chat,
        ]);
    }

    public function sendTest(Request $request, MaxBotService $botService)
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'image_url' => ['nullable', 'url'],
        ]);

        $broadcastBot = new MaxBotService(config('services.max.bot_token', ''), 'broadcast');
        $broadcastBot->sendTestMessage($data['message'], $data['image_url'] ?? null);

        return response()->json([
            'success' => true,
        ]);
    }

    public function sync(Request $request)
    {
        $broadcastBot = new MaxBotService(config('services.max.bot_token', ''), 'broadcast');
        $broadcastBot->syncChats();

        $chats = MaxChat::where('bot_type', 'broadcast')
            ->orderByDesc('updated_at')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $chats,
        ]);
    }
}
