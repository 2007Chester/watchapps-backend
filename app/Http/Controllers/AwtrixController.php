<?php

namespace App\Http\Controllers;

use App\Services\AwtrixMqttCredentialsService;
use App\Services\AwtrixMqttService;
use App\Services\DeveloperIncomeDisplayService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AwtrixController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'broker' => config('awtrix_mqtt.broker'),
            'port' => (int) config('awtrix_mqtt.port'),
            'tls' => (bool) config('awtrix_mqtt.tls'),
            'username' => $user->awtrix_mqtt_username,
            'prefix' => $user->awtrix_mqtt_prefix,
            'enabled' => (bool) $user->awtrix_mqtt_enabled,
            'last_pushed_at' => optional($user->awtrix_mqtt_last_pushed_at)->toIso8601String(),
            'last_error' => $user->awtrix_mqtt_last_error,
            'has_password' => ! empty($user->getRawOriginal('awtrix_mqtt_password')),
        ]);
    }

    public function update(Request $request, AwtrixMqttService $mqttService)
    {
        $data = $request->validate([
            'prefix' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9_-]{1,64}$/'],
            'enabled' => 'nullable|boolean',
        ]);

        $user = $request->user();

        if (isset($data['prefix'])) {
            $normalized = $mqttService->normalizePrefix($data['prefix']);
            if ($normalized['error'] !== null) {
                throw ValidationException::withMessages([
                    'prefix' => $normalized['error'],
                ]);
            }
            $user->awtrix_mqtt_prefix = $normalized['prefix'];
        }

        if (array_key_exists('enabled', $data)) {
            $user->awtrix_mqtt_enabled = (bool) $data['enabled'];
        }

        if ($user->awtrix_mqtt_enabled) {
            $hasPassword = ! empty($user->getRawOriginal('awtrix_mqtt_password'));
            if (empty($user->awtrix_mqtt_username) || empty($user->awtrix_mqtt_prefix) || ! $hasPassword) {
                throw ValidationException::withMessages([
                    'enabled' => 'Сначала сгенерируйте MQTT-настройки для AWTRIX.',
                ]);
            }
        }

        $user->save();

        return $this->show($request);
    }

    public function generate(Request $request, AwtrixMqttCredentialsService $credentialsService)
    {
        $user = $request->user();

        $username = 'dev_'.$user->id;
        $password = Str::random(24);
        $prefix = 'awtrix_dev_'.$user->id.'_'.Str::lower(Str::random(6));

        $credentialsResult = $credentialsService->upsert($username, $password);
        if (! $credentialsResult['success']) {
            return response()->json([
                'message' => $credentialsResult['message'] ?? 'Не удалось обновить MQTT доступ.',
            ], 500);
        }

        $user->awtrix_mqtt_username = $username;
        $user->awtrix_mqtt_password = $password;
        $user->awtrix_mqtt_prefix = $prefix;
        $user->save();

        return response()->json([
            'broker' => config('awtrix_mqtt.broker'),
            'port' => (int) config('awtrix_mqtt.port'),
            'tls' => (bool) config('awtrix_mqtt.tls'),
            'username' => $username,
            'password' => $password,
            'prefix' => $prefix,
        ]);
    }

    public function test(Request $request, DeveloperIncomeDisplayService $service, AwtrixMqttService $mqttService)
    {
        $user = $request->user();

        if (empty($user->awtrix_mqtt_username) || empty($user->awtrix_mqtt_prefix) || empty($user->getRawOriginal('awtrix_mqtt_password'))) {
            throw ValidationException::withMessages([
                'prefix' => 'Сначала сгенерируйте MQTT-настройки для AWTRIX.',
            ]);
        }

        $payload = $service->buildForDeveloper($user->id);
        $display = $payload['display'];

        $result = $mqttService->publish(
            $user->awtrix_mqtt_username,
            $user->awtrix_mqtt_password,
            $user->awtrix_mqtt_prefix,
            $display['text']
        );

        if (! $result['success']) {
            $user->awtrix_mqtt_last_error = $this->normalizeError($result['message']);
            $user->save();

            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        $user->awtrix_mqtt_last_pushed_at = now();
        $user->awtrix_mqtt_last_error = null;
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Отправлено в AWTRIX',
        ]);
    }

    private function normalizeError(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }

        $trimmed = trim($message);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, 512);
    }
}
