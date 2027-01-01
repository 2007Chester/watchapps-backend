<?php

namespace App\Http\Controllers;

use App\Mail\ResetPassword;
use App\Models\BonusProgramSetting;
use App\Models\EmailVerificationToken;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserRole;
use App\Services\BonusService;
use App\Services\EmailVerificationService;
use App\Support\WatchfaceLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    public function __construct(
        private EmailVerificationService $emailVerificationService,
    ) {}

    /**
     * Регистрация: создаём пользователя или добавляем новую роль.
     */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:6'],
            'password_confirmation' => ['required', 'same:password'],
            'role' => ['required', Rule::in(['user', 'developer', 'admin'])],
            // Временно необязательно: старые клиенты без поля страны до выхода обновления приложения
            'country_code' => $this->countryCodeRules(required: false),
        ], [
            'country_code.required' => 'Укажите страну.',
        ]);

        $role = $validated['role'];
        $countryCode = WatchfaceLocale::normalizeCountry($validated['country_code'] ?? null);

        // Нормализуем email: приводим к нижнему регистру и убираем пробелы
        $email = strtolower(trim($validated['email']));

        // Ищем пользователя по email
        $user = User::where('email', $email)->first();

        if (! $user) {
            // Создаём нового пользователя
            $user = User::create([
                'name' => $validated['name'],
                'email' => $email,
                'password' => Hash::make($validated['password']),
                'country_code' => $countryCode,
                'registration_bonus_eligible' => true,
            ]);
        } else {
            // Проверяем, есть ли уже эта роль
            $roleExists = UserRole::where('user_id', $user->id)
                ->where('role', $role)
                ->exists();

            if ($roleExists) {
                return response()->json([
                    'message' => 'Эта роль уже привязана к аккаунту.',
                ], 422);
            }

            // Если пользователь существует с другой ролью, возвращаем специальный ответ
            // для подтверждения добавления роли
            $existingRoles = $user->getRoleNames();
            $roleNames = [
                'user' => 'пользователя',
                'developer' => 'разработчика',
                'admin' => 'администратора',
            ];

            return response()->json([
                'requires_confirmation' => true,
                'message' => "Вы хотите создать аккаунт {$roleNames[$role]} с этим же email?",
                'existing_roles' => $existingRoles,
                'new_role' => $role,
                'email' => $email,
            ], 200);
        }

        // Если дошли сюда, значит пользователь новый - продолжаем создание

        // ДОБАВЛЯЕМ НОВУЮ РОЛЬ
        $newRole = UserRole::create([
            'user_id' => $user->id,
            'role' => $role,
        ]);

        if (! $newRole) {
            return response()->json([
                'message' => 'Ошибка при сохранении роли.',
            ], 500);
        }

        // Создаём токен
        $token = $user->createToken('auth_token')->plainTextToken;

        // Отправляем письмо для подтверждения email, если email не подтверждён
        $verificationResult = [
            'sent' => true,
            'message' => null,
            'error_code' => null,
        ];
        if (! $user->email_verified_at) {
            $verificationResult = $this->emailVerificationService->send(
                $user,
                $this->getBaseUrl($request),
                enforceCooldown: false
            );
        }

        $registrationBonusMeta = $this->resolveRegistrationBonusMeta($user);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->getRoleNames(),
                'primary_role' => $user->primary_role,
                'verified' => (bool) $user->email_verified_at,
                'email_verified' => (bool) $user->email_verified_at,
                'country_code' => $user->country_code,
                'can_get_registration_bonus_after_email_verification' => $registrationBonusMeta['eligible'],
                'registration_bonus_points' => $registrationBonusMeta['points'],
            ],
            'token' => $token,
            'verification_email_sent' => $verificationResult['sent'],
            'verification_email_message' => $verificationResult['sent'] ? null : $verificationResult['message'],
            'verification_email_error_code' => $verificationResult['error_code'],
        ], 201);
    }

    /**
     * Логин
     */
    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        // Нормализуем email: приводим к нижнему регистру и убираем пробелы
        $email = strtolower(trim($validated['email']));

        $user = User::where('email', $email)->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'message' => 'Неверный email или пароль.',
            ], 401);
        }

        if ($user->banned_at) {
            return response()->json([
                'message' => 'Ваш аккаунт заблокирован. Обратитесь в поддержку.',
            ], 403);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        // Регистрируем устройство: заголовок X-Device-Type или phone для Android-приложения
        $deviceType = $request->header('X-Device-Type') ?: $request->header('x-device-type');
        if (! $deviceType) {
            $clientPackage = (string) ($request->header('X-Client-Package') ?: $request->header('x-client-package') ?: '');
            if (str_contains($clientPackage, 'com.watchapps.app')) {
                $deviceType = 'phone';
            }
        }
        if ($deviceType && in_array($deviceType, ['phone', 'wear'], true)) {
            try {
                $this->registerDevice($user->id, $request, $deviceType);
            } catch (\Throwable $e) {
                \Log::warning('Device registration failed during login', [
                    'user_id' => $user->id,
                    'device_type' => $deviceType,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $registrationBonusMeta = $this->resolveRegistrationBonusMeta($user);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->getRoleNames(),
                'primary_role' => $user->primary_role,
                'verified' => (bool) $user->email_verified_at,
                'email_verified' => (bool) $user->email_verified_at,
                'country_code' => $user->country_code,
                'onboarding_completed' => $user->onboarding_completed,
                'developer_request_status' => $user->developer_request_status,
                'developer_verified_by_admin' => (bool) $user->developer_verified_by_admin,
                'can_get_registration_bonus_after_email_verification' => $registrationBonusMeta['eligible'],
                'registration_bonus_points' => $registrationBonusMeta['points'],
            ],
            'token' => $token,
        ]);
    }

    /**
     * Текущий пользователь
     */
    public function user(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Не авторизован'], 401);
        }

        // Получаем URL логотипа, если он есть
        $logoUrl = null;
        if ($user->logo) {
            $logoUrl = $this->getFileUrl($user->logo->filename);
        }

        // Проверяем, есть ли платежные данные
        $hasPaymentDetails = ! empty($user->payment_details) && is_array($user->payment_details) && count($user->payment_details) > 0;
        $canPublishPaidApps = $hasPaymentDetails
            && (bool) $user->payment_approved_by_admin
            && (bool) $user->developer_verified_by_admin
            && ! $user->developer_banned_at;

        $registrationBonusMeta = $this->resolveRegistrationBonusMeta($user);

        $vipPayload = app(\App\Services\VipSubscriptionService::class)->statusPayload($user);

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'country_code' => $user->country_code,
            'last_watch_frame_id' => $user->last_watch_frame_id,
            'roles' => $user->getRoleNames(),
            'primary_role' => $user->primary_role,
            'brand_name' => $user->brand_name,
            'logo_upload_id' => $user->logo_upload_id,
            'logo_url' => $logoUrl,
            'onboarding_completed' => $user->onboarding_completed,
            'verified' => (bool) $user->email_verified_at,
            'email_verified' => (bool) $user->email_verified_at,
            'can_get_registration_bonus_after_email_verification' => $registrationBonusMeta['eligible'],
            'registration_bonus_points' => $registrationBonusMeta['points'],
            'developer_verified_by_admin' => (bool) $user->developer_verified_by_admin,
            'developer_request_status' => $user->developer_request_status,
            'developer_request_submitted_at' => optional($user->developer_request_submitted_at)?->toIso8601String(),
            'developer_request_rejected_at' => optional($user->developer_request_rejected_at)?->toIso8601String(),
            'developer_request_next_available_at' => optional($user->developer_request_next_available_at)?->toIso8601String(),
            'portfolio_url' => $user->portfolio_url,
            'contact_email' => $user->contact_email,
            'telegram_username' => $user->telegram_username,
            'developer_banned_at' => optional($user->developer_banned_at)?->toIso8601String(),
            'developer_ban_reason' => $user->developer_ban_reason,
            'has_payment_details' => $hasPaymentDetails,
            'payment_approved_by_admin' => (bool) $user->payment_approved_by_admin,
            'can_publish_paid_apps' => $canPublishPaidApps,
            'is_vip' => $user->isVip(),
            'vip_expires_at' => $user->vip_expires_at?->toIso8601String(),
            'vip_status' => $vipPayload['vip_status'] ?? null,
            'vip_cancel_at_period_end' => (bool) ($vipPayload['vip_cancel_at_period_end'] ?? false),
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
            $baseUrl = $protocol.'://'.$host.($port && $port !== 80 && $port !== 443 ? ':'.$port : '');
        }

        return $baseUrl.'/storage/uploads/'.$filename;
    }

    /**
     * Logout
     */
    public function logout(Request $request)
    {
        if ($request->user() && $request->user()->currentAccessToken()) {
            $request->user()->currentAccessToken()->delete();
        }

        return response()->json(['message' => 'Logged out']);
    }

    /**
     * Подтверждение добавления роли к существующему аккаунту
     */
    public function confirmAddRole(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'role' => ['required', Rule::in(['user', 'developer', 'admin'])],
            'country_code' => $this->countryCodeRules(required: false),
        ], [
            'country_code.required' => 'Укажите страну.',
        ]);

        // Нормализуем email: приводим к нижнему регистру и убираем пробелы
        $email = strtolower(trim($validated['email']));

        $user = User::where('email', $email)->first();

        if (! $user) {
            return response()->json([
                'message' => 'Пользователь не найден.',
            ], 404);
        }

        // Проверяем пароль
        if (! Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'message' => 'Неверный пароль.',
                'errors' => [
                    'password' => ['Неверный пароль.'],
                ],
            ], 422);
        }

        // Проверяем, есть ли уже эта роль
        $roleExists = UserRole::where('user_id', $user->id)
            ->where('role', $validated['role'])
            ->exists();

        if ($roleExists) {
            return response()->json([
                'message' => 'Эта роль уже привязана к аккаунту.',
            ], 422);
        }

        $countryCode = isset($validated['country_code'])
            ? WatchfaceLocale::normalizeCountry($validated['country_code'])
            : WatchfaceLocale::normalizeCountry($user->country_code);

        if ($validated['role'] === 'developer' && ! WatchfaceLocale::isValidUserCountry($countryCode)) {
            return response()->json([
                'message' => 'Укажите страну.',
                'errors' => [
                    'country_code' => ['Укажите страну.'],
                ],
            ], 422);
        }

        if ($countryCode && $user->country_code !== $countryCode) {
            $user->country_code = $countryCode;
            $user->save();
        }

        // Добавляем роль
        $newRole = UserRole::create([
            'user_id' => $user->id,
            'role' => $validated['role'],
        ]);

        if (! $newRole) {
            return response()->json([
                'message' => 'Ошибка при сохранении роли.',
            ], 500);
        }

        // Создаём токен
        $token = $user->createToken('auth_token')->plainTextToken;

        // Отправляем письмо для подтверждения email, если email не подтверждён
        $verificationResult = [
            'sent' => true,
            'message' => null,
            'error_code' => null,
        ];
        if (! $user->email_verified_at) {
            $verificationResult = $this->emailVerificationService->send(
                $user,
                $this->getBaseUrl($request),
                enforceCooldown: false
            );
        }

        $registrationBonusMeta = $this->resolveRegistrationBonusMeta($user);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->getRoleNames(),
                'primary_role' => $user->primary_role,
                'verified' => (bool) $user->email_verified_at,
                'email_verified' => (bool) $user->email_verified_at,
                'country_code' => $user->country_code,
                'can_get_registration_bonus_after_email_verification' => $registrationBonusMeta['eligible'],
                'registration_bonus_points' => $registrationBonusMeta['points'],
            ],
            'token' => $token,
            'message' => 'Роль успешно добавлена к аккаунту.',
            'verification_email_sent' => $verificationResult['sent'],
            'verification_email_message' => $verificationResult['sent'] ? null : $verificationResult['message'],
            'verification_email_error_code' => $verificationResult['error_code'],
        ], 200);
    }

    /**
     * Обновление профиля пользователя (имя и email)
     */
    public function updateWatchPreview(Request $request)
    {
        $validated = $request->validate([
            'frame_id' => ['required', 'string', 'max:64', 'regex:/\A[a-zA-Z0-9_]+\z/'],
        ]);
        $user = $request->user();
        if ($user->last_watch_frame_id !== $validated['frame_id']) {
            $user->last_watch_frame_id = $validated['frame_id'];
            $user->save();
        }

        return response()->noContent();
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'country_code' => $this->countryCodeRules(required: false),
        ], [
            'name.string' => 'Имя должно быть строкой.',
            'name.max' => 'Имя не должно превышать 255 символов.',
            'email.email' => 'Email должен быть действительным адресом электронной почты.',
            'email.unique' => 'Этот email уже используется другим пользователем.',
            'country_code.required' => 'Укажите страну.',
        ]);

        $emailChanged = false;
        if (isset($validated['email'])) {
            // Нормализуем email: приводим к нижнему регистру и убираем пробелы
            $validated['email'] = strtolower(trim($validated['email']));
            if ($validated['email'] !== $user->email) {
                $emailChanged = true;
                // Сбрасываем верификацию email при изменении
                $user->email_verified_at = null;
                $user->registration_bonus_eligible = false;
            }
        }

        if (isset($validated['country_code'])) {
            $validated['country_code'] = WatchfaceLocale::normalizeCountry($validated['country_code']);
        }

        $user->update($validated);

        return response()->json([
            'message' => $emailChanged
                ? 'Профиль обновлён. Пожалуйста, подтвердите новый email адрес.'
                : 'Профиль успешно обновлён',
            'success' => true,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'country_code' => $user->country_code,
                'email_verified' => (bool) $user->email_verified_at,
            ],
        ]);
    }

    /**
     * Смена пароля пользователя
     */
    public function changePassword(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:6'],
            'new_password_confirmation' => ['required', 'string', 'same:new_password'],
        ], [
            'current_password.required' => 'Текущий пароль обязателен для заполнения.',
            'new_password.required' => 'Новый пароль обязателен для заполнения.',
            'new_password.min' => 'Новый пароль должен содержать минимум 6 символов.',
            'new_password_confirmation.required' => 'Подтверждение пароля обязательно для заполнения.',
            'new_password_confirmation.same' => 'Подтверждение пароля не совпадает с новым паролем.',
        ]);

        // Проверяем текущий пароль
        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'message' => 'Неверный текущий пароль.',
                'errors' => [
                    'current_password' => ['Неверный текущий пароль.'],
                ],
            ], 422);
        }

        // Проверяем, что новый пароль отличается от текущего
        if (Hash::check($validated['new_password'], $user->password)) {
            return response()->json([
                'message' => 'Новый пароль должен отличаться от текущего.',
                'errors' => [
                    'new_password' => ['Новый пароль должен отличаться от текущего.'],
                ],
            ], 422);
        }

        // Обновляем пароль
        $user->password = Hash::make($validated['new_password']);
        $user->save();

        return response()->json([
            'message' => 'Пароль успешно изменён',
            'success' => true,
        ]);
    }

    /**
     * Удаление аккаунта пользователя
     */
    public function deleteAccount(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        // Удаляем все токены пользователя
        $user->tokens()->delete();

        // Удаляем все связанные данные пользователя
        // Роли удалятся автоматически благодаря onDelete('cascade')
        // Email verification tokens
        \App\Models\EmailVerificationToken::where('user_id', $user->id)->delete();

        // Удаляем пользователя
        $user->delete();

        return response()->json([
            'message' => 'Аккаунт успешно удалён',
            'success' => true,
        ]);
    }

    /**
     * Проверка email
     */
    public function checkEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'role' => ['required', Rule::in(['user', 'developer', 'admin'])],
        ]);

        // Нормализуем email: приводим к нижнему регистру и убираем пробелы
        $email = strtolower(trim($request->email));
        $role = $request->role;

        $user = User::where('email', $email)->first();

        if (! $user) {
            return response()->json([
                'exists' => false,
                'exists_other' => false,
            ]);
        }

        $hasSameRole = UserRole::where('user_id', $user->id)
            ->where('role', $role)
            ->exists();

        if ($hasSameRole) {
            return response()->json([
                'exists' => true,
                'exists_other' => false,
            ]);
        }

        return response()->json([
            'exists' => false,
            'exists_other' => true,
        ]);
    }

    public function sendVerification(Request $request)
    {
        $user = $request->user();

        $result = $this->emailVerificationService->send($user, $this->getBaseUrl($request));

        if (! $result['sent']) {
            return response()->json([
                'message' => $result['message'],
                'success' => false,
                'error_code' => $result['error_code'],
            ], $result['http_status']);
        }

        $registrationBonusMeta = $this->resolveRegistrationBonusMeta($user);
        $message = $result['message'];
        if ($registrationBonusMeta['eligible'] && $registrationBonusMeta['points'] > 0) {
            $message .= ' Подтвердите email и получите '.$registrationBonusMeta['points'].' бонусных баллов.';
        }

        return response()->json([
            'message' => $message,
            'success' => true,
        ]);
    }

    /**
     * Получить базовый URL для фронтенда
     */
    private function getBaseUrl(Request $request): string
    {
        $host = $request->header('X-Forwarded-Host')
            ?: $request->header('Host')
            ?: $request->getHost();

        $origin = $request->header('Origin') ?: $request->header('Referer');
        if ($origin) {
            $parsed = parse_url($origin);
            if (isset($parsed['host'])) {
                $host = $parsed['host'];
            }
        }

        $protocol = 'https';
        if ($request->header('X-Forwarded-Proto') === 'https' ||
            $request->isSecure() ||
            str_contains($host, 'watchapps.ru')) {
            $protocol = 'https';
        } elseif ($request->header('X-Forwarded-Proto') === 'http') {
            $protocol = 'http';
        }

        if (str_contains($host, 'dev.watchapps.ru')) {
            return 'https://dev.watchapps.ru';
        } elseif (str_contains($host, 'watchapps.ru')) {
            return 'https://watchapps.ru';
        } else {
            $port = $request->getPort();

            return $protocol.'://'.$host.($port && $port !== 80 && $port !== 443 ? ':'.$port : '');
        }
    }

    public function verifyEmail(Request $request, $token)
    {
        $wantsJson = $request->expectsJson()
            || str_contains((string) $request->header('Accept', ''), 'application/json');

        $respond = function (string $status, string $code, int $httpStatus = 200, ?string $redirectUrl = null) use ($request, $wantsJson) {
            if ($wantsJson) {
                $payload = [
                    'status' => $status,
                    'code' => $code,
                ];
                if ($redirectUrl !== null) {
                    $payload['redirect'] = $redirectUrl;
                }

                return response()->json($payload, $httpStatus);
            }

            $baseUrl = $this->getBaseUrl($request);
            if ($status === 'success') {
                $query = $code === 'already_verified'
                    ? 'success=already_verified'
                    : 'success=true&redirect='.urlencode((string) $redirectUrl);

                return redirect("{$baseUrl}/verify-email?{$query}");
            }

            return redirect("{$baseUrl}/verify-email?error={$code}");
        };

        $record = EmailVerificationToken::where('token', $token)->first();

        if (! $record) {
            return $respond('error', 'invalid_token', 400);
        }

        // Проверяем, не истек ли токен (24 часа)
        if ($record->created_at) {
            // Преобразуем в Carbon, если это строка
            $createdAt = is_string($record->created_at)
                ? \Carbon\Carbon::parse($record->created_at)
                : $record->created_at;

            $expiresAt = $createdAt->copy()->addHours(24);
            if ($expiresAt->isPast()) {
                $record->delete();

                return $respond('error', 'expired_token', 400);
            }
        }

        $user = $record->user;

        // Если email уже подтверждён
        if ($user->email_verified_at) {
            $record->delete();

            return $respond('success', 'already_verified', 200);
        }

        // Подтверждаем email
        $user->email_verified_at = now();
        $user->save();

        $registrationBonusMeta = $this->resolveRegistrationBonusMeta($user);
        $registrationBonusPoints = (int) $registrationBonusMeta['points'];
        if ($registrationBonusMeta['eligible'] && $registrationBonusPoints > 0) {
            try {
                app(BonusService::class)->applyRegistrationBonus(
                    (int) $user->id,
                    $registrationBonusPoints,
                    sprintf('registration-email-verified:%d', $user->id),
                    [
                        'source' => 'email_verification',
                    ]
                );
                $user->registration_bonus_awarded_at = now();
                $user->registration_bonus_eligible = false;
                $user->save();
            } catch (\Throwable $e) {
                \Log::error('Failed to apply registration bonus after email verification', [
                    'user_id' => (int) $user->id,
                    'registration_bonus_points' => $registrationBonusPoints,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $record->delete();

        $baseUrl = $this->getBaseUrl($request);
        $isDev = str_contains($baseUrl, 'dev.watchapps.ru');
        $isDeveloper = in_array('developer', $user->getRoleNames(), true);
        $redirectUrl = $isDev
            ? ($isDeveloper ? "{$baseUrl}/dev/onboarding" : "{$baseUrl}/dev/dashboard")
            : "{$baseUrl}/";

        return $respond('success', 'verified', 200, $redirectUrl);
    }

    /**
     * Запрос на восстановление пароля
     */
    public function forgotPassword(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        // Нормализуем email: приводим к нижнему регистру и убираем пробелы
        $email = strtolower(trim($validated['email']));

        $user = User::where('email', $email)->first();

        if (! $user) {
            // Для безопасности не сообщаем, что пользователь не найден
            return response()->json([
                'message' => 'Если email существует, на него будет отправлена ссылка для восстановления пароля.',
            ]);
        }

        // Генерируем токен восстановления
        $token = Str::random(64);

        // Сохраняем токен в таблицу password_reset_tokens
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => Hash::make($token),
                'created_at' => now(),
            ]
        );

        // Определяем базовый URL для ссылки восстановления
        $baseUrl = $this->getBaseUrl($request);

        // Определяем, какой домен используется (dev или main)
        $isDev = str_contains($baseUrl, 'dev.watchapps.ru');
        $resetPath = $isDev ? '/dev/reset-password' : '/reset-password';

        // Формируем ссылку для восстановления
        $resetLink = "{$baseUrl}{$resetPath}?token={$token}&email=".urlencode($user->email);

        // Отправляем email
        Mail::to($user->email)->send(new ResetPassword($resetLink));

        return response()->json([
            'message' => 'Если email существует, на него будет отправлена ссылка для восстановления пароля.',
        ]);
    }

    /**
     * Сброс пароля по токену
     */
    public function resetPassword(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:6'],
            'password_confirmation' => ['required', 'same:password'],
        ]);

        // Нормализуем email: приводим к нижнему регистру и убираем пробелы
        $email = strtolower(trim($validated['email']));

        // Ищем запись о восстановлении пароля
        $record = DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();

        if (! $record) {
            return response()->json([
                'message' => 'Неверный или истекший токен восстановления.',
            ], 400);
        }

        // Проверяем, не истек ли токен (60 минут)
        if (now()->diffInMinutes($record->created_at) > 60) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();

            return response()->json([
                'message' => 'Токен восстановления истек. Запросите новую ссылку.',
            ], 400);
        }

        // Проверяем токен
        if (! Hash::check($validated['token'], $record->token)) {
            return response()->json([
                'message' => 'Неверный токен восстановления.',
            ], 400);
        }

        // Обновляем пароль
        $user = User::where('email', $email)->first();
        if (! $user) {
            return response()->json([
                'message' => 'Пользователь не найден.',
            ], 404);
        }

        $user->password = Hash::make($validated['password']);
        $user->save();

        // Удаляем использованный токен
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return response()->json([
            'message' => 'Пароль успешно изменен.',
        ]);
    }

    /**
     * Получить настройки уведомлений пользователя
     * GET /api/auth/notification-settings
     */
    public function getNotificationSettings(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $isDeveloper = $user->hasAnyRole(['developer', 'admin']);

        return response()->json([
            'notification_subscription_method' => $user->notification_subscription_method ?? 'email',
            'receive_marketing_emails' => $user->email_marketing_opted_out_at === null,
            'notify_showcase_engagement' => (bool) ($user->notify_showcase_engagement ?? true),
            'notify_watchface_showcase' => (bool) ($user->notify_watchface_showcase ?? true),
            'is_developer' => $isDeveloper,
        ]);
    }

    /**
     * Обновить настройки уведомлений пользователя
     * PUT /api/auth/notification-settings
     */
    public function updateNotificationSettings(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $isDeveloper = $user->hasAnyRole(['developer', 'admin']);

        $validated = $request->validate([
            'notification_subscription_method' => ['required', 'string', Rule::in(['email', 'push', 'both'])],
            'receive_marketing_emails' => ['sometimes', 'boolean'],
            'notify_showcase_engagement' => ['sometimes', 'boolean'],
            'notify_watchface_showcase' => ['sometimes', 'boolean'],
        ], [
            'notification_subscription_method.required' => 'Необходимо выбрать способ получения уведомлений.',
            'notification_subscription_method.in' => 'Недопустимый способ получения уведомлений.',
        ]);

        $user->notification_subscription_method = $validated['notification_subscription_method'];

        if (array_key_exists('receive_marketing_emails', $validated)) {
            $user->email_marketing_opted_out_at = $validated['receive_marketing_emails']
                ? null
                : ($user->email_marketing_opted_out_at ?? now());
        }

        if (array_key_exists('notify_showcase_engagement', $validated)) {
            $user->notify_showcase_engagement = (bool) $validated['notify_showcase_engagement'];
        }

        if ($isDeveloper && array_key_exists('notify_watchface_showcase', $validated)) {
            $user->notify_watchface_showcase = (bool) $validated['notify_watchface_showcase'];
        }

        $user->save();

        return response()->json([
            'message' => 'Настройки уведомлений успешно обновлены',
            'success' => true,
            'notification_subscription_method' => $user->notification_subscription_method,
            'receive_marketing_emails' => $user->email_marketing_opted_out_at === null,
            'notify_showcase_engagement' => (bool) ($user->notify_showcase_engagement ?? true),
            'notify_watchface_showcase' => (bool) ($user->notify_watchface_showcase ?? true),
            'is_developer' => $isDeveloper,
        ]);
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
                ?: $request->header('x-device-model')
                ?: $request->input('device_model')
                ?: $request->input('device.model');
            $deviceOsVersion = $request->header('X-Device-Os-Version')
                ?: $request->header('x-device-os-version')
                ?: $request->input('device_os_version')
                ?: $request->input('device.os_version');
            $deviceSdk = $request->header('X-Device-Sdk')
                ?: $request->header('x-device-sdk')
                ?: $request->input('device_sdk')
                ?: $request->input('device.sdk');
            $pushToken = $request->header('X-Push-Token')
                ?: $request->header('x-push-token')
                ?: $request->input('push_token')
                ?: $request->input('device.push_token');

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

            if (! empty($deviceModel)) {
                $query->where('device_model', $deviceModel);
            }

            $device = $query->first();

            $now = now();

            if ($device) {
                // Обновляем существующее устройство
                // Всегда обновляем, даже если значения дефолтные (чтобы не было NULL)
                $device->device_model = $deviceModel;
                $device->device_os_version = $deviceOsVersion;
                if (! empty($deviceSdk)) {
                    $device->device_sdk = (int) $deviceSdk;
                }
                if (! empty($pushToken)) {
                    $device->push_token = $pushToken;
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
                        'push_token' => $pushToken ?: null,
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
                            if (! empty($deviceSdk)) {
                                $device->device_sdk = (int) $deviceSdk;
                            }
                            if (! empty($pushToken)) {
                                $device->push_token = $pushToken;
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

    private function resolveRegistrationBonusMeta(User $user): array
    {
        $registrationBonusPoints = (int) (BonusProgramSetting::query()->latest('id')->value('registration_bonus_points') ?? 0);
        $eligible = $registrationBonusPoints > 0
            && (bool) $user->registration_bonus_eligible
            && $user->registration_bonus_awarded_at === null;

        return [
            'points' => max(0, $registrationBonusPoints),
            'eligible' => $eligible,
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function countryCodeRules(bool $required): array
    {
        $rule = function (string $attribute, mixed $value, \Closure $fail) use ($required): void {
            if ($value === null || $value === '') {
                if ($required) {
                    $fail('Укажите действительную страну.');
                }

                return;
            }

            if (! is_string($value) || ! WatchfaceLocale::isValidUserCountry($value)) {
                $fail('Укажите действительную страну.');
            }
        };

        return $required
            ? ['required', 'string', $rule]
            : ['nullable', 'string', $rule];
    }
}
