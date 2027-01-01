<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAppVersionController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json($this->getSettings());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'latest_version_code' => ['nullable', 'integer', 'min:1'],
            'wear_latest_version_code' => ['nullable', 'integer', 'min:1'],
            'update_check_enabled' => ['nullable', 'boolean'],
        ]);

        AppSetting::setValue('app_latest_version_code', $data['latest_version_code'] ?? null);
        if (array_key_exists('wear_latest_version_code', $data)) {
            AppSetting::setValue('wear_latest_version_code', $data['wear_latest_version_code'] ?? null);
        }
        if (array_key_exists('update_check_enabled', $data)) {
            AppSetting::setValue('app_version_check_enabled', $data['update_check_enabled'] ? 'true' : 'false');
        }

        return response()->json($this->getSettings());
    }

    private function getSettings(): array
    {
        return [
            'latest_version_code' => AppSetting::getValue('app_latest_version_code'),
            'wear_latest_version_code' => AppSetting::getValue('wear_latest_version_code'),
            'update_check_enabled' => filter_var(
                AppSetting::getValue('app_version_check_enabled', true),
                FILTER_VALIDATE_BOOLEAN
            ),
        ];
    }
}
