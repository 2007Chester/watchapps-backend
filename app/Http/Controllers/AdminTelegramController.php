<?php

namespace App\Http\Controllers;

use App\Models\TelegramChat;
use App\Services\TelegramBotService;
use Illuminate\Http\Request;

class AdminTelegramController extends Controller
{
    public function index()
    {
        $chats = TelegramChat::where('bot_type', 'broadcast')
            ->orderByDesc('updated_at')
            ->get();

        return response()->json([
            'data' => $chats,
        ]);
    }

    public function toggle(Request $request, TelegramChat $chat)
    {
        $chat->is_active = (bool) $request->boolean('is_active', !$chat->is_active);
        $chat->save();

        return response()->json([
            'success' => true,
            'chat' => $chat,
        ]);
    }

    public function sendTest(Request $request, TelegramBotService $botService)
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'image_url' => ['nullable', 'url'],
        ]);

        $broadcastBot = new TelegramBotService(config('services.telegram.broadcast_bot_token', ''), 'broadcast');
        $broadcastBot->sendTestMessage($data['message'], $data['image_url'] ?? null);

        return response()->json([
            'success' => true,
        ]);
    }
}
