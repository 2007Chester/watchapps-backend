<?php

namespace App\Http\Controllers;

use App\Models\BonusProgramSetting;
use App\Models\BonusProgramSettingsHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AdminBonusProgramController extends Controller
{
    public function settings(): JsonResponse
    {
        return response()->json($this->resolveCurrentSettings());
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'is_enabled' => ['sometimes', 'boolean'],
            'accrual_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'max_redeem_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'points_lifetime_days' => ['sometimes', 'integer', 'min:0'],
            'registration_bonus_points' => ['sometimes', 'integer', 'min:0'],
        ]);

        if (empty($validated)) {
            return response()->json([
                'success' => false,
                'message' => 'Передайте хотя бы одно поле для обновления.',
            ], 422);
        }

        $actor = $request->user();
        $result = DB::transaction(function () use ($validated, $actor) {
            $current = BonusProgramSetting::query()
                ->latest('id')
                ->lockForUpdate()
                ->first();

            $oldValues = $this->normalizeSetting($current);
            $newValues = $this->mergeValues($oldValues, $validated);

            if ($this->isSameValues($oldValues, $newValues)) {
                Log::info('bonus.program.settings.noop', [
                    'actor_user_id' => $actor?->id,
                    'provided_values' => $validated,
                    'settings' => $oldValues,
                ]);

                return [
                    'changed' => false,
                    'settings' => $oldValues,
                ];
            }

            $newSetting = BonusProgramSetting::query()->create([
                'is_enabled' => $newValues['is_enabled'],
                'accrual_percent' => $newValues['accrual_percent'],
                'max_redeem_percent' => $newValues['max_redeem_percent'],
                'points_lifetime_days' => $newValues['points_lifetime_days'],
                'registration_bonus_points' => $newValues['registration_bonus_points'],
                'updated_by_user_id' => $actor?->id,
            ]);

            BonusProgramSettingsHistory::query()->create([
                'bonus_program_settings_id' => $newSetting->id,
                'changed_by_user_id' => $actor?->id,
                'old_values' => $oldValues,
                'new_values' => $newValues,
            ]);

            Log::info('bonus.program.settings.updated', [
                'bonus_event_id' => sprintf('bonus-settings:%d', $newSetting->id),
                'settings_id' => (int) $newSetting->id,
                'actor_user_id' => $actor?->id,
                'old_values' => $oldValues,
                'new_values' => $newValues,
            ]);

            return [
                'changed' => true,
                'settings' => $this->normalizeSetting($newSetting),
            ];
        });

        return response()->json([
            'success' => true,
            'changed' => $result['changed'],
            'settings' => $result['settings'],
        ]);
    }

    public function settingsHistory(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);

        $history = BonusProgramSettingsHistory::query()
            ->with('changedBy:id,name,email')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $items = $history->getCollection()->map(function (BonusProgramSettingsHistory $row) {
            return [
                'id' => (int) $row->id,
                'settings_id' => (int) $row->bonus_program_settings_id,
                'old_values' => $this->normalizeValuesArray($row->old_values),
                'new_values' => $this->normalizeValuesArray($row->new_values),
                'changed_by' => $row->changedBy ? [
                    'id' => (int) $row->changedBy->id,
                    'name' => $row->changedBy->name,
                    'email' => $row->changedBy->email,
                ] : null,
                'created_at' => optional($row->created_at)->toIso8601String(),
            ];
        })->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $history->currentPage(),
                'per_page' => $history->perPage(),
                'total' => $history->total(),
                'last_page' => $history->lastPage(),
            ],
        ]);
    }

    private function resolveCurrentSettings(): array
    {
        $setting = BonusProgramSetting::query()->latest('id')->first();

        return $this->normalizeSetting($setting);
    }

    private function normalizeSetting(?BonusProgramSetting $setting): array
    {
        return [
            'is_enabled' => (bool) ($setting?->is_enabled ?? true),
            'accrual_percent' => round((float) ($setting?->accrual_percent ?? 0), 2),
            'max_redeem_percent' => round((float) ($setting?->max_redeem_percent ?? 0), 2),
            'points_lifetime_days' => (int) ($setting?->points_lifetime_days ?? BonusProgramSetting::DEFAULT_POINTS_LIFETIME_DAYS),
            'registration_bonus_points' => (int) ($setting?->registration_bonus_points ?? 0),
            'updated_at' => optional($setting?->updated_at)->toIso8601String(),
        ];
    }

    private function mergeValues(array $oldValues, array $validated): array
    {
        return [
            'is_enabled' => (bool) ($validated['is_enabled'] ?? $oldValues['is_enabled']),
            'accrual_percent' => round((float) ($validated['accrual_percent'] ?? $oldValues['accrual_percent']), 2),
            'max_redeem_percent' => round((float) ($validated['max_redeem_percent'] ?? $oldValues['max_redeem_percent']), 2),
            'points_lifetime_days' => (int) ($validated['points_lifetime_days'] ?? $oldValues['points_lifetime_days']),
            'registration_bonus_points' => (int) ($validated['registration_bonus_points'] ?? $oldValues['registration_bonus_points']),
        ];
    }

    private function isSameValues(array $oldValues, array $newValues): bool
    {
        return $oldValues['is_enabled'] === $newValues['is_enabled']
            && (float) $oldValues['accrual_percent'] === (float) $newValues['accrual_percent']
            && (float) $oldValues['max_redeem_percent'] === (float) $newValues['max_redeem_percent']
            && (int) $oldValues['points_lifetime_days'] === (int) $newValues['points_lifetime_days']
            && (int) $oldValues['registration_bonus_points'] === (int) $newValues['registration_bonus_points'];
    }

    private function normalizeValuesArray(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        return [
            'is_enabled' => (bool) ($values['is_enabled'] ?? true),
            'accrual_percent' => round((float) ($values['accrual_percent'] ?? 0), 2),
            'max_redeem_percent' => round((float) ($values['max_redeem_percent'] ?? 0), 2),
            'points_lifetime_days' => (int) ($values['points_lifetime_days'] ?? BonusProgramSetting::DEFAULT_POINTS_LIFETIME_DAYS),
            'registration_bonus_points' => (int) ($values['registration_bonus_points'] ?? 0),
        ];
    }
}
