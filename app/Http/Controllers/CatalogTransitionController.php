<?php

namespace App\Http\Controllers;

use App\Models\CatalogTransitionEvent;
use App\Support\WatchfaceInstallAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CatalogTransitionController extends Controller
{
    /**
     * Публичная запись перехода по каталогу (клик/открытие страницы).
     * POST /api/track/transition
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'event' => ['required', 'string', 'in:'.implode(',', CatalogTransitionEvent::EVENTS)],
            'target_type' => ['required', 'string', 'in:'.implode(',', CatalogTransitionEvent::TARGET_TYPES)],
            'target_id' => ['nullable', 'integer', 'min:1'],
            'target_key' => ['nullable', 'string', 'max:64'],
            'source_type' => ['nullable', 'string', 'in:'.implode(',', CatalogTransitionEvent::SOURCE_TYPES)],
            'source_id' => ['nullable', 'integer', 'min:1'],
            'source_key' => ['nullable', 'string', 'max:64'],
            'platform' => ['nullable', 'string', 'in:'.implode(',', CatalogTransitionEvent::PLATFORMS)],
        ]);

        $targetKey = $this->nullableString($validated['target_key'] ?? null);
        $sourceKey = $this->nullableString($validated['source_key'] ?? null);
        $sourceType = $validated['source_type'] ?? null;

        if (empty($validated['target_id']) && $targetKey === null) {
            return response()->json([
                'error' => 'target_required',
                'message' => 'Нужен target_id или target_key',
            ], 422);
        }

        $user = $request->user('sanctum') ?? Auth::guard('sanctum')->user();
        if ($user && $validated['target_type'] === CatalogTransitionEvent::TARGET_WATCHFACE
            && WatchfaceInstallAccess::installAllEnabled($user)) {
            return response()->json(['ok' => true, 'skipped' => true]);
        }

        $userAgent = substr((string) $request->userAgent(), 0, 512) ?: null;

        CatalogTransitionEvent::create([
            'event' => $validated['event'],
            'target_type' => $validated['target_type'],
            'target_id' => $validated['target_id'] ?? null,
            'target_key' => $targetKey,
            'source_type' => $sourceType,
            'source_id' => $validated['source_id'] ?? null,
            'source_key' => $sourceKey,
            'platform' => $this->resolvePlatform($validated['platform'] ?? null, $userAgent),
            'user_id' => $user?->id,
            'ip' => $request->ip(),
            'user_agent' => $userAgent,
        ]);

        return response()->json(['ok' => true]);
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Старые сборки Android не слали platform (encodeDefaults=false) — определяем по User-Agent.
     */
    private function resolvePlatform(?string $platform, ?string $userAgent): string
    {
        if ($platform === CatalogTransitionEvent::PLATFORM_ANDROID
            || $platform === CatalogTransitionEvent::PLATFORM_WEB) {
            return $platform;
        }

        $ua = strtolower((string) $userAgent);
        if (str_contains($ua, 'okhttp') || str_contains($ua, 'dalvik')) {
            return CatalogTransitionEvent::PLATFORM_ANDROID;
        }

        return CatalogTransitionEvent::PLATFORM_WEB;
    }
}
