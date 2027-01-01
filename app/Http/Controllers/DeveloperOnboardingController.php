<?php

namespace App\Http\Controllers;

use App\Models\EmailVerificationToken;
use App\Models\MaxChat;
use App\Models\TelegramChat;
use App\Models\Upload;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\WatchfaceLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DeveloperOnboardingController extends Controller
{
    /**
     * Получить данные онбординга текущего разработчика
     */
    public function show(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        $chat = $this->getLatestTelegramChat($user);
        $telegramLinked = (bool) $chat;
        $telegramSubscribed = $telegramLinked && (bool) ($chat->sales_reports_enabled ?? false);

        $maxChat = $this->getLatestMaxChat($user);
        $maxLinked = (bool) $maxChat;
        $maxSubscribed = $maxLinked && (bool) ($maxChat->sales_reports_enabled ?? false);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'country_code' => $user->country_code,
                'contact_email' => $user->contact_email,
                'telegram_username' => $user->telegram_username,
                'brand_name' => $user->brand_name,
                'portfolio_url' => $user->portfolio_url,
                'logo_upload_id' => $user->logo_upload_id,
                'logo_url' => $user->logo ? $this->getFileUrl($user->logo->filename) : null,
                'onboarding_completed' => $user->onboarding_completed,
                'developer_request_status' => $user->developer_request_status,
                'developer_request_submitted_at' => optional($user->developer_request_submitted_at)?->toIso8601String(),
                'developer_request_rejected_at' => optional($user->developer_request_rejected_at)?->toIso8601String(),
                'developer_request_next_available_at' => optional($user->developer_request_next_available_at)?->toIso8601String(),
                'email_verified' => (bool) $user->email_verified_at,
                'telegram_verified' => $this->hasVerifiedTelegram($user),
                'telegram_linked' => $telegramLinked,
                'telegram_subscribed' => $telegramSubscribed,
                'max_username' => $user->max_username,
                'max_linked' => $maxLinked,
                'max_subscribed' => $maxSubscribed,
            ],
        ]);
    }

    /**
     * Сохранить данные онбординга
     */
    public function update(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'country_code' => ['sometimes', 'required', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! WatchfaceLocale::isValidUserCountry(is_string($value) ? $value : null)) {
                    $fail('Укажите действительную страну.');
                }
            }],
            'contact_email' => ['nullable', 'string', 'email', 'max:255'],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'portfolio_url' => ['nullable', 'string', 'max:500', 'url'],
            'logo_upload_id' => ['nullable', 'integer', 'exists:uploads,id'],
            'telegram_username' => ['nullable', 'string', 'max:64', 'regex:/^@[A-Za-z0-9_]{5,}$/'],
            'max_username' => ['nullable', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || trim($value) === '') {
                    return;
                }
                if ($this->normalizeMax($value) === null) {
                    $fail('Укажите ссылку на профиль MAX вида https://max.ru/u/...');
                }
            }],
        ], [
            'name.max' => 'Имя не может быть длиннее 255 символов.',
            'country_code.required' => 'Укажите страну.',
            'email.email' => 'Email должен быть действительным адресом электронной почты.',
            'email.max' => 'Email не может быть длиннее 255 символов.',
            'email.unique' => 'Этот email уже занят.',
            'contact_email.email' => 'Email для связи должен быть действительным адресом электронной почты.',
            'contact_email.max' => 'Email для связи не может быть длиннее 255 символов.',
            'brand_name.string' => 'Название бренда должно быть строкой.',
            'brand_name.max' => 'Название бренда не может быть длиннее 255 символов.',
            'portfolio_url.url' => 'Ссылка на портфолио должна быть корректным URL.',
            'portfolio_url.max' => 'Ссылка на портфолио не может быть длиннее 500 символов.',
            'logo_upload_id.integer' => 'ID загрузки должен быть числом.',
            'logo_upload_id.exists' => 'Выбранный файл не существует.',
            'telegram_username.regex' => 'Телеграм должен быть в формате @username и содержать минимум 5 символов.',
            'telegram_username.max' => 'Телеграм логин не может быть длиннее 64 символов.',
            'max_username.max' => 'Ссылка на профиль MAX не может быть длиннее 255 символов.',
        ]);

        // Проверяем, что upload принадлежит текущему пользователю
        if (isset($validated['logo_upload_id'])) {
            $upload = Upload::find($validated['logo_upload_id']);
            if ($upload && $upload->user_id !== $user->id) {
                return response()->json([
                    'message' => 'Upload does not belong to you',
                ], 403);
            }
        }

        // Если email изменился, сбрасываем верификацию
        // Токен будет создан при запросе письма через /auth/send-verification
        $emailChanged = false;
        if (isset($validated['email']) && $validated['email'] !== $user->email) {
            $emailChanged = true;

            // Удаляем старые токены (новый токен будет создан при запросе письма)
            EmailVerificationToken::where('user_id', $user->id)->delete();
        }

        $oldTelegram = $user->telegram_username;
        $oldMax = $user->max_username;

        if (array_key_exists('telegram_username', $validated)) {
            $validated['telegram_username'] = $this->normalizeTelegram($validated['telegram_username']);
        }

        if (array_key_exists('max_username', $validated)) {
            $validated['max_username'] = $this->normalizeMax($validated['max_username']);
        }

        if (isset($validated['country_code'])) {
            $validated['country_code'] = WatchfaceLocale::normalizeCountry($validated['country_code']);
        }

        $user->update($validated);

        // Если email изменился, сбрасываем верификацию напрямую (так как email_verified_at не в $fillable)
        if ($emailChanged) {
            $user->email_verified_at = null;
            $user->save();
        }

        if ($oldTelegram !== ($user->telegram_username ?? null)) {
            TelegramChat::where('developer_id', $user->id)
                ->where('bot_type', 'sales')
                ->update([
                    'developer_id' => null,
                    'developer_confirmed_at' => null,
                    'sales_reports_enabled' => false,
                ]);

            $user->telegram_link_token_hash = null;
            $user->telegram_link_token_expires_at = null;
            $user->save();
        }

        if ($oldMax !== ($user->max_username ?? null)) {
            MaxChat::where('developer_id', $user->id)
                ->where('bot_type', 'sales')
                ->update([
                    'developer_id' => null,
                    'developer_confirmed_at' => null,
                    'sales_reports_enabled' => false,
                ]);

            $user->max_link_token_hash = null;
            $user->max_link_token_expires_at = null;
            $user->save();
        }

        // Загружаем обновлённые данные
        $user->refresh();

        $chat = $this->getLatestTelegramChat($user);
        $telegramLinked = (bool) $chat;
        $telegramSubscribed = $telegramLinked && (bool) ($chat->sales_reports_enabled ?? false);

        $maxChat = $this->getLatestMaxChat($user);
        $maxLinked = (bool) $maxChat;
        $maxSubscribed = $maxLinked && (bool) ($maxChat->sales_reports_enabled ?? false);

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'country_code' => $user->country_code,
                'contact_email' => $user->contact_email,
                'telegram_username' => $user->telegram_username,
                'brand_name' => $user->brand_name,
                'portfolio_url' => $user->portfolio_url,
                'logo_upload_id' => $user->logo_upload_id,
                'logo_url' => $user->logo ? $this->getFileUrl($user->logo->filename) : null,
                'onboarding_completed' => $user->onboarding_completed,
                'developer_request_status' => $user->developer_request_status,
                'developer_request_submitted_at' => optional($user->developer_request_submitted_at)?->toIso8601String(),
                'developer_request_rejected_at' => optional($user->developer_request_rejected_at)?->toIso8601String(),
                'developer_request_next_available_at' => optional($user->developer_request_next_available_at)?->toIso8601String(),
                'email_verified' => (bool) $user->email_verified_at,
                'telegram_verified' => $this->hasVerifiedTelegram($user),
                'telegram_linked' => $telegramLinked,
                'telegram_subscribed' => $telegramSubscribed,
                'max_username' => $user->max_username,
                'max_linked' => $maxLinked,
                'max_subscribed' => $maxSubscribed,
            ],
        ]);
    }

    /**
     * Завершить онбординг
     */
    public function complete(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        if ($user->developer_request_status === 'pending') {
            return response()->json([
                'message' => 'Заявка уже отправлена и ожидает рассмотрения.',
            ], 409);
        }

        if ($user->developer_request_status === 'approved') {
            return response()->json([
                'message' => 'Аккаунт уже подтвержден администратором.',
            ], 200);
        }

        if ($user->developer_request_status === 'rejected'
            && $user->developer_request_next_available_at
            && now()->lt($user->developer_request_next_available_at)
        ) {
            return response()->json([
                'message' => 'Повторную заявку можно отправить позже.',
                'next_available_at' => $user->developer_request_next_available_at->toIso8601String(),
            ], 429);
        }

        $errors = [];

        if (! $user->name) {
            $errors['name'] = 'Укажите имя.';
        }

        if (! $user->email) {
            $errors['email'] = 'Укажите email.';
        }

        if (! $user->email_verified_at) {
            $errors['email_verified'] = 'Подтвердите email.';
        }

        if (! WatchfaceLocale::isValidUserCountry($user->country_code)) {
            $errors['country_code'] = 'Укажите страну.';
        }

        if (! $user->brand_name) {
            $errors['brand_name'] = 'Укажите название бренда.';
        }

        if (! $user->portfolio_url) {
            $errors['portfolio_url'] = 'Укажите ссылку на портфолио.';
        }

        if (! $user->contact_email && ! $user->telegram_username) {
            $errors['contact'] = 'Укажите Email для связи или Telegram.';
        }

        if (! empty($errors)) {
            return response()->json([
                'message' => 'Заполните обязательные поля.',
                'errors' => $errors,
            ], 422);
        }

        $user->forceFill([
            'onboarding_completed' => true,
            'developer_request_status' => 'pending',
            'developer_request_submitted_at' => now(),
            'developer_request_rejected_at' => null,
            'developer_request_next_available_at' => null,
        ])->save();

        app(NotificationService::class)->notifyAdminDeveloperApprovalRequest($user);

        return response()->json([
            'success' => true,
            'message' => 'Заявка отправлена на подтверждение администратору',
            'user' => [
                'id' => $user->id,
                'onboarding_completed' => $user->onboarding_completed,
                'developer_request_status' => $user->developer_request_status,
                'developer_request_submitted_at' => optional($user->developer_request_submitted_at)?->toIso8601String(),
            ],
        ]);
    }

    public function subscribeTelegram(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        $chat = $this->getLatestTelegramChat($user);
        if (! $chat) {
            return response()->json([
                'message' => 'Сначала нажмите «Получать отчёты» и подтвердите подписку в Telegram.',
            ], 422);
        }

        $chat->sales_reports_enabled = true;
        $chat->is_active = true;
        $chat->save();

        return response()->json([
            'success' => true,
        ]);
    }

    public function unsubscribeTelegram(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        $chat = $this->getLatestTelegramChat($user);
        if ($chat) {
            $chat->sales_reports_enabled = false;
            $chat->save();
        }

        return response()->json([
            'success' => true,
        ]);
    }

    public function generateTelegramLinkToken(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        $rawToken = Str::random(40);
        $tokenHash = hash('sha256', $rawToken);

        $user->forceFill([
            'telegram_link_token_hash' => $tokenHash,
            'telegram_link_token_expires_at' => now()->addMinutes(15),
        ])->save();

        return response()->json([
            'success' => true,
            'token' => $rawToken,
            'bot_username' => config('services.telegram.bot_username', 'watchapps_sales_bot'),
            'start_payload' => config('services.telegram.bot_start_payload', 'verify'),
        ]);
    }

    public function subscribeMax(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        $chat = $this->getLatestMaxChat($user);
        if (! $chat) {
            return response()->json([
                'message' => 'Сначала нажмите «Получать отчёты» и подтвердите подписку в MAX.',
            ], 422);
        }

        $chat->sales_reports_enabled = true;
        $chat->is_active = true;
        $chat->save();

        return response()->json([
            'success' => true,
        ]);
    }

    public function unsubscribeMax(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        $chat = $this->getLatestMaxChat($user);
        if ($chat) {
            $chat->sales_reports_enabled = false;
            $chat->save();
        }

        return response()->json([
            'success' => true,
        ]);
    }

    public function generateMaxLinkToken(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        $rawToken = Str::random(40);
        $tokenHash = hash('sha256', $rawToken);

        $user->forceFill([
            'max_link_token_hash' => $tokenHash,
            'max_link_token_expires_at' => now()->addMinutes(15),
        ])->save();

        $botUsername = config('services.max.sales_bot_username');
        if (! $botUsername) {
            return response()->json([
                'message' => 'MAX sales-бот не настроен (MAX_SALES_BOT_USERNAME).',
            ], 503);
        }

        return response()->json([
            'success' => true,
            'token' => $rawToken,
            'bot_username' => ltrim($botUsername, '@'),
            'start_payload' => config('services.max.bot_start_payload', 'verify'),
        ]);
    }

    private function getLatestTelegramChat(User $user): ?TelegramChat
    {
        return TelegramChat::where('developer_id', $user->id)
            ->where('bot_type', 'sales')
            ->whereNotNull('developer_confirmed_at')
            ->where('is_active', true)
            ->orderByDesc('developer_confirmed_at')
            ->first();
    }

    private function getLatestMaxChat(User $user): ?MaxChat
    {
        return MaxChat::where('developer_id', $user->id)
            ->where('bot_type', 'sales')
            ->whereNotNull('developer_confirmed_at')
            ->where('is_active', true)
            ->orderByDesc('developer_confirmed_at')
            ->first();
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
     * Получить базовый URL для фронтенда (для email)
     */
    private function getBaseUrlForEmail(Request $request): string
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

    /**
     * Получить платежную информацию
     */
    public function getPaymentInfo(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'payment_details' => $user->payment_details ?? null,
            'contract_upload_id' => $user->contract_upload_id,
            'contract_url' => $user->contract ? $this->getFileUrl($user->contract->filename) : null,
            'payment_sent_for_approval' => $user->payment_sent_for_approval,
            'payment_approved_by_admin' => $user->payment_approved_by_admin,
        ]);
    }

    /**
     * Сохранить платежную информацию
     */
    public function updatePaymentInfo(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        // Логирование входящих данных для отладки
        \Log::info('Payment info update request', [
            'user_id' => $user->id,
            'phone' => $request->input('phone'),
            'phone_length' => strlen($request->input('phone', '')),
            'all_data' => $request->all(),
        ]);

        $validated = $request->validate([
            'card_number' => ['required', 'string', 'regex:/^[0-9\s]{13,19}$/'],
            'bank_name' => ['required', 'string', 'max:255'],
            'full_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'regex:/^[0-9]{10,11}$/'], // Only digits, 10-11 digits (7XXXXXXXXXX)
            'registration_address' => ['required', 'string', 'max:500'],
            'employment_type' => ['required', 'string', 'max:255'],
            'data_verified' => ['nullable', 'boolean'],
            'offer_accepted' => ['nullable', 'boolean'],
            'contract_upload_id' => ['nullable', 'integer', 'exists:uploads,id'],
        ], [
            'card_number.required' => 'Номер карты обязателен для заполнения.',
            'card_number.regex' => 'Номер карты должен содержать от 13 до 19 цифр.',
            'bank_name.required' => 'Наименование банка обязательно для заполнения.',
            'bank_name.max' => 'Наименование банка не может быть длиннее 255 символов.',
            'full_name.required' => 'ФИО обязательно для заполнения.',
            'full_name.max' => 'ФИО не может быть длиннее 255 символов.',
            'phone.required' => 'Номер телефона обязателен для заполнения.',
            'phone.regex' => 'Номер телефона должен содержать 10-11 цифр (начинается с 7).',
            'registration_address.required' => 'Адрес регистрации обязателен для заполнения.',
            'registration_address.max' => 'Адрес регистрации не может быть длиннее 500 символов.',
            'employment_type.required' => 'Тип занятости обязателен для заполнения.',
            'employment_type.max' => 'Тип занятости не может быть длиннее 255 символов.',
        ]);

        // Убираем пробелы из номера карты для хранения
        $validated['card_number'] = preg_replace('/\s+/', '', $validated['card_number']);

        // Логирование валидированных данных
        \Log::info('Payment info validated', [
            'user_id' => $user->id,
            'validated_phone' => $validated['phone'],
            'validated_phone_length' => strlen($validated['phone']),
        ]);

        // Сохраняем data_verified и offer_accepted в payment_details
        $paymentDetails = [
            'card_number' => $validated['card_number'],
            'bank_name' => $validated['bank_name'],
            'full_name' => $validated['full_name'],
            'phone' => $validated['phone'],
            'registration_address' => $validated['registration_address'],
            'employment_type' => $validated['employment_type'],
            'data_verified' => $validated['data_verified'] ?? false,
            'offer_accepted' => $validated['offer_accepted'] ?? false,
        ];

        // Сохраняем платежную информацию
        $user->payment_details = $paymentDetails;

        // Сохраняем contract_upload_id, если указан
        if (isset($validated['contract_upload_id'])) {
            $upload = Upload::find($validated['contract_upload_id']);
            if ($upload && $upload->user_id !== $user->id) {
                return response()->json([
                    'message' => 'Upload does not belong to you',
                ], 403);
            }
            $user->contract_upload_id = $validated['contract_upload_id'];
        }

        $user->save();

        // Логирование успешного сохранения
        \Log::info('Payment info saved', [
            'user_id' => $user->id,
            'saved_phone' => $user->payment_details['phone'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Платежная информация сохранена',
            'payment_details' => $user->payment_details,
            'contract_upload_id' => $user->contract_upload_id,
            'contract_url' => $user->contract ? $this->getFileUrl($user->contract->filename) : null,
        ]);
    }

    /**
     * Отправить платежную информацию на подтверждение администратору
     */
    public function sendPaymentForApproval(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
        }

        // Проверяем, что все данные заполнены
        if (! $user->payment_details ||
            ! isset($user->payment_details['card_number']) ||
            ! isset($user->payment_details['bank_name']) ||
            ! isset($user->payment_details['full_name']) ||
            ! isset($user->payment_details['phone']) ||
            ! isset($user->payment_details['registration_address']) ||
            ! isset($user->payment_details['employment_type'])) {
            return response()->json([
                'message' => 'Необходимо заполнить всю платежную информацию',
            ], 422);
        }

        // Проверяем, что пользователь подтвердил данные
        if (! isset($user->payment_details['data_verified']) || ! $user->payment_details['data_verified']) {
            return response()->json([
                'message' => 'Необходимо подтвердить корректность введенных данных',
            ], 422);
        }

        // Отправляем на подтверждение
        $user->payment_sent_for_approval = true;
        if ($user->payment_approved_by_admin) {
            $user->payment_approved_by_admin = false;
        }
        $user->save();

        app(NotificationService::class)->notifyAdminPaymentApprovalRequest($user);

        return response()->json([
            'success' => true,
            'message' => 'Платежная информация отправлена на подтверждение администратору',
        ]);
    }

    /**
     * Смена пароля
     */
    public function changePassword(Request $request)
    {
        $user = $request->user();

        if (! in_array('developer', $user->getRoleNames())) {
            return response()->json([
                'message' => 'Доступ запрещен',
            ], 403);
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
            'success' => true,
            'message' => 'Пароль успешно изменен',
        ]);
    }

    private function normalizeTelegram(?string $username): ?string
    {
        if (! $username) {
            return null;
        }

        $username = trim($username);
        if ($username === '') {
            return null;
        }

        return '@'.ltrim($username, '@');
    }

    /**
     * Нормализует ссылку профиля MAX: https://max.ru/u/{id}
     * (в MAX нет публичных @username, только такие ссылки).
     */
    private function normalizeMax(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('#(?:https?://)?(?:www\.)?max\.ru/u/([A-Za-z0-9_-]+)#i', $value, $matches)) {
            return 'https://max.ru/u/'.$matches[1];
        }

        // Допускаем «голый» id из ссылки профиля
        if (preg_match('#^[A-Za-z0-9_-]{16,}$#', $value)) {
            return 'https://max.ru/u/'.$value;
        }

        return null;
    }

    private function hasVerifiedTelegram(User $user): bool
    {
        return TelegramChat::where('developer_id', $user->id)
            ->where('sales_reports_enabled', true)
            ->exists();
    }
}
