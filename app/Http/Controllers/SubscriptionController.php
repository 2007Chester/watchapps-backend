<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Subscription;
use App\Models\User;

class SubscriptionController extends Controller
{
    /**
     * Подписаться на разработчика
     * POST /api/developers/{id}/subscribe
     */
    public function store(Request $request, $id)
    {
        $user = $request->user();
        $developer = User::findOrFail($id);

        // Проверяем, что это действительно разработчик
        if (!in_array('developer', $developer->getRoleNames())) {
            return response()->json([
                'error' => 'Пользователь не является разработчиком',
            ], 400);
        }

        // Проверяем, не подписан ли уже
        $existing = Subscription::where('user_id', $user->id)
            ->where('developer_id', $developer->id)
            ->first();

        if ($existing) {
            return response()->json([
                'message' => 'Вы уже подписаны на этого разработчика',
                'subscribed' => true,
            ], 200);
        }

        Subscription::create([
            'user_id' => $user->id,
            'developer_id' => $developer->id,
        ]);

        return response()->json([
            'message' => 'Вы успешно подписались на разработчика',
            'subscribed' => true,
        ], 201);
    }

    /**
     * Отписаться от разработчика
     * DELETE /api/developers/{id}/subscribe
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $developer = User::findOrFail($id);

        $subscription = Subscription::where('user_id', $user->id)
            ->where('developer_id', $developer->id)
            ->first();

        if (!$subscription) {
            return response()->json([
                'message' => 'Вы не подписаны на этого разработчика',
                'subscribed' => false,
            ], 404);
        }

        $subscription->delete();

        return response()->json([
            'message' => 'Вы успешно отписались от разработчика',
            'subscribed' => false,
        ], 200);
    }

    /**
     * Проверить, подписан ли пользователь на разработчика
     * GET /api/developers/{id}/subscribe
     */
    public function check(Request $request, $id)
    {
        $user = $request->user();
        $developer = User::findOrFail($id);

        $subscribed = Subscription::where('user_id', $user->id)
            ->where('developer_id', $developer->id)
            ->exists();

        return response()->json([
            'subscribed' => $subscribed,
        ]);
    }

    /**
     * Получить все подписки текущего пользователя
     * GET /api/my/subscriptions
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $subscriptions = Subscription::where('user_id', $user->id)
            ->with(['developer.logo'])
            ->get()
            ->map(function ($subscription) {
                $developer = $subscription->developer;
                $logoUrl = null;
                if ($developer && $developer->logo) {
                    $logoUrl = $this->getFileUrl($developer->logo->filename);
                }
                
                return [
                    'id' => $subscription->id,
                    'developer_id' => $subscription->developer_id,
                    'developer_name' => $developer->brand_name ?? $developer->name ?? 'Неизвестный разработчик',
                    'developer_logo_url' => $logoUrl,
                    'subscribed_at' => $subscription->created_at->toISOString(),
                ];
            });

        return response()->json([
            'subscriptions' => $subscriptions,
        ]);
    }

    /**
     * Получить URL для файла с правильным протоколом
     */
    private function getFileUrl(string $filename): string
    {
        $request = request();
        
        // Проверяем заголовки прокси для определения реального хоста
        $host = $request->header('X-Forwarded-Host') 
            ?: $request->header('Host') 
            ?: $request->getHost();
        
        // Проверяем Origin или Referer для определения домена фронтенда
        $origin = $request->header('Origin') ?: $request->header('Referer');
        if ($origin) {
            $parsed = parse_url($origin);
            if (isset($parsed['host'])) {
                $host = $parsed['host'];
            }
        }
        
        // Определяем протокол
        $protocol = 'https';
        if ($request->header('X-Forwarded-Proto') === 'https' || 
            $request->isSecure() ||
            str_contains($host, 'watchapps.ru')) {
            $protocol = 'https';
        } elseif ($request->header('X-Forwarded-Proto') === 'http') {
            $protocol = 'http';
        }
        
        // Для production доменов всегда используем правильный домен
        if (str_contains($host, 'dev.watchapps.ru')) {
            $baseUrl = 'https://dev.watchapps.ru';
        } elseif (str_contains($host, 'watchapps.ru')) {
            $baseUrl = 'https://watchapps.ru';
        } else {
            // Для локальной разработки используем текущий хост
            $port = $request->getPort();
            $baseUrl = $protocol . '://' . $host . ($port && $port !== 80 && $port !== 443 ? ':' . $port : '');
        }
        
        return $baseUrl . '/storage/uploads/' . $filename;
    }
}
