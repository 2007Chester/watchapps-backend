<?php

namespace App\Http\Controllers;

use App\Models\TinkoffCallback;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use App\Services\BonusService;
use App\Services\TinkoffPaymentService;
use App\Support\DeveloperSaleTelegramNotifier;
use App\Support\WatchfacePricing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentCallbackController extends Controller
{
    public function __construct(
        private TinkoffPaymentService $tinkoffPaymentService,
        private BonusService $bonusService
    ) {}

    /**
     * Приём callback от Тинькофф по протоколу HTTP.
     * URL: /api/payments/tinkoff/callback
     */
    public function tinkoff(Request $request)
    {
        $payload = $request->all();

        // Получаем реальный IP клиента (учитываем reverse proxy)
        $clientIp = $this->getRealClientIp($request);

        // ЗАЩИТА: Блокируем локальные запросы ТОЛЬКО если это действительно локальный запрос
        // (не через proxy от внешнего источника)
        $localIps = ['127.0.0.1', '::1', 'localhost'];
        $isLocalRequest = in_array($clientIp, $localIps, true);

        // Проверяем заголовки proxy - если есть X-Forwarded-For, значит это внешний запрос через proxy
        $forwardedFor = $request->header('X-Forwarded-For');
        $realIp = $request->header('X-Real-IP');
        $isThroughProxy = ! empty($forwardedFor) || ! empty($realIp);

        // Блокируем только если это локальный запрос БЕЗ proxy заголовков
        if ($isLocalRequest && ! $isThroughProxy) {
            Log::warning('Tinkoff callback: blocked direct local request', [
                'ip' => $clientIp,
                'order_id' => $payload['OrderId'] ?? $payload['orderId'] ?? null,
                'status' => $payload['Status'] ?? $payload['status'] ?? null,
                'headers' => [
                    'x-forwarded-for' => $forwardedFor,
                    'x-real-ip' => $realIp,
                ],
            ]);

            return response('OK', 403)->header('Content-Type', 'text/plain; charset=utf-8');
        }

        $token = $payload['Token'] ?? $payload['token'] ?? null;
        $expectedToken = $this->generateTinkoffToken($payload);
        $tokenValid = $expectedToken && $token && hash_equals($expectedToken, $token);

        $callback = TinkoffCallback::create([
            'order_id' => $payload['OrderId'] ?? $payload['orderId'] ?? null,
            'payment_id' => $payload['PaymentId'] ?? $payload['paymentId'] ?? null,
            'status' => $payload['Status'] ?? $payload['status'] ?? null,
            'success' => filter_var($payload['Success'] ?? $payload['success'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'error_code' => $payload['ErrorCode'] ?? $payload['errorCode'] ?? null,
            'message' => $payload['Message'] ?? $payload['message'] ?? null,
            'amount' => isset($payload['Amount']) ? (int) $payload['Amount'] : (isset($payload['amount']) ? (int) $payload['amount'] : null),
            'token' => $token,
            'token_valid' => (bool) $tokenValid,
            'payload' => $payload,
            'headers' => $request->headers->all(),
            'ip' => $request->ip(),
        ]);

        if (! $tokenValid) {
            Log::warning('Tinkoff callback: invalid token', [
                'order_id' => $callback->order_id,
                'payment_id' => $callback->payment_id,
                'ip' => $clientIp,
            ]);
        }

        $normalizedStatus = strtoupper((string) ($callback->status ?? ''));

        // Важно: поле Success в callback'е Тинькофф не используем как признак успешной оплаты.
        // Фиксируем покупку только по финальному статусу, иначе возможны ложные "покупки" при REJECTED/ошибках.
        $successStatuses = ['CONFIRMED', 'AUTHORIZED_AND_CONFIRM'];
        $failStatuses = ['REJECTED', 'DEADLINE_EXPIRED'];
        $refundStatuses = ['CANCELED', 'CANCELLED', 'REVERSED', 'PARTIAL_REVERSED', 'REFUNDED'];
        // Для VIP Recurrent родительский платёж иногда приходит как AUTHORIZED
        $vipSuccessStatuses = ['CONFIRMED', 'AUTHORIZED_AND_CONFIRM', 'AUTHORIZED'];

        // КРИТИЧЕСКАЯ ЗАЩИТА: Обрабатываем callback ТОЛЬКО если подпись валидна
        if ($tokenValid) {
            $orderId = (string) ($callback->order_id ?? '');
            $isVipOrder = str_starts_with($orderId, 'vip-');
            $okStatuses = $isVipOrder ? $vipSuccessStatuses : $successStatuses;

            if (in_array($normalizedStatus, $okStatuses, true)) {
                if ($isVipOrder) {
                    $rebillId = $payload['RebillId'] ?? $payload['rebillId'] ?? null;
                    app(\App\Services\VipSubscriptionService::class)->handlePaymentSuccess(
                        $orderId,
                        $callback->payment_id ? (string) $callback->payment_id : null,
                        $rebillId ? (string) $rebillId : null,
                        $callback->amount !== null ? (int) $callback->amount : null
                    );
                } else {
                    $this->storeSaleFromOrderId($callback->order_id, $callback->amount);
                }
            } elseif (in_array($normalizedStatus, $refundStatuses, true)) {
                // ДОПОЛНИТЕЛЬНАЯ ЗАЩИТА: Логируем возвраты для мониторинга
                Log::warning('Tinkoff callback: refund received', [
                    'order_id' => $callback->order_id,
                    'status' => $normalizedStatus,
                    'ip' => $clientIp,
                    'payment_id' => $callback->payment_id,
                ]);
                if ($isVipOrder) {
                    app(\App\Services\VipSubscriptionService::class)->handlePaymentRefund(
                        (string) $callback->order_id,
                        $normalizedStatus
                    );
                } else {
                    $this->markSaleAsRefunded($callback->order_id, $normalizedStatus);
                }
            } elseif (in_array($normalizedStatus, $failStatuses, true)) {
                Log::info('Tinkoff callback finished with fail status', [
                    'order_id' => $callback->order_id,
                    'status' => $normalizedStatus,
                ]);
            }
        } else {
            // Логируем невалидные callback с подозрительными статусами
            if (in_array($normalizedStatus, $refundStatuses, true)) {
                Log::error('Tinkoff callback: BLOCKED refund with invalid token', [
                    'order_id' => $callback->order_id,
                    'status' => $normalizedStatus,
                    'ip' => $clientIp,
                    'payment_id' => $callback->payment_id,
                ]);
            }
        }

        // eacq: на NotificationURL нужен HTTP 200 и тело ровно «OK» (text/plain).
        return response('OK', 200)->header('Content-Type', 'text/plain; charset=utf-8');
    }

    /**
     * Публичный статус по order_id (используется на страницах success/fail).
     */
    public function status(Request $request)
    {
        $request->validate([
            'order_id' => 'required|string',
        ]);

        $orderId = $request->string('order_id');
        $callback = TinkoffCallback::where('order_id', $orderId)
            ->orderByDesc('id')
            ->first();

        if (! $callback) {
            return response()->json([
                'success' => true,
                'data' => null,
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'order_id' => $callback->order_id,
                'payment_id' => $callback->payment_id,
                'status' => $callback->status,
                'tinkoff_success' => (bool) $callback->success,
                'error_code' => $callback->error_code,
                'message' => $callback->message,
                'amount' => $callback->amount,
            ],
        ]);
    }

    /**
     * Ручной возврат/отмена по order_id (использует PaymentId).
     */
    public function refund(Request $request)
    {
        $request->validate([
            'order_id' => 'required|string',
            'amount' => 'nullable|integer|min:1', // в копейках
        ]);

        $orderId = $request->string('order_id');
        $amount = $request->integer('amount') ?: null;

        $result = $this->tinkoffPaymentService->refund($orderId, $amount);

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Не удалось выполнить возврат',
                'details' => $result['details'] ?? null,
                'error_code' => $result['error_code'] ?? null,
            ], $result['code'] ?? 422);
        }

        // Помечаем покупку / VIP как возвращённые
        if (str_starts_with((string) $orderId, 'vip-')) {
            app(\App\Services\VipSubscriptionService::class)->handlePaymentRefund(
                (string) $orderId,
                'MANUAL_REFUND'
            );
        } else {
            $this->markSaleAsRefunded($orderId, 'MANUAL_REFUND');
        }

        return response()->json([
            'success' => true,
            'data' => $result['data'] ?? null,
        ]);
    }

    /**
     * Ручное подтверждение покупки по OrderId после возврата с SuccessURL.
     * Используется, если callback от Тинькофф не дошёл.
     */
    public function confirm(Request $request)
    {
        $request->validate([
            'order_id' => 'required|string',
        ]);

        $user = $request->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Auth required'], 401);
        }

        $orderId = (string) $request->string('order_id');

        // VIP-подписка конструктора
        if (str_starts_with($orderId, 'vip-')) {
            return $this->confirmVipOrder($request, $user, $orderId);
        }

        $parsed = $this->parseOrderId($orderId);
        if (! $parsed) {
            return response()->json(['success' => false, 'message' => 'Invalid OrderId'], 422);
        }

        if ($parsed['user_id'] !== $user->id) {
            return response()->json(['success' => false, 'message' => 'Order does not belong to this user'], 403);
        }

        // Проверяем, что по этому order_id есть успешный callback от Тинькофф
        $callback = TinkoffCallback::where('order_id', $orderId)
            ->orderByDesc('id')
            ->first();

        // Подтверждаем покупку только по финальному успешному статусу.
        $successStatuses = ['CONFIRMED', 'AUTHORIZED_AND_CONFIRM'];
        $statusUpper = strtoupper((string) ($callback->status ?? ''));

        if (! $callback || ! in_array($statusUpper, $successStatuses, true)) {
            $alreadyStored = WatchfaceSale::active()
                ->where('watchface_id', $parsed['watchface_id'])
                ->where('user_id', $user->id)
                ->exists();

            if ($alreadyStored) {
                return response()->json([
                    'success' => true,
                    'message' => 'Оплата уже подтверждена',
                ]);
            }

            // Fallback: запрашиваем статус у Тинькофф напрямую, если callback задержался
            $state = $this->tinkoffPaymentService->getStateByOrderId($orderId);
            if ($state['success'] ?? false) {
                $stateStatus = strtoupper((string) ($state['status'] ?? ''));
                if (in_array($stateStatus, $successStatuses, true)) {
                    $stateAmount = isset($state['data']['Amount']) ? (int) $state['data']['Amount'] : null;
                    $this->storeSaleFromOrderId($orderId, $stateAmount);

                    return response()->json(['success' => true]);
                }

                $failStatuses = ['REJECTED', 'DEADLINE_EXPIRED'];
                if (in_array($stateStatus, $failStatuses, true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Оплата отклонена: '.$stateStatus,
                    ], 422);
                }
            }

            return response()->json([
                'success' => false,
                'processing' => true,
                'message' => 'Оплата обрабатывается, попробуйте обновить страницу через минуту.',
            ], 202);
        }

        $this->storeSaleFromOrderId($orderId, $callback->amount);

        return response()->json(['success' => true]);
    }

    /**
     * Подтверждение VIP-платежа (родительский или Charge).
     */
    private function confirmVipOrder(Request $request, User $user, string $orderId)
    {
        $userIdFromOrder = null;
        if (preg_match('/^vip-user-(\d+)-/', $orderId, $m)) {
            $userIdFromOrder = (int) $m[1];
        } elseif (preg_match('/^vip-charge-(\d+)-/', $orderId, $m)) {
            $sub = \App\Models\VipSubscription::find((int) $m[1]);
            $userIdFromOrder = $sub?->user_id;
        }

        if ($userIdFromOrder !== $user->id) {
            return response()->json(['success' => false, 'message' => 'Order does not belong to this user'], 403);
        }

        $callback = TinkoffCallback::where('order_id', $orderId)
            ->orderByDesc('id')
            ->first();

        $vipSuccessStatuses = ['CONFIRMED', 'AUTHORIZED_AND_CONFIRM', 'AUTHORIZED'];
        $statusUpper = strtoupper((string) ($callback->status ?? ''));

        if ($user->fresh()->isVip() && $callback && in_array($statusUpper, $vipSuccessStatuses, true)) {
            return response()->json([
                'success' => true,
                'message' => 'VIP уже активен',
            ]);
        }

        if (! $callback || ! in_array($statusUpper, $vipSuccessStatuses, true)) {
            $state = $this->tinkoffPaymentService->getStateByOrderId($orderId);
            if ($state['success'] ?? false) {
                $stateStatus = strtoupper((string) ($state['status'] ?? ''));
                if (in_array($stateStatus, $vipSuccessStatuses, true)) {
                    $rebillId = $state['data']['RebillId'] ?? null;
                    $stateAmount = isset($state['data']['Amount']) ? (int) $state['data']['Amount'] : null;
                    $paymentId = isset($state['data']['PaymentId']) ? (string) $state['data']['PaymentId'] : ($callback->payment_id ?? null);
                    app(\App\Services\VipSubscriptionService::class)->handlePaymentSuccess(
                        $orderId,
                        $paymentId,
                        $rebillId ? (string) $rebillId : null,
                        $stateAmount
                    );

                    return response()->json(['success' => true]);
                }
            }

            return response()->json([
                'success' => false,
                'processing' => true,
                'message' => 'Оплата обрабатывается, попробуйте обновить через минуту.',
            ], 202);
        }

        $payload = is_array($callback->payload) ? $callback->payload : [];
        $rebillId = $payload['RebillId'] ?? $payload['rebillId'] ?? null;
        app(\App\Services\VipSubscriptionService::class)->handlePaymentSuccess(
            $orderId,
            $callback->payment_id ? (string) $callback->payment_id : null,
            $rebillId ? (string) $rebillId : null,
            $callback->amount !== null ? (int) $callback->amount : null
        );

        return response()->json(['success' => true]);
    }

    /**
     * OrderId имеет формат: wf-{watchface_id}-user-{user_id}-{timestamp}
     */
    private function storeSaleFromOrderId(?string $orderId, ?int $amount): void
    {
        $parsed = $this->parseOrderId($orderId, $amount);
        if (! $parsed) {
            return;
        }

        $watchface = Watchface::find($parsed['watchface_id']);
        if (! $watchface) {
            Log::warning('storeSaleFromOrderId: watchface not found', ['order_id' => $orderId, 'watchface_id' => $parsed['watchface_id']]);

            return;
        }

        $amountRub = $this->resolveAmountRub($parsed['watchface_id'], $orderId, $parsed['amount']);
        $bonusContext = $this->resolveOrderBonusContext($orderId);
        $watchfacePrice = $this->resolveWatchfacePriceForOrder($watchface, $bonusContext);
        $plannedSpendPoints = max(0, (int) ($bonusContext['planned_spend_points'] ?? 0));
        $orderCashAmount = isset($bonusContext['cash_amount'])
            ? round(max(0, (float) $bonusContext['cash_amount']), 2)
            : round(max(0, $amountRub), 2);
        $currency = WatchfacePricing::normalizeCurrency($bonusContext['currency'] ?? null)
            ?: WatchfacePricing::DEFAULT_CURRENCY;
        [$developerRevenue, $platformRevenue, $feePercent] = WatchfaceSale::calculateRevenueParts($orderCashAmount);

        $sale = DB::transaction(function () use (
            $orderId,
            $parsed,
            $watchface,
            $developerRevenue,
            $platformRevenue,
            $feePercent,
            $orderCashAmount,
            $watchfacePrice,
            $plannedSpendPoints,
            $currency
        ) {
            $sale = WatchfaceSale::query()
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();

            // Важная защита: повторные/поздние callback для уже подтвержденной продажи
            // не должны снова запускать бонусные операции.
            if ($sale && $sale->confirmed_at) {
                return $sale;
            }

            if (! $sale) {
                $sale = WatchfaceSale::query()->create([
                    'order_id' => $orderId,
                    'bonus_spent_points' => $plannedSpendPoints > 0 ? $plannedSpendPoints : null,
                    'watchface_id' => $parsed['watchface_id'],
                    'user_id' => $parsed['user_id'],
                    'developer_id' => $watchface->developer_id,
                    'price' => $orderCashAmount,
                    'currency' => $currency,
                    'developer_revenue' => $developerRevenue,
                    'platform_revenue' => $platformRevenue,
                    'platform_fee_percent' => $feePercent,
                    'confirmed_at' => now(),
                ]);
            } else {
                $sale->forceFill([
                    'watchface_id' => $parsed['watchface_id'],
                    'user_id' => $parsed['user_id'],
                    'developer_id' => $watchface->developer_id,
                    'price' => $orderCashAmount,
                    'currency' => $currency,
                    'bonus_spent_points' => $plannedSpendPoints > 0 ? $plannedSpendPoints : null,
                    'developer_revenue' => $developerRevenue,
                    'platform_revenue' => $platformRevenue,
                    'platform_fee_percent' => $feePercent,
                    'confirmed_at' => now(),
                ])->save();
            }

            $this->bonusService->applySpendForOrder(
                (int) $parsed['user_id'],
                $plannedSpendPoints,
                sprintf('purchase:%s:spend', $orderId),
                $orderId,
                [
                    'source' => 'payment_confirmation',
                    'watchface_id' => (int) $parsed['watchface_id'],
                    'watchface_price' => round($watchfacePrice, 2),
                    'cash_amount' => round($orderCashAmount, 2),
                ]
            );

            $emailVerified = User::query()
                ->whereKey((int) $parsed['user_id'])
                ->whereNotNull('email_verified_at')
                ->exists();

            if ($emailVerified) {
                $this->bonusService->applyAccrualForOrder(
                    (int) $parsed['user_id'],
                    $orderCashAmount,
                    sprintf('purchase:%s:accrual', $orderId),
                    $orderId,
                    [
                        'source' => 'payment_confirmation',
                        'watchface_id' => (int) $parsed['watchface_id'],
                        'watchface_price' => round($watchfacePrice, 2),
                        'cash_amount' => round($orderCashAmount, 2),
                    ]
                );
            }

            return $sale;
        });

        if ((float) $sale->price > 0) {
            DeveloperSaleTelegramNotifier::dispatchIfNeeded($sale);
        }
    }

    /**
     * Помечаем покупку как возвращенную.
     */
    private function markSaleAsRefunded(?string $orderId, ?string $reason = null): void
    {
        if (! $orderId) {
            return;
        }

        DB::transaction(function () use ($orderId, $reason) {
            $sale = WatchfaceSale::query()
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();

            if (! $sale) {
                $parsed = $this->parseOrderId($orderId, null);
                if ($parsed) {
                    $sale = WatchfaceSale::query()
                        ->where('watchface_id', $parsed['watchface_id'])
                        ->where('user_id', $parsed['user_id'])
                        ->orderByDesc('id')
                        ->lockForUpdate()
                        ->first();
                }
            }

            if (! $sale || $sale->refunded_at) {
                return;
            }

            $this->bonusService->handleRefund(
                (int) $sale->user_id,
                (string) $orderId,
                sprintf('refund:%s:return_spend', $orderId),
                sprintf('refund:%s:reverse_accrual', $orderId),
                [
                    'source' => 'payment_refund',
                    'reason' => $reason,
                    'sale_id' => (int) $sale->id,
                ]
            );

            $sale->forceFill([
                'refunded_at' => now(),
                'refund_reason' => $reason,
            ])->save();
        });
    }

    /**
     * Разбор OrderId wf-{watchface_id}-user-{user_id}-{timestamp}
     */
    private function parseOrderId(?string $orderId, ?int $amountCents = null): ?array
    {
        if (! $orderId) {
            return null;
        }

        $matches = [];
        if (! preg_match('/^wf-(\d+)-user-(\d+)-(\d+)$/', $orderId, $matches)) {
            return null;
        }

        $watchfaceId = (int) $matches[1];
        $userId = (int) $matches[2];

        if ($watchfaceId <= 0 || $userId <= 0) {
            return null;
        }

        return [
            'watchface_id' => $watchfaceId,
            'user_id' => $userId,
            'amount' => $amountCents ? $amountCents / 100 : null,
        ];
    }

    /**
     * Получить реальный IP клиента (учитывая reverse proxy)
     */
    private function getRealClientIp(Request $request): string
    {
        // Проверяем заголовки proxy в порядке приоритета
        $headers = [
            'X-Forwarded-For',
            'X-Real-IP',
            'CF-Connecting-IP', // Cloudflare
            'True-Client-IP',
            'X-Client-IP',
        ];

        foreach ($headers as $header) {
            $value = $request->header($header);
            if (! empty($value)) {
                // X-Forwarded-For может содержать несколько IP через запятую
                // Берем первый (клиентский)
                $ips = explode(',', $value);
                $ip = trim($ips[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }

        // Если заголовков нет, возвращаем IP из request
        return $request->ip() ?? '0.0.0.0';
    }

    /**
     * Генерация подписи Тинькофф согласно документации:
     * добавляем Password, сортируем по ключу, конкатенируем значения и хэшируем SHA-256.
     */
    private function generateTinkoffToken(array $payload): ?string
    {
        $password = config('services.tinkoff.password') ?? env('TINKOFF_PASSWORD');

        if (! $password) {
            return null;
        }

        $data = [];
        foreach ($payload as $key => $value) {
            // Токен из запроса не включаем в расчёт; вложенные объекты (DATA/Receipt) — тоже.
            if (strcasecmp($key, 'Token') === 0 || is_array($value)) {
                continue;
            }
            $data[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        $data['Password'] = $password;

        ksort($data, SORT_STRING);

        return hash('sha256', implode('', $data));
    }

    /**
     * Определить сумму в рублях: приоритет — amount из callback, затем amount из сохранённого INIT, затем цена watchface.
     */
    private function resolveAmountRub(int $watchfaceId, ?string $orderId, ?float $amountRubFromParse): float
    {
        // Если уже есть рублевая сумма из parse (Amount/100)
        if ($amountRubFromParse !== null) {
            return (float) $amountRubFromParse;
        }

        // Пробуем взять amount (в копейках) из последнего TinkoffCallback с этим order_id
        if ($orderId) {
            $cb = TinkoffCallback::where('order_id', $orderId)->orderByDesc('id')->first();
            if ($cb && $cb->amount) {
                return $cb->amount / 100;
            }

            $initCb = TinkoffCallback::query()
                ->where('order_id', $orderId)
                ->where('status', 'INIT')
                ->orderByDesc('id')
                ->first();
            $initPayload = (array) ($initCb?->payload ?? []);
            if (isset($initPayload['cash_amount'])) {
                return round((float) $initPayload['cash_amount'], 2);
            }
        }

        // Фолбэк — цена watchface
        $wf = Watchface::find($watchfaceId);

        return $wf ? (float) $wf->price : 0.0;
    }

    private function resolveOrderBonusContext(?string $orderId): array
    {
        if (! $orderId) {
            return [];
        }

        $callback = TinkoffCallback::query()
            ->where('order_id', $orderId)
            ->where('status', 'INIT')
            ->orderByDesc('id')
            ->first();

        $payload = (array) ($callback?->payload ?? []);
        $context = $payload['bonus_context'] ?? [];

        return is_array($context) ? $context : [];
    }

    private function resolveWatchfacePriceForOrder(Watchface $watchface, array $bonusContext): float
    {
        if (isset($bonusContext['watchface_price'])) {
            return round((float) $bonusContext['watchface_price'], 2);
        }

        $price = (float) $watchface->price;
        if ($watchface->hasActiveDiscount() && $watchface->discount_price > 0) {
            $price = (float) $watchface->discount_price;
        }

        return round($price, 2);
    }
}
