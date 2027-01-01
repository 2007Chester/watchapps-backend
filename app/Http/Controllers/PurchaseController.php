<?php

namespace App\Http\Controllers;

use App\Models\TinkoffCallback;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceFile;
use App\Models\WatchfaceInstallation;
use App\Models\WatchfaceSale;
use App\Services\BonusService;
use App\Services\TinkoffPaymentService;
use App\Support\DeveloperSaleTelegramNotifier;
use App\Support\WatchfaceInstallAccess;
use App\Support\WatchfaceLocale;
use App\Support\WatchfacePricing;
use Illuminate\Http\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PurchaseController extends Controller
{
    /** Сколько минут повторно отдаём уже созданную ссылку на оплату (без нового Init). */
    private const PENDING_PAYMENT_TTL_MINUTES = 30;

    /**
     * Фиксируем покупку циферблата.
     */
    public function purchase(Request $request)
    {
        // Старое Android при повторном тапе рвёт HTTP (nginx 499). Доводим Init до конца,
        // чтобы следующий тап сразу получил сохранённый PaymentURL.
        ignore_user_abort(true);

        $validated = $request->validate([
            'watchface_id' => 'required|exists:watchfaces,id',
            'device_sdk' => 'nullable|integer|min:1|max:100', // SDK часов пользователя
            'use_bonus_points' => 'nullable|boolean',
        ]);

        $watchface = Watchface::with(['developer', 'prices', 'countries'])->findOrFail($validated['watchface_id']);

        if ($watchface->status !== 'published' || $watchface->banned_at) {
            return response()->json([
                'success' => false,
                'message' => 'Циферблат недоступен для покупки.',
            ], 422);
        }

        if ($watchface->developer && $watchface->developer->developer_banned_at) {
            return response()->json([
                'success' => false,
                'message' => 'Разработчик заблокирован, покупка временно недоступна.',
            ], 422);
        }

        if (! WatchfaceLocale::isVisibleInCountry($watchface)) {
            return response()->json([
                'success' => false,
                'message' => 'Циферблат недоступен в вашей стране.',
            ], 422);
        }

        $user = $request->user();
        if (WatchfaceInstallAccess::hasComplimentaryAccess($user, $watchface)) {
            $packageFile = $this->getPreferredPackageFile($watchface, $validated['device_sdk'] ?? null);
            $fallbackApk = $this->getCompatibleApkFile($watchface, $validated['device_sdk'] ?? null);

            return response()->json([
                'success' => true,
                'complimentary_access' => true,
                'apk_url' => $packageFile && $packageFile->type === 'apk'
                    ? $packageFile->url
                    : ($fallbackApk?->url ?: $packageFile?->url),
                'apk_version' => $packageFile && $packageFile->type === 'apk'
                    ? $packageFile->version
                    : ($fallbackApk?->version ?: $packageFile?->version),
                'wff_url' => $packageFile && $packageFile->type === 'wff' ? $packageFile->url : null,
                'package_type' => $packageFile?->type,
                'package_url' => $packageFile?->url,
                'package_version' => $packageFile?->version,
                'signed_package' => $packageFile ? $this->makeSignedPackageLink($packageFile) : null,
            ]);
        }

        $existingSale = WatchfaceSale::where('watchface_id', $watchface->id)
            ->where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->first();
        $hasActivePurchase = $existingSale && $existingSale->refunded_at === null;

        // Бесплатные или уже купленные — сохраняем покупку локально сразу
        if ($watchface->is_free || $hasActivePurchase) {
            if ($hasActivePurchase) {
                $sale = $existingSale;
            } else {
                $payable = WatchfacePricing::payable($watchface);
                $finalPrice = $payable['amount'];
                $currency = $payable['currency'];

                [$developerRevenue, $platformRevenue, $feePercent] = WatchfaceSale::calculateRevenueParts((float) $finalPrice);
                $sale = WatchfaceSale::create([
                    'watchface_id' => $watchface->id,
                    'user_id' => $request->user()->id,
                    'developer_id' => $watchface->developer_id,
                    'price' => $finalPrice,
                    'currency' => $currency,
                    'developer_revenue' => $developerRevenue,
                    'platform_revenue' => $platformRevenue,
                    'platform_fee_percent' => $feePercent,
                    'order_id' => null,
                    'confirmed_at' => now(),
                    'refunded_at' => null,
                    'refund_reason' => null,
                ]);

                DeveloperSaleTelegramNotifier::dispatchIfNeeded($sale);
            }

            $packageFile = $this->getPreferredPackageFile($watchface, $validated['device_sdk'] ?? null);
            $fallbackApk = $this->getCompatibleApkFile($watchface, $validated['device_sdk'] ?? null);

            return response()->json([
                'success' => true,
                'sale_id' => $sale->id,
                'apk_url' => $packageFile && $packageFile->type === 'apk'
                    ? $packageFile->url
                    : ($fallbackApk?->url ?: $packageFile?->url), // для старых клиентов возвращаем URL даже если это WFF-APK без кода
                'apk_version' => $packageFile && $packageFile->type === 'apk'
                    ? $packageFile->version
                    : ($fallbackApk?->version ?: $packageFile?->version),
                'wff_url' => $packageFile && $packageFile->type === 'wff' ? $packageFile->url : null,
                'package_type' => $packageFile?->type,
                'package_url' => $packageFile?->url,
                'package_version' => $packageFile?->version,
                'signed_package' => $packageFile ? $this->makeSignedPackageLink($packageFile) : null,
            ]);
        }

        $payable = WatchfacePricing::payable($watchface);
        $finalPrice = (float) $payable['amount'];
        $currency = $payable['currency'];
        $hasActiveDiscount = $payable['discount_price'] !== null;

        $requestedUseBonusPoints = (bool) ($validated['use_bonus_points'] ?? false);
        // Баллы считаются в рублях — в других валютах списание недоступно.
        $useBonusPoints = $requestedUseBonusPoints && ! $hasActiveDiscount && $currency === WatchfacePricing::DEFAULT_CURRENCY;
        $bonusPreview = [
            'is_enabled' => false,
            'available_balance' => 0,
            'max_redeem_points' => 0,
            'applied_points' => 0,
            'cash_amount' => round(max(0, $finalPrice), 2),
        ];
        if ($useBonusPoints) {
            $bonusPreview = app(BonusService::class)->previewRedeem($request->user()->id, $finalPrice);
        }

        $plannedSpendPoints = $useBonusPoints ? (int) ($bonusPreview['applied_points'] ?? 0) : 0;
        $cashAmount = round(max(0, $finalPrice - $plannedSpendPoints), 2);
        $orderContext = [
            'use_bonus_points' => $useBonusPoints,
            'planned_spend_points' => $plannedSpendPoints,
            'watchface_price' => round($finalPrice, 2),
            'cash_amount' => $cashAmount,
            'currency' => $currency,
        ];

        // Полная оплата бонусами: платежка не нужна, списываем и фиксируем покупку сразу.
        if ($cashAmount <= 0 && $plannedSpendPoints > 0) {
            $sale = DB::transaction(function () use ($watchface, $request, $plannedSpendPoints, $finalPrice, $currency) {
                $orderId = $this->makeWatchfaceOrderId((int) $watchface->id, (int) $request->user()->id);
                $userId = (int) $request->user()->id;

                app(BonusService::class)->applySpendForOrder(
                    $userId,
                    $plannedSpendPoints,
                    sprintf('purchase:%s:spend', $orderId),
                    $orderId,
                    [
                        'source' => 'purchase_bonus_only',
                        'watchface_id' => (int) $watchface->id,
                        'watchface_price' => round($finalPrice, 2),
                    ]
                );

                [$developerRevenue, $platformRevenue, $feePercent] = WatchfaceSale::calculateRevenueParts(0.0);

                return WatchfaceSale::create([
                    'watchface_id' => $watchface->id,
                    'user_id' => $userId,
                    'developer_id' => $watchface->developer_id,
                    'price' => 0,
                    'currency' => $currency,
                    'developer_revenue' => $developerRevenue,
                    'platform_revenue' => $platformRevenue,
                    'platform_fee_percent' => $feePercent,
                    'order_id' => $orderId,
                    'bonus_spent_points' => $plannedSpendPoints > 0 ? $plannedSpendPoints : null,
                    'confirmed_at' => now(),
                    'refunded_at' => null,
                    'refund_reason' => null,
                ]);
            });

            DeveloperSaleTelegramNotifier::dispatchIfNeeded($sale);
            $packageFile = $this->getPreferredPackageFile($watchface, $validated['device_sdk'] ?? null);
            $fallbackApk = $this->getCompatibleApkFile($watchface, $validated['device_sdk'] ?? null);

            return response()->json([
                'success' => true,
                'sale_id' => $sale->id,
                'order_id' => $sale->order_id,
                'paid_with_bonus_only' => true,
                'bonus_spent_points' => $plannedSpendPoints,
                'apk_url' => $packageFile && $packageFile->type === 'apk'
                    ? $packageFile->url
                    : ($fallbackApk?->url ?: $packageFile?->url),
                'apk_version' => $packageFile && $packageFile->type === 'apk'
                    ? $packageFile->version
                    : ($fallbackApk?->version ?: $packageFile?->version),
                'wff_url' => $packageFile && $packageFile->type === 'wff' ? $packageFile->url : null,
                'package_type' => $packageFile?->type,
                'package_url' => $packageFile?->url,
                'package_version' => $packageFile?->version,
                'signed_package' => $packageFile ? $this->makeSignedPackageLink($packageFile) : null,
            ]);
        }

        // Платный, не куплен: создаем платеж в Тинькофф и возвращаем payment_url
        $paymentResponse = $this->initTinkoffPayment(
            $watchface,
            $request->user(),
            $cashAmount,
            $orderContext,
            $currency
        );

        if (! $paymentResponse['success']) {
            return response()->json([
                'success' => false,
                'message' => $paymentResponse['message'] ?? 'Не удалось создать платеж',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'payment_url' => $paymentResponse['payment_url'],
            'order_id' => $paymentResponse['order_id'] ?? null,
        ]);
    }

    /**
     * Инициализация платежа в Тинькофф (возвращает PaymentURL).
     */
    private function initTinkoffPayment(
        Watchface $watchface,
        User $user,
        ?float $amountOverride = null,
        array $orderContext = [],
        string $currency = WatchfacePricing::DEFAULT_CURRENCY
    ): array {
        $terminalKey = config('services.tinkoff.terminal_key');
        $password = config('services.tinkoff.password');

        if (! $terminalKey || ! $password) {
            return [
                'success' => false,
                'message' => 'Tinkoff не настроен (нет TerminalKey/Password)',
            ];
        }

        $payable = WatchfacePricing::payable($watchface);
        $finalPrice = $payable['amount'];
        $currency = WatchfacePricing::normalizeCurrency($currency) ?: $payable['currency'];

        $amountMajor = $amountOverride ?? (float) $finalPrice;
        $amount = WatchfacePricing::toMinorUnits($amountMajor, $currency);
        $watchfaceId = (int) $watchface->id;
        $userId = (int) $user->id;
        $cacheKey = $this->pendingPaymentCacheKey($watchfaceId, $userId, $amount);

        // Быстрый путь для старого приложения: повторный тап без нового Init.
        $reused = $this->findPendingPaymentForPurchase($watchfaceId, $userId, $amount);
        if ($reused) {
            \Log::info('Tinkoff Init reused pending PaymentURL', [
                'order_id' => $reused['order_id'],
                'watchface_id' => $watchfaceId,
                'user_id' => $userId,
                'source' => 'cache_or_db',
            ]);

            return $reused;
        }

        $lock = Cache::lock($this->pendingPaymentLockKey($watchfaceId, $userId), 25);
        $lockAcquired = $lock->get();
        if (! $lockAcquired) {
            // Параллельный Init уже идёт — ждём готовый URL (до ~4.5 с), без второго Init.
            for ($i = 0; $i < 15; $i++) {
                usleep(300000);
                $reused = $this->findPendingPaymentForPurchase($watchfaceId, $userId, $amount);
                if ($reused) {
                    \Log::info('Tinkoff Init waited for in-flight PaymentURL', [
                        'order_id' => $reused['order_id'],
                        'watchface_id' => $watchfaceId,
                        'user_id' => $userId,
                    ]);

                    return $reused;
                }
            }
        }

        try {
            $reused = $this->findPendingPaymentForPurchase($watchfaceId, $userId, $amount);
            if ($reused) {
                return $reused;
            }

            $orderId = $this->makeWatchfaceOrderId($watchfaceId, $userId);
            $itemName = mb_substr($watchface->title ?? 'Watchface purchase', 0, 128);
            $email = $user->email ?: 'support@watchapps.ru';
            $locale = WatchfaceLocale::fromRequest();

            $payload = [
                'TerminalKey' => $terminalKey,
                'Amount' => $amount,
                'OrderId' => $orderId,
                'PayType' => 'O',
                'Description' => $watchface->title ?? 'Watchface purchase',
                'NotificationURL' => 'https://watchapps.ru/api/payments/tinkoff/callback',
                // Передаём slug и статус, чтобы клиент мог обработать deep link и авто-проверку
                'SuccessURL' => 'https://watchapps.ru/payments/success?order_id='.urlencode($orderId).'&slug='.urlencode($watchface->slug).'&status=success',
                'FailURL' => 'https://watchapps.ru/payments/fail?order_id='.urlencode($orderId).'&slug='.urlencode($watchface->slug).'&status=fail',
                'Language' => $locale === 'ru' ? 'ru' : 'en',
                'Receipt' => [
                    // По требованиям Тинькофф: Email или Phone обязателен
                    'Email' => $email,
                    'Taxation' => 'osn', // заменить при необходимости на ваш режим
                    'Items' => [
                        [
                            'Name' => $itemName,
                            'Price' => $amount,
                            'Quantity' => 1,
                            'Amount' => $amount,
                            'Tax' => 'none', // без НДС; подставьте нужную ставку, если требуется
                            'PaymentMethod' => 'full_prepayment',
                            'PaymentObject' => 'service',
                        ],
                    ],
                ],
            ];

            $numericCurrency = WatchfacePricing::numericCode($currency);
            if ($numericCurrency && $currency !== WatchfacePricing::DEFAULT_CURRENCY) {
                $payload['Currency'] = $numericCurrency;
            }

            $payload['Token'] = $this->generateTinkoffToken($payload, $password);

            try {
                $response = TinkoffPaymentService::httpClient(15)->post('https://securepay.tinkoff.ru/v2/Init', $payload);
            } catch (\Throwable $e) {
                \Log::error('Tinkoff Init network error', [
                    'order_id' => $orderId,
                    'error' => $e->getMessage(),
                ]);

                return [
                    'success' => false,
                    'message' => 'Ошибка сети при обращении к Тинькофф: '.$e->getMessage(),
                ];
            }

            $data = $response->json();

            if (! $response->successful() || empty($data['Success'])) {
                $details = is_string($data['Details'] ?? null) ? trim((string) $data['Details']) : '';
                $message = is_string($data['Message'] ?? null) ? trim((string) $data['Message']) : '';
                $combined = $details !== ''
                    ? ($message !== '' ? $message.' '.$details : $details)
                    : ($message !== '' ? $message : 'Не удалось создать платеж в Тинькофф');

                // Повторный тап с тем же OrderId: вернём уже созданную ссылку на оплату.
                if ($this->isTinkoffDuplicateOrderError($data)) {
                    $existingUrl = $this->findExistingPaymentUrl($orderId);
                    if ($existingUrl) {
                        \Log::info('Tinkoff Init duplicate order_id, reusing PaymentURL', [
                            'order_id' => $orderId,
                        ]);
                        $result = [
                            'success' => true,
                            'payment_url' => $existingUrl,
                            'order_id' => $orderId,
                        ];
                        $this->rememberPendingPayment($cacheKey, $result);

                        return $result;
                    }

                    // Иногда duplicate относится к «живому» платежу этой же пары user+wf.
                    $pending = $this->findPendingPaymentInDatabase($watchfaceId, $userId, $amount);
                    if ($pending) {
                        $this->rememberPendingPayment($cacheKey, $pending);

                        return $pending;
                    }
                }

                \Log::warning('Tinkoff Init failed', [
                    'order_id' => $orderId,
                    'response' => $data,
                ]);

                return [
                    'success' => false,
                    'message' => $combined,
                ];
            }

            $paymentUrl = is_string($data['PaymentURL'] ?? null) ? $data['PaymentURL'] : null;

            // Сохраняем PaymentId для последующих возвратов/статусов
            if (! empty($data['PaymentId'])) {
                TinkoffCallback::create([
                    'order_id' => $orderId,
                    'payment_id' => $data['PaymentId'],
                    'status' => 'INIT',
                    'success' => true,
                    'token' => $payload['Token'],
                    'token_valid' => true,
                    'amount' => $amount,
                    'payload' => [
                        'tinkoff' => $data,
                        'bonus_context' => $orderContext,
                        'watchface_id' => $watchface->id,
                        'user_id' => $user->id,
                        'watchface_price' => round($finalPrice, 2),
                        'cash_amount' => round($amountMajor, 2),
                        'currency' => $currency,
                    ],
                    'headers' => [],
                    'ip' => request()->ip(),
                ]);
            }

            $result = [
                'success' => true,
                'payment_url' => $paymentUrl,
                'order_id' => $orderId,
            ];
            if ($paymentUrl) {
                $this->rememberPendingPayment($cacheKey, $result);
            }

            return $result;
        } finally {
            if ($lockAcquired) {
                $lock->release();
            }
        }
    }

    private function pendingPaymentCacheKey(int $watchfaceId, int $userId, int $amountMinor): string
    {
        return sprintf('tinkoff:pending_pay:%d:%d:%d', $watchfaceId, $userId, $amountMinor);
    }

    private function pendingPaymentLockKey(int $watchfaceId, int $userId): string
    {
        return sprintf('tinkoff:init_lock:%d:%d', $watchfaceId, $userId);
    }

    /**
     * @return array{success: bool, payment_url: string, order_id: string}|null
     */
    private function findPendingPaymentForPurchase(int $watchfaceId, int $userId, int $amountMinor): ?array
    {
        $cacheKey = $this->pendingPaymentCacheKey($watchfaceId, $userId, $amountMinor);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)
            && ! empty($cached['payment_url'])
            && ! empty($cached['order_id'])
            && is_string($cached['payment_url'])
            && is_string($cached['order_id'])
        ) {
            return [
                'success' => true,
                'payment_url' => $cached['payment_url'],
                'order_id' => $cached['order_id'],
            ];
        }

        $fromDb = $this->findPendingPaymentInDatabase($watchfaceId, $userId, $amountMinor);
        if ($fromDb) {
            $this->rememberPendingPayment($cacheKey, $fromDb);
        }

        return $fromDb;
    }

    /**
     * @return array{success: bool, payment_url: string, order_id: string}|null
     */
    private function findPendingPaymentInDatabase(int $watchfaceId, int $userId, int $amountMinor): ?array
    {
        $prefix = sprintf('wf-%d-user-%d-', $watchfaceId, $userId);
        $callbacks = TinkoffCallback::query()
            ->where('status', 'INIT')
            ->where('amount', $amountMinor)
            ->where('order_id', 'like', $prefix.'%')
            ->where('created_at', '>=', now()->subMinutes(self::PENDING_PAYMENT_TTL_MINUTES))
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'order_id', 'payload', 'payment_id']);

        foreach ($callbacks as $callback) {
            $orderId = (string) $callback->order_id;
            // Уже оплачен/отменён — не отдаём старую ссылку.
            $terminal = TinkoffCallback::query()
                ->where('order_id', $orderId)
                ->whereIn('status', [
                    'CONFIRMED',
                    'AUTHORIZED',
                    'REJECTED',
                    'CANCELED',
                    'CANCELLED',
                    'REFUNDED',
                    'REVERSED',
                    'DEADLINE_EXPIRED',
                ])
                ->exists();
            if ($terminal) {
                continue;
            }

            $payload = $callback->payload;
            if (! is_array($payload)) {
                continue;
            }
            $url = $payload['tinkoff']['PaymentURL']
                ?? $payload['PaymentURL']
                ?? null;
            if (! is_string($url) || $url === '') {
                continue;
            }

            return [
                'success' => true,
                'payment_url' => $url,
                'order_id' => $orderId,
            ];
        }

        return null;
    }

    /**
     * @param  array{success: bool, payment_url: string, order_id: string}  $result
     */
    private function rememberPendingPayment(string $cacheKey, array $result): void
    {
        Cache::put(
            $cacheKey,
            [
                'payment_url' => $result['payment_url'],
                'order_id' => $result['order_id'],
            ],
            now()->addMinutes(self::PENDING_PAYMENT_TTL_MINUTES)
        );
    }

    /**
     * Уникальный OrderId для Тинькофф.
     * Формат wf-{id}-user-{id}-{digits}: time() недостаточно при двойном тапе в ту же секунду.
     */
    private function makeWatchfaceOrderId(int $watchfaceId, int $userId): string
    {
        $unique = ((int) round(microtime(true) * 1000)).random_int(100, 999);

        return sprintf('wf-%d-user-%d-%d', $watchfaceId, $userId, $unique);
    }

    private function isTinkoffDuplicateOrderError(?array $data): bool
    {
        if (! is_array($data)) {
            return false;
        }
        $details = mb_strtolower((string) ($data['Details'] ?? ''));
        $message = mb_strtolower((string) ($data['Message'] ?? ''));
        $haystack = $details.' '.$message;

        return str_contains($haystack, 'order_id уже существует')
            || str_contains($haystack, 'already exists');
    }

    private function findExistingPaymentUrl(string $orderId): ?string
    {
        $callback = TinkoffCallback::query()
            ->where('order_id', $orderId)
            ->orderByDesc('id')
            ->first();
        if (! $callback) {
            return null;
        }

        $payload = $callback->payload;
        if (! is_array($payload)) {
            return null;
        }
        $url = $payload['tinkoff']['PaymentURL']
            ?? $payload['PaymentURL']
            ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * Генерация токена Тинькофф для Init.
     */
    private function generateTinkoffToken(array $params, string $password): string
    {
        $data = $params;
        unset($data['Token'], $data['Receipt']); // Receipt не включаем в подпись
        $data['Password'] = $password;
        ksort($data, SORT_STRING);
        foreach ($data as $key => $value) {
            if (is_bool($value)) {
                $data[$key] = $value ? 'true' : 'false';
            } else {
                $data[$key] = (string) $value;
            }
        }

        return hash('sha256', implode('', $data));
    }

    /**
     * Получить приоритетный пакет (WFF -> APK)
     */
    private function getPreferredPackageFile(Watchface $watchface, ?int $deviceSdk)
    {
        $wffFile = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'wff')
            ->with(['upload', 'normalizedUpload'])
            ->orderByDesc('id')
            ->first();

        if ($wffFile) {
            return $wffFile;
        }

        return $this->getCompatibleApkFile($watchface, $deviceSdk);
    }

    /**
     * Сформировать подписанную ссылку на пакет (WFF/APK) для клиента
     */
    public function packageLink(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);
        if (! $watchface->is_free && ! WatchfaceInstallAccess::hasComplimentaryAccess($request->user(), $watchface)) {
            $hasPurchase = WatchfaceSale::active()
                ->where('watchface_id', $watchface->id)
                ->where('user_id', $request->user()->id)
                ->exists();
            if (! $hasPurchase) {
                return response()->json([
                    'error' => 'forbidden',
                    'message' => 'Доступ запрещен',
                ], 403);
            }
        }

        $deviceSdk = $request->integer('device_sdk');
        $packageFile = $this->getPreferredPackageFile($watchface, $deviceSdk);
        if (! $packageFile || ! $packageFile->upload) {
            return response()->json([
                'error' => 'package_not_found',
                'message' => 'Пакет не найден',
            ], 404);
        }

        return response()->json([
            'package_type' => $packageFile->type,
            'package_url' => $packageFile->type === 'wff' ? ($packageFile->normalized_url ?: $packageFile->url) : $packageFile->url,
            'signed_package' => $this->makeSignedPackageLink($packageFile),
            'expires_in' => 600,
        ]);
    }

    /**
     * Скачать пакет по подписанной ссылке
     */
    public function downloadPackage(HttpRequest $request)
    {
        $fileId = (int) $request->query('file_id');
        $expires = (int) $request->query('expires');
        $token = (string) $request->query('token');

        if (! $fileId || ! $expires || ! $token) {
            return response()->json([
                'error' => 'invalid_signature',
                'message' => 'Неверная подпись',
            ], 400);
        }

        if ($expires < time()) {
            return response()->json([
                'error' => 'link_expired',
                'message' => 'Ссылка истекла',
            ], 410);
        }

        $payload = $fileId.'|'.$expires;
        $expected = hash_hmac('sha256', $payload, config('app.key'));
        if (! hash_equals($expected, $token)) {
            return response()->json([
                'error' => 'invalid_signature',
                'message' => 'Неверная подпись',
            ], 403);
        }

        $file = WatchfaceFile::with(['upload', 'normalizedUpload', 'normalizations.normalizedUpload'])->find($fileId);
        if (! $file || ! $file->upload) {
            return response()->json([
                'error' => 'not_found',
                'message' => 'Не найдено',
            ], 404);
        }

        $downloadUpload = $file->upload;

        // Для WFF файлов проверяем, есть ли нормализация для текущего client package
        if ($file->type === 'wff') {
            $clientPackageHeader = $request->header('X-Client-Package') ?: $request->header('x-client-package');

            if (! empty($clientPackageHeader)) {
                // Ищем нормализацию для конкретного client package
                $normalization = $file->normalizations()
                    ->where('client_package', $clientPackageHeader)
                    ->with('normalizedUpload')
                    ->first();

                if ($normalization && $normalization->normalizedUpload) {
                    $downloadUpload = $normalization->normalizedUpload;
                    \Log::info('downloadPackage using normalization upload', [
                        'file_id' => $fileId,
                        'client_package' => $clientPackageHeader,
                        'normalized_upload_id' => $normalization->normalized_upload_id,
                    ]);
                } elseif ($file->normalizedUpload) {
                    // Fallback на primary normalized upload
                    $downloadUpload = $file->normalizedUpload;
                    \Log::info('downloadPackage using primary normalized upload', [
                        'file_id' => $fileId,
                        'client_package' => $clientPackageHeader,
                    ]);
                }
            } elseif ($file->normalizedUpload) {
                // Для primary client package используем primary normalized upload
                $downloadUpload = $file->normalizedUpload;
            }
        }

        $diskPath = Storage::disk('public')->path('uploads/'.$downloadUpload->filename);
        if (! file_exists($diskPath)) {
            return response()->json([
                'error' => 'not_found',
                'message' => 'Не найдено',
            ], 404);
        }

        return response()->download($diskPath, $downloadUpload->original_name ?? $downloadUpload->filename);
    }

    /**
     * Подписываем ссылку на загрузку пакета (WFF/APK) с истечением срока
     */
    public function makeSignedPackageLink(WatchfaceFile $file, int $ttlMinutes = 10): array
    {
        $expires = now()->addMinutes($ttlMinutes)->getTimestamp();
        $payload = $file->id.'|'.$expires;
        $token = hash_hmac('sha256', $payload, config('app.key'));

        $baseUrl = config('app.url') ?? 'https://watchapps.ru';
        $url = $baseUrl.'/api/watchfaces/package/download?file_id='.$file->id.'&expires='.$expires.'&token='.$token;

        return [
            'url' => $url,
            'token' => $token,
            'expires' => $expires,
        ];
    }

    /**
     * Получить совместимый APK файл для часов пользователя
     */
    private function getCompatibleApkFile(Watchface $watchface, ?int $deviceSdk)
    {
        $apkFiles = \App\Models\WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'apk')
            ->with('upload')
            ->orderByDesc('version_code') // Сначала самые новые версии по versionCode
            ->orderBy('version', 'desc')
            ->orderByDesc('id')
            ->get();

        if ($apkFiles->isEmpty()) {
            return null;
        }

        // Если SDK не указан, возвращаем самую новую версию
        if ($deviceSdk === null) {
            return $apkFiles->first();
        }

        // Ищем самый подходящий APK файл:
        // 1. min_sdk <= device_sdk
        // 2. max_sdk >= device_sdk (если указан)
        // 3. Самая новая версия среди подходящих
        $compatibleApks = $apkFiles->filter(function ($apk) use ($deviceSdk) {
            $minSdk = $apk->min_sdk;
            $maxSdk = $apk->max_sdk;

            // Если min_sdk не указан, считаем совместимым
            if ($minSdk === null) {
                return true;
            }

            // Проверяем min_sdk
            if ($minSdk > $deviceSdk) {
                return false;
            }

            // Проверяем max_sdk (если указан)
            if ($maxSdk !== null && $maxSdk < $deviceSdk) {
                return false;
            }

            return true;
        });

        // Возвращаем самую новую версию среди совместимых
        return $compatibleApks->first();
    }

    /**
     * Получить APK файл для установки
     * GET /api/watchfaces/{id}/apk?device_sdk=34
     */
    public function getApk(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);

        // Проверяем, что пользователь купил это приложение
        $hasPurchase = WatchfaceSale::active()
            ->where('watchface_id', $watchface->id)
            ->where('user_id', $request->user()->id)
            ->exists();

        $complimentary = WatchfaceInstallAccess::hasComplimentaryAccess($request->user(), $watchface);
        if (! $watchface->is_free && ! $hasPurchase && ! $complimentary) {
            return response()->json(['error' => 'You need to purchase this app first'], 403);
        }

        $deviceSdk = $request->input('device_sdk');
        if ($deviceSdk !== null) {
            $deviceSdk = (int) $deviceSdk;
        }

        $packageFile = $this->getPreferredPackageFile($watchface, $deviceSdk);

        if (! $packageFile || ! $packageFile->upload) {
            return response()->json([
                'error' => 'Package file not found',
                'message' => 'Файл пакета не найден',
            ], 404);
        }

        if ((int) $watchface->developer_id !== (int) $request->user()->id && ! $complimentary) {
            WatchfaceDownload::create([
                'watchface_id' => $watchface->id,
                'user_id' => $request->user()->id,
                'watchface_file_id' => $packageFile->id,
                'ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 2000),
            ]);
        }

        $signedPackage = $this->makeSignedPackageLink($packageFile);

        return response()->json([
            'success' => true,
            'apk_url' => $packageFile->type === 'apk' ? $packageFile->url : null,
            'wff_url' => $packageFile->type === 'wff' ? ($packageFile->normalized_url ?: $packageFile->url) : null,
            'package_url' => $packageFile->type === 'wff' ? ($packageFile->normalized_url ?: $packageFile->url) : $packageFile->url,
            'package_type' => $packageFile->type,
            'version' => $packageFile->version,
            'min_sdk' => $packageFile->min_sdk,
            'target_sdk' => $packageFile->target_sdk,
            'max_sdk' => $packageFile->max_sdk,
            'signed_package' => $signedPackage,
        ]);
    }

    /**
     * Проверить, купил ли пользователь циферблат и есть ли доступное обновление
     * GET /api/watchfaces/{id}/purchased
     */
    public function checkPurchase(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);
        $userId = $request->user()->id;

        $currentMaxVersion = (int) \App\Models\WatchfaceFile::where('watchface_id', $watchface->id)
            ->whereIn('type', ['apk', 'wff'])
            ->max('version_code');

        $userInstalledVersion = null;
        $inst = WatchfaceInstallation::where('watchface_id', $watchface->id)
            ->where('user_id', $userId)
            ->where('status', 'installed')
            ->whereNotNull('watchface_file_id')
            ->orderByDesc('id')
            ->first();
        if ($inst && $inst->watchfaceFile) {
            $userInstalledVersion = (int) $inst->watchfaceFile->version_code;
        }
        if ($userInstalledVersion === null) {
            $dl = WatchfaceDownload::where('watchface_id', $watchface->id)
                ->where('user_id', $userId)
                ->whereNotNull('watchface_file_id')
                ->orderByDesc('id')
                ->first();
            if ($dl && $dl->watchfaceFile) {
                $userInstalledVersion = (int) $dl->watchfaceFile->version_code;
            }
        }

        $hasUpdateAvailable = $userInstalledVersion !== null
            && $currentMaxVersion > $userInstalledVersion;

        // Android использует purchased для кнопки «Применить». Список покупок строится только по продажам.
        $complimentary = WatchfaceInstallAccess::hasComplimentaryAccess($request->user(), $watchface);
        if ($watchface->is_free || $complimentary) {
            return response()->json([
                'purchased' => true,
                'is_free' => (bool) $watchface->is_free,
                'complimentary_access' => $complimentary,
                'has_update_available' => $hasUpdateAvailable,
            ]);
        }

        $hasPurchase = WatchfaceSale::active()
            ->where('watchface_id', $watchface->id)
            ->where('user_id', $userId)
            ->exists();

        return response()->json([
            'purchased' => $hasPurchase,
            'is_free' => false,
            'has_update_available' => $hasUpdateAvailable,
        ]);
    }

    /**
     * Получить все купленные циферблаты пользователя (только платные)
     * GET /api/my/purchases
     */
    public function myPurchases(Request $request)
    {
        $user = $request->user();

        $purchases = $this->buildPurchasesPayload($user);

        return response()->json($purchases);
    }

    /**
     * Покупки для часового приложения (аналог /my/purchases, bearer токен)
     * GET /api/device/purchases
     */
    public function devicePurchases(Request $request)
    {
        $purchases = $this->buildPurchasesPayload($request->user());

        return response()->json($purchases);
    }

    /**
     * Получить историю установок пользователя (все установленные циферблаты - платные и бесплатные)
     * GET /api/my/installations
     */
    public function myInstallations(Request $request)
    {
        $user = $request->user();

        // Собираем уникальные ID установленных циферблатов из разных источников
        $installedFromDownloads = WatchfaceDownload::where('user_id', $user->id)
            ->distinct()
            ->pluck('watchface_id')
            ->toArray();

        $installedFromInstallations = WatchfaceInstallation::where('user_id', $user->id)
            ->where('status', 'installed')
            ->whereNotNull('watchface_id')
            ->pluck('watchface_id')
            ->toArray();

        $installedWatchfaceIds = array_values(array_unique(array_merge($installedFromDownloads, $installedFromInstallations)));

        if (empty($installedWatchfaceIds)) {
            return response()->json([]);
        }

        // Получаем все установленные циферблаты с файлами и категориями
        $watchfaces = Watchface::whereIn('id', $installedWatchfaceIds)
            ->where(function ($query) {
                $query->where(function ($subQuery) {
                    $subQuery->where('status', 'published')
                        ->whereNull('banned_at')
                        ->whereHas('developer', function ($q) {
                            $q->whereNull('developer_banned_at');
                        });
                })->orWhere(function ($subQuery) {
                    $subQuery->where('banned_reason', 'Разработчик удален администратором.')
                        ->orWhereHas('developer', function ($q) {
                            $q->whereNotNull('developer_banned_at')
                                ->where('developer_ban_reason', 'Разработчик удален администратором.');
                        });
                });
            })
            ->with(['files.upload', 'categories', 'translations', 'prices'])
            ->withAvg('ratings as rating_avg', 'rating')
            ->withCount('ratings as rating_count')
            ->orderBy('updated_at', 'desc')
            ->get()
            ->map(function ($watchface) {
                return $this->formatWatchface($watchface);
            });

        return response()->json($watchfaces);
    }

    /**
     * Собирает список покупок с нужными полями для клиента (мобильное приложение и часы).
     * Теперь используем только таблицу watchface_sales, т.к. в неё пишем и бесплатные установки.
     */
    private function buildPurchasesPayload($user): array
    {
        $sales = WatchfaceSale::active()
            ->where('user_id', $user->id)
            ->with(['watchface' => function ($query) {
                $query->with(['developer', 'files.upload', 'categories', 'translations', 'prices'])
                    ->withAvg('ratings as rating_avg', 'rating')
                    ->withCount('ratings as rating_count');
            }])
            ->orderByDesc('created_at')
            ->get();

        if ($sales->isEmpty()) {
            return [];
        }

        $installedVersions = $this->getInstalledVersionCodesMap($user->id);
        $purchases = [];

        foreach ($sales as $sale) {
            $watchface = $sale->watchface;

            if (! $watchface || isset($purchases[$watchface->id])) {
                continue;
            }

            $purchases[$watchface->id] = $this->formatWatchfacePurchase(
                $sale,
                $installedVersions[$watchface->id] ?? null
            );
        }

        return array_values($purchases);
    }

    /**
     * Последние установленные версии по watchface_id
     */
    private function getInstalledVersionCodesMap(int $userId): array
    {
        $installations = WatchfaceInstallation::where('user_id', $userId)
            ->where('status', 'installed')
            ->whereNotNull('watchface_id')
            ->with('watchfaceFile')
            ->orderByDesc('created_at')
            ->get();

        $map = [];

        foreach ($installations as $installation) {
            if (isset($map[$installation->watchface_id])) {
                continue;
            }

            $file = $installation->watchfaceFile;
            $versionCode = $file?->version_code ?? $this->normalizeVersionCode($file?->version);
            $map[$installation->watchface_id] = $versionCode;
        }

        return $map;
    }

    /**
     * Форматирование данных watchface для API
     */
    private function formatWatchface($watchface)
    {
        $watchface = $this->maskInactiveDiscount($watchface);
        $pricing = WatchfacePricing::resolve($watchface);

        // Получаем иконку
        $iconUrl = $this->getIconUrl($watchface);

        // Получаем баннер
        $bannerUrl = $this->getLatestFileUrl($watchface, 'banner');
        [$averageRating, $ratingCount] = $this->getRatingSummary($watchface);

        return [
            'id' => $watchface->id,
            'title' => WatchfaceLocale::localizedTitle($watchface),
            'slug' => $watchface->slug,
            'description' => WatchfaceLocale::localizedDescription($watchface),
            'price' => WatchfacePricing::apiPrice($pricing['price'], $pricing['currency']),
            'discount_price' => $pricing['discount_price'] === null
                ? null
                : WatchfacePricing::apiPrice($pricing['discount_price'], $pricing['currency']),
            'currency' => $pricing['currency'],
            'is_free' => $watchface->is_free,
            'type' => $watchface->type,
            'icon' => $iconUrl,
            'animated_icon_url' => $watchface->animated_icon_url,
            'banner' => $bannerUrl,
            'average_rating' => $averageRating,
            'rating_count' => $ratingCount,
            'categories' => $watchface->categories->map(function ($category) {
                return [
                    'id' => $category->id,
                    'name' => $category->name,
                    'slug' => $category->slug,
                ];
            }),
        ];
    }

    /**
     * Формат покупок для клиента с version_code и статусом доступности.
     */
    private function formatWatchfacePurchase(WatchfaceSale $sale, ?int $installedVersionCode): array
    {
        $watchface = $sale->watchface;
        $base = $this->formatWatchface($watchface);

        $latestApk = $this->getLatestApkFile($watchface);

        $packageName = $this->resolvePackageName($watchface, $latestApk);
        $latestVersionCode = $latestApk?->version_code ?? $this->normalizeVersionCode($latestApk?->version);
        $isPublished = $watchface->status === 'published';
        $isWatchfaceBanned = $watchface->banned_at !== null;
        $isDeveloperBanned = optional($watchface->developer)->developer_banned_at !== null;
        $isDeletedByAdmin = (
            $isDeveloperBanned
                && optional($watchface->developer)->developer_ban_reason === 'Разработчик удален администратором.'
        ) || (
            $isWatchfaceBanned
                && $watchface->banned_reason === 'Разработчик удален администратором.'
        );
        $hasApk = $latestApk && $latestApk->upload && $latestApk->url;
        $isAvailable = $hasApk && ($isDeletedByAdmin || (! $isWatchfaceBanned && ! $isDeveloperBanned && $isPublished));

        $unavailableReason = null;
        if ($isDeletedByAdmin) {
            $unavailableReason = null;
        } elseif ($isWatchfaceBanned) {
            $unavailableReason = 'watchface_banned';
        } elseif ($isDeveloperBanned) {
            $unavailableReason = 'developer_banned';
        } elseif (! $isPublished) {
            $unavailableReason = 'not_published';
        } elseif (! $hasApk) {
            $unavailableReason = 'apk_missing';
        }

        $hasUpdate = false;
        if ($installedVersionCode !== null && $latestVersionCode !== null) {
            $hasUpdate = $installedVersionCode < $latestVersionCode;
        }

        return array_merge($base, [
            'purchase_id' => $sale->id,
            'purchase_price' => (float) $sale->price,
            'purchase_currency' => $sale->currency,
            'developer_revenue' => (float) ($sale->developer_revenue ?? 0),
            'platform_revenue' => (float) ($sale->platform_revenue ?? 0),
            'platform_fee_percent' => $sale->platform_fee_percent,
            'order_id' => $sale->order_id,
            'is_refunded' => (bool) $sale->refunded_at,
            'confirmed_at' => optional($sale->confirmed_at ?? $sale->created_at)?->toIso8601String(),
            'refunded_at' => optional($sale->refunded_at)?->toIso8601String(),
            'refund_reason' => $sale->refund_reason,
            'package_name' => $packageName,
            'latest_version' => $latestApk?->version,
            'latest_version_code' => $latestVersionCode,
            'purchased_at' => optional($sale->confirmed_at ?? $sale->created_at)?->toIso8601String(),
            'has_update' => $hasUpdate,
            'is_available' => $isAvailable,
            'unavailable_reason' => $unavailableReason,
        ]);
    }

    /**
     * Берем самый свежий APK по version_code/версии
     */
    private function getLatestApkFile($watchface)
    {
        if (! $watchface->relationLoaded('files')) {
            $watchface->load('files.upload');
        }

        return $watchface->files
            ->where('type', 'apk')
            ->sortByDesc(function ($file) {
                $code = $file->version_code ?? -1;
                $version = $file->version ?? '';

                return sprintf('%020d_%s_%010d', $code, $version, $file->id);
            })
            ->first();
    }

    /**
     * URL иконки (квадрат, предпочтительно thumbnail, HTTPS)
     */
    private function getIconUrl($watchface): ?string
    {
        if (! $watchface->relationLoaded('files')) {
            $watchface->load('files.upload');
        }

        $iconFile = $watchface->files
            ->where('type', 'icon')
            ->sortByDesc('id')
            ->first();

        if (! $iconFile) {
            return null;
        }

        $url = $iconFile->thumbnail_url ?? $iconFile->url;

        return $this->forceHttps($url);
    }

    /**
     * Принудительно переключает http → https, если URL задан
     */
    private function forceHttps(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        if (str_starts_with($url, 'http://')) {
            return 'https://'.substr($url, 7);
        }

        return $url;
    }

    /**
     * Гарантирует наличие package_name: берем из watchface, иначе из APK и сохраняем
     */
    private function resolvePackageName($watchface, $latestApk): ?string
    {
        if (! empty($watchface->package_name)) {
            return $watchface->package_name;
        }

        if (! $latestApk || ! $latestApk->upload) {
            return null;
        }

        $filePath = $this->findApkPath($latestApk->upload);
        if (! $filePath) {
            return null;
        }

        $pythonScript = base_path('parse_apk.py');
        if (! file_exists($pythonScript)) {
            return null;
        }

        $output = @shell_exec("python3 \"$pythonScript\" \"$filePath\" 2>&1");
        if (! $output) {
            return null;
        }

        $parsed = json_decode(trim($output), true);
        $packageName = $parsed['package_name'] ?? null;

        if ($packageName) {
            // Сохраняем в модели, чтобы больше не парсить
            $watchface->package_name = $packageName;
            $watchface->save();
        }

        return $packageName;
    }

    /**
     * Возвращает путь к APK на диске (ищем по нескольким вариантам)
     */
    private function findApkPath($upload): ?string
    {
        $candidates = [];

        if (! empty($upload->optimized_filename)) {
            $candidates[] = Storage::disk('public')->path('uploads/'.$upload->optimized_filename);
        }

        if (! empty($upload->filename)) {
            $candidates[] = Storage::disk('public')->path('uploads/'.$upload->filename);
            $candidates[] = Storage::disk('public')->path($upload->filename);
        }

        foreach ($candidates as $path) {
            if ($path && file_exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Преобразование версии из строки в целочисленный versionCode
     */
    private function normalizeVersionCode(?string $version): ?int
    {
        if ($version === null) {
            return null;
        }

        if (is_numeric($version)) {
            return (int) $version;
        }

        $digits = preg_replace('/\D/', '', $version);

        return $digits !== '' ? (int) $digits : null;
    }

    /**
     * Возвращает последний загруженный файл указанного типа
     */
    private function getLatestFileUrl($watchface, string $type): ?string
    {
        $file = $watchface->files
            ->where('type', $type)
            ->sortByDesc('id')
            ->first();

        return $file ? $file->url : null;
    }

    /**
     * Убираем будущие или завершенные скидки из публичных ответов.
     */
    private function maskInactiveDiscount($watchface)
    {
        if (! $watchface) {
            return $watchface;
        }

        if (method_exists($watchface, 'hasActiveDiscount') && ! $watchface->hasActiveDiscount()) {
            $watchface->discount_price = null;
            $watchface->discount_percent = null;
        }

        return $watchface;
    }

    private function getRatingSummary($watchface): array
    {
        $average = $watchface->rating_avg
            ?? $watchface->average_rating
            ?? $watchface->ratings_avg_rating
            ?? null;

        if ($average !== null) {
            $average = round((float) $average, 2);
        }

        $count = $watchface->rating_count
            ?? $watchface->ratings_count
            ?? null;

        return [$average, $count !== null ? (int) $count : null];
    }
}
