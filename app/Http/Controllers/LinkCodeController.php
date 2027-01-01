<?php

namespace App\Http\Controllers;

use App\Models\LinkCode;
use App\Models\UserDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

class LinkCodeController extends Controller
{
    private const DEFAULT_TTL_SECONDS = 300; // 5 минут
    private const DEFAULT_POLL_INTERVAL = 5; // секунд
    private const GENERATE_COOLDOWN_SECONDS = 15;

    /**
     * POST /api/auth/link-code
     * Генерация одноразового кода (требует bearer токен)
     */
    public function generate(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        // Rate limit: один запрос раз в 15 сек
        $cooldownKey = "link-code-generate:{$user->id}";
        if (Cache::has($cooldownKey)) {
            return response()->json(['error' => 'too_many_attempts'], 429);
        }

        // Инвалидируем предыдущие коды пользователя
        $invalidated = LinkCode::where('user_id', $user->id)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        // Генерируем новый код
        $code = $this->generateCode();
        $expiresAt = now()->addSeconds(self::DEFAULT_TTL_SECONDS);

        $linkCode = LinkCode::create([
            'user_id' => $user->id,
            'code' => $code,
            'expires_at' => $expiresAt,
        ]);

        \Log::info('Link code generated', [
            'user_id' => $user->id,
            'code' => $code,
            'code_id' => $linkCode->id,
            'expires_at' => $expiresAt->toIso8601String(),
            'invalidated_previous' => $invalidated,
        ]);

        // Ставим локальный cooldown
        Cache::put($cooldownKey, true, self::GENERATE_COOLDOWN_SECONDS);

        return response()->json([
            'code' => $code,
            'expires_at' => $expiresAt->toIso8601String(),
            'ttl_seconds' => self::DEFAULT_TTL_SECONDS,
            'poll_interval_seconds' => self::DEFAULT_POLL_INTERVAL,
        ]);
    }

    /**
     * POST /api/device/auth/link
     * Вход по коду с часов
     */
    public function redeem(Request $request)
    {
        // Логируем входящий запрос для отладки
        \Log::info('Link code redeem attempt', [
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'body' => $request->all(),
            'raw_body' => $request->getContent(),
        ]);

        try {
            $validated = $request->validate([
                'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
                'device_type' => ['nullable', 'string', Rule::in(['wear', 'phone'])],
            ]);
            
            // Дефолтное значение device_type для обратной совместимости
            if (empty($validated['device_type'])) {
                $validated['device_type'] = 'wear';
                \Log::info('Link code device_type set to default', [
                    'code' => $validated['code'],
                    'device_type' => 'wear',
                ]);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::warning('Link code validation failed', [
                'errors' => $e->errors(),
                'input' => $request->all(),
                'raw_body' => $request->getContent(),
            ]);
            return response()->json([
                'error' => 'validation_failed',
                'message' => 'Invalid request data',
                'errors' => $e->errors(),
            ], 422);
        }

        // Проверяем throttle после валидации
        $throttleResult = $this->throttleRedeem($request);
        if ($throttleResult) {
            return $throttleResult;
        }

        // Нормализуем код (убираем пробелы, приводим к строке)
        $codeValue = trim((string) $validated['code']);
        if (strlen($codeValue) !== 6 || !ctype_digit($codeValue)) {
            \Log::warning('Link code format invalid', [
                'code' => $codeValue,
                'length' => strlen($codeValue),
            ]);
            return response()->json(['error' => 'code_invalid', 'message' => 'Code must be 6 digits'], 400);
        }

        $code = LinkCode::where('code', $codeValue)->first();

        \Log::info('Link code lookup', [
            'code' => $codeValue,
            'found' => $code !== null,
            'code_id' => $code?->id,
            'user_id' => $code?->user_id,
            'used_at' => $code?->used_at?->toIso8601String(),
            'expires_at' => $code?->expires_at?->toIso8601String(),
            'is_expired' => $code && $code->expires_at && $code->expires_at->isPast(),
        ]);

        if (!$code) {
            return response()->json(['error' => 'code_invalid', 'message' => 'Code not found'], 400);
        }

        if ($code->used_at) {
            \Log::warning('Link code already used', [
                'code_id' => $code->id,
                'used_at' => $code->used_at->toIso8601String(),
                'used_device_type' => $code->used_device_type,
            ]);
            return response()->json(['error' => 'code_used', 'message' => 'Code has already been used'], 400);
        }

        if ($code->expires_at && $code->expires_at->isPast()) {
            \Log::warning('Link code expired', [
                'code_id' => $code->id,
                'expires_at' => $code->expires_at->toIso8601String(),
            ]);
            return response()->json(['error' => 'code_expired', 'message' => 'Code has expired'], 400);
        }

        // Если код не привязан к пользователю (user_id = null), это публичный код
        // Пользователь должен быть авторизован на сайте, чтобы использовать код
        $user = $code->user;
        
        // Если код не привязан к пользователю, проверяем, авторизован ли пользователь на сайте
        if (!$user) {
            // Проверяем токен вручную, так как маршрут публичный
            $authUser = null;
            
            // Проверяем токен из заголовка Authorization
            $authHeader = $request->header('Authorization');
            $token = null;
            
            if ($authHeader && preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
                $token = $matches[1];
            }
            
            // Если токен не найден в Authorization, пробуем bearerToken()
            if (!$token) {
                $token = $request->bearerToken();
            }
            
            \Log::info('Link code redeem: checking authentication', [
                'code_id' => $code->id,
                'has_auth_header' => !empty($authHeader),
                'has_token' => !empty($token),
                'token_preview' => $token ? substr($token, 0, 20) . '...' : null,
                'all_headers' => $request->headers->all(),
            ]);
            
            if ($token) {
                // Пытаемся найти пользователя по токену
                try {
                    $personalAccessToken = \Laravel\Sanctum\PersonalAccessToken::findToken($token);
                    if ($personalAccessToken) {
                        $authUser = $personalAccessToken->tokenable;
                        \Log::info('Link code redeem: found user by token', [
                            'code_id' => $code->id,
                            'user_id' => $authUser?->id,
                        ]);
                    }
                } catch (\Exception $e) {
                    \Log::warning('Link code redeem: error finding token', [
                        'code_id' => $code->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
            
            // Если токен не найден, пробуем через стандартный метод (на случай, если middleware все же работает)
            if (!$authUser) {
                $authUser = $request->user();
            }
            
            if (!$authUser) {
                \Log::warning('Link code has no user and request is not authenticated', [
                    'code_id' => $code->id,
                    'ip' => $request->ip(),
                    'has_token' => !empty($token),
                    'token_preview' => $token ? substr($token, 0, 20) . '...' : null,
                    'auth_header' => $authHeader,
                ]);
                // Возвращаем ошибку, которая не останавливает polling на часах
                return response()->json([
                    'error' => 'code_not_used',
                    'message' => 'Code is waiting for activation on website',
                    'waiting' => true,
                ], 400);
            }
            
            // Привязываем код к авторизованному пользователю
            $code->user_id = $authUser->id;
            $code->save(); // Сохраняем привязку перед использованием
            $user = $authUser;
            
            \Log::info('Link code linked to authenticated user', [
                'code_id' => $code->id,
                'user_id' => $authUser->id,
                'token_preview' => $token ? substr($token, 0, 20) . '...' : null,
            ]);
        }

        // Помечаем как использованный
        $code->used_at = now();
        $code->used_device_type = $validated['device_type'];
        $code->used_ip = $request->ip();
        $code->save();

        // Инвалидируем остальные активные коды этого пользователя
        LinkCode::where('user_id', $user->id)
            ->where('id', '!=', $code->id)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        $token = $user->createToken('auth_token')->plainTextToken;

        // Регистрируем устройство в БД
        \Log::info('Calling registerDevice', [
            'user_id' => $user->id,
            'device_type' => $validated['device_type'],
        ]);
        $this->registerDevice($user->id, $request, $validated['device_type']);

        // Лог для отслеживания входов с часов
        \Log::info('Link code login success', [
            'user_id' => $user->id,
            'device_type' => $validated['device_type'],
            'ip' => $request->ip(),
            'code_id' => $code->id,
        ]);

        return response()->json([
            'access_token' => $token,
            'refresh_token' => null,
            'expires_in' => null,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->getRoleNames(),
                'primary_role' => $user->primary_role,
                'verified' => (bool) $user->email_verified_at,
                'email_verified' => (bool) $user->email_verified_at,
                'onboarding_completed' => $user->onboarding_completed,
            ],
        ]);
    }

    /**
     * GET /api/device/auth/link/test
     * Тестовый endpoint для проверки работоспособности
     */
    public function test(Request $request)
    {
        return response()->json([
            'status' => 'ok',
            'message' => 'Link code endpoint is working',
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * GET /api/device/auth/link/check
     * Проверка статуса кода для polling с часов
     * Возвращает статус кода без его использования
     * 
     * Query параметры:
     * - code: 6-значный код
     * 
     * Возвращает:
     * - Если код использован (used_at != null) и привязан к пользователю:
     *   { "used": true, "token": "...", "user": {...} }
     * - Если код не использован (user_id = null):
     *   400 с ошибкой "code_not_used" (не останавливает polling)
     * - Если код не существует:
     *   400 с ошибкой "code_invalid"
     * - Если код истек:
     *   400 с ошибкой "code_expired"
     * - Если код уже использован:
     *   400 с ошибкой "code_used"
     */
    public function check(Request $request)
    {
        $code = $request->query('code');
        
        if (!$code || strlen($code) !== 6 || !ctype_digit($code)) {
            return response()->json([
                'error' => 'code_invalid',
                'message' => 'Invalid code format'
            ], 400);
        }

        $linkCode = LinkCode::where('code', $code)->first();

        if (!$linkCode) {
            \Log::info('Link code check: code not found', [
                'code' => $code,
                'ip' => $request->ip(),
            ]);
            return response()->json([
                'error' => 'code_invalid',
                'message' => 'Code not found'
            ], 400);
        }

        // Проверяем истечение срока действия
        if ($linkCode->expires_at && $linkCode->expires_at->isPast()) {
            \Log::info('Link code check: code expired', [
                'code_id' => $linkCode->id,
                'expires_at' => $linkCode->expires_at->toIso8601String(),
            ]);
            return response()->json([
                'error' => 'code_expired',
                'message' => 'Code has expired'
            ], 400);
        }

        // Если код уже использован
        if ($linkCode->used_at) {
            // Если код использован и привязан к пользователю, возвращаем токен
            if ($linkCode->user_id) {
                $user = $linkCode->user;
                if ($user) {
                    $token = $user->createToken('auth_token')->plainTextToken;
                    
                    \Log::info('Link code check: code used, returning token', [
                        'code_id' => $linkCode->id,
                        'user_id' => $user->id,
                    ]);
                    
                    return response()->json([
                        'used' => true,
                        'access_token' => $token, // Для совместимости с клиентом
                        'token' => $token, // Для обратной совместимости
                        'user' => [
                            'id' => $user->id,
                            'name' => $user->name,
                            'email' => $user->email,
                            'roles' => $user->getRoleNames(),
                            'primary_role' => $user->primary_role,
                            'verified' => (bool) $user->email_verified_at,
                            'email_verified' => (bool) $user->email_verified_at,
                            'onboarding_completed' => $user->onboarding_completed,
                        ],
                    ]);
                }
            }
            
            // Код использован, но пользователь не найден
            return response()->json([
                'error' => 'code_used',
                'message' => 'Code has already been used'
            ], 400);
        }

        // Если код не использован и не привязан к пользователю (user_id = null)
        // Возвращаем специальную ошибку, которая не останавливает polling
        if (!$linkCode->user_id) {
            \Log::info('Link code check: code not used yet (waiting for activation)', [
                'code_id' => $linkCode->id,
                'ip' => $request->ip(),
            ]);
            return response()->json([
                'error' => 'code_not_used',
                'message' => 'Code is waiting for activation on website',
                'waiting' => true,
            ], 400);
        }

        // Если код не использован, но привязан к пользователю (не должно происходить в нормальном flow)
        // Возвращаем, что код еще не использован
        return response()->json([
            'error' => 'code_not_used',
            'message' => 'Code is waiting for activation',
            'waiting' => true,
        ], 400);
    }

    /**
     * POST /api/device/auth/link-code
     * Публичная генерация одноразового кода (без авторизации)
     * Rate limiting по IP: 1 запрос в 15 секунд
     */
    public function generatePublic(Request $request)
    {
        // Rate limiting по IP
        $ip = $request->ip() ?? 'unknown';
        $cooldownKey = "link-code-generate-public:{$ip}";
        
        if (Cache::has($cooldownKey)) {
            \Log::warning('Link code public generation rate limit exceeded', [
                'ip' => $ip,
                'key' => $cooldownKey,
            ]);
            return response()->json([
                'error' => 'too_many_attempts',
                'message' => 'Слишком много попыток. Подождите 15 секунд.',
            ], 429);
        }

        // Генерируем новый код
        $code = $this->generateCode();
        $expiresAt = now()->addSeconds(self::DEFAULT_TTL_SECONDS);

        // Создаем код без привязки к пользователю (user_id = null)
        // Пользователь будет привязан при использовании кода на сайте
        $linkCode = LinkCode::create([
            'user_id' => null, // Будет установлен при использовании кода
            'code' => $code,
            'expires_at' => $expiresAt,
        ]);

        \Log::info('Link code generated (public)', [
            'ip' => $ip,
            'code' => $code,
            'code_id' => $linkCode->id,
            'expires_at' => $expiresAt->toIso8601String(),
            'user_agent' => $request->userAgent(),
        ]);

        // Ставим cooldown по IP
        Cache::put($cooldownKey, true, self::GENERATE_COOLDOWN_SECONDS);

        return response()->json([
            'code' => $code,
            'expires_at' => $expiresAt->toIso8601String(),
            'ttl_seconds' => self::DEFAULT_TTL_SECONDS,
            'poll_interval_seconds' => 2, // Для polling на часах
        ]);
    }

    private function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function throttleRedeem(Request $request)
    {
        $key = 'link-code-redeem:' . ($request->ip() ?? 'unknown');
        $maxAttempts = 20; // анти-брутфорс
        $decaySeconds = 60;

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            \Log::warning('Link code redeem rate limit exceeded', [
                'ip' => $request->ip(),
                'key' => $key,
            ]);
            return response()->json(['error' => 'too_many_attempts', 'message' => 'Too many attempts, please try again later'], 429);
        }

        RateLimiter::hit($key, $decaySeconds);
        return null;
    }

    /**
     * Регистрирует или обновляет информацию об устройстве в БД
     */
    private function registerDevice(int $userId, Request $request, string $deviceType): void
    {
        try {
            // Извлекаем информацию об устройстве из заголовков
            // Laravel автоматически нормализует заголовки (X-Device-Model -> x-device-model)
            $deviceModel = $request->header('X-Device-Model') 
                ?: $request->header('x-device-model');
            $deviceOsVersion = $request->header('X-Device-Os-Version') 
                ?: $request->header('x-device-os-version');
            $deviceSdk = $request->header('X-Device-Sdk') 
                ?: $request->header('x-device-sdk');
            
            // Если данные Unknown или пустые, не сохраняем устройство - нужно получить реальные данные
            // SDK обязателен для определения совместимости циферблатов
            if (empty($deviceSdk)) {
                \Log::warning('Device registration skipped: SDK is required but not provided', [
                    'user_id' => $userId,
                    'device_type' => $deviceType,
                    'device_model' => $deviceModel,
                    'device_os_version' => $deviceOsVersion,
                ]);
                return; // Не сохраняем устройство без SDK
            }
            
            // Если модель или версия ОС Unknown, логируем, но все равно сохраняем (SDK есть)
            $isModelUnknown = empty($deviceModel) || strtolower($deviceModel) === 'unknown';
            $isOsVersionUnknown = empty($deviceOsVersion) || strtolower($deviceOsVersion) === 'unknown';
            
            if ($isModelUnknown || $isOsVersionUnknown) {
                \Log::warning('Device registration with Unknown data - will retry later', [
                    'user_id' => $userId,
                    'device_type' => $deviceType,
                    'device_model' => $deviceModel,
                    'device_os_version' => $deviceOsVersion,
                    'device_sdk' => $deviceSdk,
                ]);
                // Продолжаем регистрацию, но с пометкой, что данные неполные
            }
            
            // Используем дефолтные значения только если заголовки вообще не пришли
            $deviceModel = $deviceModel ?: 'Unknown';
            $deviceOsVersion = $deviceOsVersion ?: 'Unknown';

            // Логируем для отладки
            \Log::info('Registering device', [
                'user_id' => $userId,
                'device_type' => $deviceType,
                'device_model' => $deviceModel,
                'device_os_version' => $deviceOsVersion,
                'device_sdk' => $deviceSdk,
                'all_headers' => $request->headers->all(),
            ]);

            // Ищем существующее устройство по user_id и device_type
            // Если есть device_model, используем его для более точного поиска
            $query = UserDevice::where('user_id', $userId)
                ->where('device_type', $deviceType);
            
            if (!empty($deviceModel)) {
                $query->where('device_model', $deviceModel);
            }
            
            $device = $query->first();

            $now = now();

            if ($device) {
                // Обновляем существующее устройство
                // Всегда обновляем, даже если значения дефолтные (чтобы не было NULL)
                $device->device_model = $deviceModel;
                $device->device_os_version = $deviceOsVersion;
                if (!empty($deviceSdk)) {
                    $device->device_sdk = (int) $deviceSdk;
                }
                $device->last_seen_at = $now;
                $device->save();

                \Log::info('Device updated', [
                    'user_id' => $userId,
                    'device_id' => $device->id,
                    'device_type' => $deviceType,
                    'device_model' => $deviceModel,
                ]);
            } else {
                // Создаем новое устройство
                try {
                    $device = UserDevice::create([
                        'user_id' => $userId,
                        'device_type' => $deviceType,
                        'device_model' => $deviceModel, // Уже не может быть null (дефолт "Unknown")
                        'device_os_version' => $deviceOsVersion, // Уже не может быть null (дефолт "Unknown")
                        'device_sdk' => $deviceSdk ? (int) $deviceSdk : null, // SDK может быть null, если не передан
                        'first_seen_at' => $now,
                        'last_seen_at' => $now,
                    ]);

                    \Log::info('Device registered', [
                        'user_id' => $userId,
                        'device_id' => $device->id,
                        'device_type' => $deviceType,
                        'device_model' => $deviceModel,
                    ]);
                } catch (\Illuminate\Database\QueryException $e) {
                    // Если устройство уже существует (нарушение уникальности), пытаемся найти и обновить
                    if ($e->getCode() == 23000) { // SQLSTATE[23000]: Integrity constraint violation
                        \Log::warning('Device already exists, trying to update', [
                            'user_id' => $userId,
                            'device_type' => $deviceType,
                            'error' => $e->getMessage(),
                        ]);
                        
                        // Пытаемся найти устройство еще раз
                        $device = UserDevice::where('user_id', $userId)
                            ->where('device_type', $deviceType)
                            ->first();
                        
                        if ($device) {
                            // Всегда обновляем, даже если значения дефолтные
                            $device->device_model = $deviceModel;
                            $device->device_os_version = $deviceOsVersion;
                            if (!empty($deviceSdk)) {
                                $device->device_sdk = (int) $deviceSdk;
                            }
                            $device->last_seen_at = $now;
                            $device->save();
                            
                            \Log::info('Device updated after duplicate key error', [
                                'user_id' => $userId,
                                'device_id' => $device->id,
                            ]);
                        }
                    } else {
                        throw $e; // Пробрасываем другие ошибки
                    }
                }
            }
        } catch (\Exception $e) {
            // Логируем ошибку, но не прерываем процесс авторизации
            \Log::error('Failed to register device', [
                'user_id' => $userId,
                'device_type' => $deviceType,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }
}

