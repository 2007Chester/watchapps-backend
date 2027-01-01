<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AppVersionController extends Controller
{
    private const PLAY_STORE_URL = 'https://play.google.com/store/apps/details?id=com.watchapps.app';

    /**
     * Проверяет доступность новой версии приложения на телефоне и/или на часах.
     *
     * GET /api/app/version/check?version_code=&wear_version_code=&platform=android
     */
    public function checkUpdate(Request $request): JsonResponse
    {
        $platform = $request->input('platform', 'android');

        $checkEnabledRaw = AppSetting::getValue('app_version_check_enabled', env('APP_VERSION_CHECK_ENABLED', true));
        $checkEnabled = filter_var($checkEnabledRaw, FILTER_VALIDATE_BOOLEAN);

        $latestVersionCode = $this->parsePositiveInt(
            AppSetting::getValue('app_latest_version_code', env('APP_LATEST_VERSION_CODE', 0))
        );
        $latestWearVersionCode = $this->parsePositiveInt(
            AppSetting::getValue('wear_latest_version_code', env('WEAR_LATEST_VERSION_CODE', 0))
        );

        $currentVersionCode = $request->input('version_code');
        $wearVersionCode = $request->input('wear_version_code');

        $phoneUpdateAvailable = false;
        if ($checkEnabled && $latestVersionCode !== null && is_numeric($currentVersionCode)) {
            $phoneUpdateAvailable = (int) $currentVersionCode < $latestVersionCode;
        }

        $wearUpdateAvailable = false;
        if ($checkEnabled && $latestWearVersionCode !== null && $wearVersionCode !== null && is_numeric($wearVersionCode)) {
            $wearUpdateAvailable = (int) $wearVersionCode < $latestWearVersionCode;
        }

        return response()->json([
            'update_available' => $phoneUpdateAvailable,
            'wear_update_available' => $wearUpdateAvailable,
            'update_required' => false,
            'latest_version' => null,
            'latest_version_code' => $latestVersionCode,
            'latest_wear_version_code' => $latestWearVersionCode,
            'update_check_enabled' => $checkEnabled,
            'update_url' => self::PLAY_STORE_URL,
            'wear_update_url' => self::PLAY_STORE_URL,
            'platform' => $platform,
            'wear_version_code' => is_numeric($wearVersionCode) ? (int) $wearVersionCode : null,
        ]);
    }

    private function parsePositiveInt(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }
        $int = (int) $value;

        return $int > 0 ? $int : null;
    }
}
