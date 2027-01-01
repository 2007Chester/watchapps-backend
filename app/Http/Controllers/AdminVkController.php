<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Services\VkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminVkController extends Controller
{
    /**
     * GET /api/admin/vk/status
     * Статус бота VK: включён ли и настроен ли (токен и группа).
     */
    public function status(VkService $vkService): JsonResponse
    {
        $enabledRaw = AppSetting::getValue('vk_bot_enabled', 'true');
        $enabled = $enabledRaw !== 'false' && $enabledRaw !== '0';

        return response()->json([
            'enabled' => $enabled,
            'configured' => $vkService->isConfigured(),
        ]);
    }

    /**
     * POST /api/admin/vk/toggle
     * Включить или отключить публикации в VK.
     */
    public function toggle(Request $request): JsonResponse
    {
        $enabled = $request->boolean('enabled', true);
        AppSetting::setValue('vk_bot_enabled', $enabled ? 'true' : 'false');

        return response()->json([
            'success' => true,
            'enabled' => $enabled,
        ]);
    }
}
