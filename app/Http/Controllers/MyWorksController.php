<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsWatchfaces;
use App\Models\Watchface;
use Illuminate\Http\Request;

class MyWorksController extends Controller
{
    use FormatsWatchfaces;

    /**
     * Получить все циферблаты текущего разработчика:
     * - опубликованные
     * - неопубликованные, но с загруженными файлами (для тестирования)
     * GET /api/my/works
     */
    public function index(Request $request)
    {
        $user = $request->user();

        // Проверяем, является ли пользователь разработчиком или админом с подтвержденным аккаунтом разработчика
        $isDeveloper = $user->primary_role === 'developer';
        $isAdminWithVerifiedDeveloper = $user->primary_role === 'admin' && $user->developer_verified_by_admin;

        if (! $isDeveloper && ! $isAdminWithVerifiedDeveloper) {
            return response()->json([
                'error' => 'Доступ запрещен. Требуется роль разработчика или админа с подтвержденным аккаунтом разработчика.',
            ], 403);
        }

        // Получаем опубликованные циферблаты разработчика
        // + неопубликованные, но с файлами (для тестов)
        // Личные сборки конструктора (is_constructor_work) — только во вкладке «Сборка», не в профиле
        $watchfaces = Watchface::where('developer_id', $user->id)
            ->where(function ($q) {
                $q->where('is_constructor_work', false)->orWhereNull('is_constructor_work');
            })
            ->whereNull('banned_at')
            ->where(function ($query) {
                $query->where('status', 'published')
                    ->orWhereHas('files');
            })
            ->with(['files.upload', 'categories'])
            ->withAvg('ratings as rating_avg', 'rating')
            ->withCount('ratings as rating_count')
            ->orderBy('updated_at', 'desc')
            ->get()
            ->map(function ($watchface) {
                return $this->formatWatchface($watchface);
            });

        return response()->json($watchfaces);
    }
}
