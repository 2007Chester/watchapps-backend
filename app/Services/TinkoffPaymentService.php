<?php

namespace App\Services;

use App\Models\TinkoffCallback;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class TinkoffPaymentService
{
    /** Limit the extra CA to the bank's production endpoint. */
    public static function httpClient(int $timeout, string $apiBase = 'https://securepay.tinkoff.ru'): PendingRequest
    {
        $request = Http::timeout($timeout)->withoutRedirecting();
        if ($apiBase === 'https://securepay.tinkoff.ru') {
            $request->withOptions(['verify' => base_path('ops/certs/russian_trusted_root_ca.crt')]);
        }

        return $request;
    }

    /**
     * Init платежа в Т‑Банк (eacq API: https://developer.tbank.ru/eacq/api/init).
     *
     * @param  array{
     *   amount_kopecks:int,
     *   order_id:string,
     *   description:string,
     *   email?:string|null,
     *   success_url:string,
     *   fail_url:string,
     *   notification_url?:string|null,
     *   recurrent?:bool,
     *   customer_key?:string|null,
     *   operation_initiator_type?:string|null,
     *   receipt_item_name?:string|null,
     *   extra_payload?:array|null
     * }  $params
     * @return array{success:bool,message?:string,payment_url?:string|null,payment_id?:string|null,order_id?:string,data?:mixed,code?:int}
     */
    public function initPayment(array $params): array
    {
        $terminalKey = config('services.tinkoff.terminal_key');
        $password = config('services.tinkoff.password');
        $apiBase = rtrim((string) config('services.tinkoff.api_base', 'https://securepay.tinkoff.ru'), '/');

        if (! $terminalKey || ! $password) {
            return [
                'success' => false,
                'message' => 'Tinkoff не настроен (нет TerminalKey/Password)',
                'code' => 500,
            ];
        }

        $amount = (int) $params['amount_kopecks'];
        $orderId = (string) $params['order_id'];
        $description = (string) ($params['description'] ?? 'Watch Apps');
        $email = $params['email'] ?: 'support@watchapps.ru';
        $itemName = mb_substr((string) ($params['receipt_item_name'] ?? $description), 0, 128);
        $notificationUrl = $params['notification_url']
            ?? 'https://watchapps.ru/api/payments/tinkoff/callback';

        $payload = [
            'TerminalKey' => $terminalKey,
            'Amount' => $amount,
            'OrderId' => $orderId,
            'Description' => $description,
            'NotificationURL' => $notificationUrl,
            'SuccessURL' => (string) $params['success_url'],
            'FailURL' => (string) $params['fail_url'],
            'Language' => 'ru',
            'Receipt' => [
                'Email' => $email,
                'Taxation' => 'osn',
                'Items' => [
                    [
                        'Name' => $itemName,
                        'Price' => $amount,
                        'Quantity' => 1,
                        'Amount' => $amount,
                        'Tax' => 'none',
                        'PaymentMethod' => 'full_prepayment',
                        'PaymentObject' => 'service',
                    ],
                ],
            ],
        ];

        if (! empty($params['recurrent'])) {
            // Родительский CC-платёж (сохранение карты для подписки).
            $payload['Recurrent'] = 'Y';
            $customerKey = (string) ($params['customer_key'] ?? '');
            if ($customerKey === '') {
                return [
                    'success' => false,
                    'message' => 'CustomerKey обязателен для Recurrent',
                    'code' => 422,
                ];
            }
            $payload['CustomerKey'] = $customerKey;
            // CIT CC — клиент инициирует сохранение карты (eacq OperationInitiatorType).
            $payload['OperationInitiatorType'] = (string) ($params['operation_initiator_type'] ?? '1');
        } else {
            $payload['PayType'] = 'O';
            $initiator = trim((string) ($params['operation_initiator_type'] ?? ''));
            if ($initiator !== '') {
                // Для автопродления подписки: MIT COF Recurring = R.
                $payload['OperationInitiatorType'] = $initiator;
            }
        }

        $payload['Token'] = $this->generateInitToken($payload, $password);

        try {
            $response = self::httpClient(15, $apiBase)->post($apiBase.'/v2/Init', $payload);
            $data = $response->json();
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Ошибка сети при обращении к Тинькофф: '.$e->getMessage(),
                'code' => 500,
            ];
        }

        if (! $response->successful() || empty($data['Success'])) {
            return [
                'success' => false,
                'message' => $data['Message'] ?? 'Не удалось создать платеж в Тинькофф',
                'details' => $data['Details'] ?? null,
                'error_code' => $data['ErrorCode'] ?? null,
                'data' => $data,
                'code' => 422,
            ];
        }

        return [
            'success' => true,
            'payment_url' => $data['PaymentURL'] ?? null,
            'payment_id' => isset($data['PaymentId']) ? (string) $data['PaymentId'] : null,
            'order_id' => $orderId,
            'data' => $data,
        ];
    }

    /**
     * Рекуррентное списание по сохранённому RebillId.
     *
     * @return array{success:bool,message?:string,data?:mixed,status?:string|null,code?:int}
     */
    public function charge(string $paymentId, string $rebillId): array
    {
        $terminalKey = config('services.tinkoff.terminal_key');
        $password = config('services.tinkoff.password');
        $apiBase = rtrim((string) config('services.tinkoff.api_base', 'https://securepay.tinkoff.ru'), '/');

        if (! $terminalKey || ! $password) {
            return [
                'success' => false,
                'message' => 'Tinkoff не настроен (TerminalKey/Password)',
                'code' => 500,
            ];
        }

        $payload = [
            'TerminalKey' => $terminalKey,
            'PaymentId' => $paymentId,
            'RebillId' => $rebillId,
        ];
        $payload['Token'] = $this->generateSimpleToken($payload, $password);

        try {
            $response = self::httpClient(20, $apiBase)->post($apiBase.'/v2/Charge', $payload);
            $data = $response->json();
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Ошибка запроса Charge к Тинькофф: '.$e->getMessage(),
                'code' => 500,
            ];
        }

        if (! $response->successful() || empty($data['Success'])) {
            return [
                'success' => false,
                'message' => $data['Message'] ?? 'Тинькофф Charge вернул ошибку',
                'details' => $data['Details'] ?? null,
                'error_code' => $data['ErrorCode'] ?? null,
                'data' => $data,
                'code' => 422,
            ];
        }

        return [
            'success' => true,
            'status' => $data['Status'] ?? null,
            'data' => $data,
        ];
    }

    /**
     * Токен для Init (Receipt исключается из подписи).
     */
    public function generateInitToken(array $params, string $password): string
    {
        $data = $params;
        unset($data['Token'], $data['Receipt'], $data['DATA']);
        $data['Password'] = $password;
        ksort($data, SORT_STRING);
        foreach ($data as $key => $value) {
            if (is_bool($value)) {
                $data[$key] = $value ? 'true' : 'false';
            } elseif (is_array($value)) {
                unset($data[$key]);
            } else {
                $data[$key] = (string) $value;
            }
        }

        return hash('sha256', implode('', $data));
    }

    /**
     * Выполняет возврат средств или отмену платежа в Тинькофф по order_id.
     *
     * @param  int|null  $amount  Копейки. Если null — будет использовано значение из последнего callback'а.
     * @return array{success:bool,message?:string,details?:mixed,error_code?:string,code?:int,data?:mixed}
     */
    public function refund(string $orderId, ?int $amount = null): array
    {
        $record = TinkoffCallback::where('order_id', $orderId)
            ->whereNotNull('payment_id')
            ->orderByDesc('id')
            ->first();

        if (! $record || ! $record->payment_id) {
            return [
                'success' => false,
                'message' => 'PaymentId не найден для этого order_id',
                'code' => 404,
            ];
        }

        $terminalKey = config('services.tinkoff.terminal_key');
        $password = config('services.tinkoff.password');

        if (! $terminalKey || ! $password) {
            return [
                'success' => false,
                'message' => 'Tinkoff не настроен (TerminalKey/Password)',
                'code' => 500,
            ];
        }

        $normalizedStatus = strtoupper((string) ($record->status ?? ''));
        $amountToUse = $amount ?: $record->amount;
        $cancelStatuses = ['NEW', 'FORM_SHOWED', 'AUTHORIZED', 'AUTHORIZED_AND_WAITING_FOR_CONFIRMATION'];
        if (in_array($normalizedStatus, $cancelStatuses, true)) {
            $amountToUse = null;
        }

        $result = $this->sendRefundOrCancelRequest(
            paymentId: $record->payment_id,
            amount: $amountToUse,
            terminalKey: $terminalKey,
            password: $password
        );

        if (! $result['success'] && $amountToUse !== null) {
            $fallback = $this->sendRefundOrCancelRequest(
                paymentId: $record->payment_id,
                amount: null,
                terminalKey: $terminalKey,
                password: $password
            );
            if ($fallback['success']) {
                return $fallback;
            }
        }

        return $result;
    }

    /**
     * Получить состояние платежа по order_id (через PaymentId из callback'ов).
     *
     * @return array{success:bool,message?:string,details?:mixed,error_code?:string,code?:int,status?:string,data?:mixed}
     */
    public function getStateByOrderId(string $orderId): array
    {
        $record = TinkoffCallback::where('order_id', $orderId)
            ->whereNotNull('payment_id')
            ->orderByDesc('id')
            ->first();

        if (! $record || ! $record->payment_id) {
            return [
                'success' => false,
                'message' => 'PaymentId не найден для этого order_id',
                'code' => 404,
            ];
        }

        $terminalKey = config('services.tinkoff.terminal_key');
        $password = config('services.tinkoff.password');

        if (! $terminalKey || ! $password) {
            return [
                'success' => false,
                'message' => 'Tinkoff не настроен (TerminalKey/Password)',
                'code' => 500,
            ];
        }

        return $this->sendGetStateRequest(
            paymentId: $record->payment_id,
            terminalKey: $terminalKey,
            password: $password
        );
    }

    private function generateSimpleToken(array $params, string $password): string
    {
        $data = $params;
        unset($data['Token']);
        $data['Password'] = $password;
        ksort($data, SORT_STRING);
        foreach ($data as $k => $v) {
            $data[$k] = (string) $v;
        }

        return hash('sha256', implode('', $data));
    }

    private function sendRefundOrCancelRequest(string $paymentId, ?int $amount, string $terminalKey, string $password): array
    {
        $payload = [
            'TerminalKey' => $terminalKey,
            'PaymentId' => $paymentId,
        ];

        $url = 'https://securepay.tinkoff.ru/v2/Cancel';
        if ($amount) {
            $payload['Amount'] = (int) $amount;
            $url = 'https://securepay.tinkoff.ru/v2/Refund';
        }

        $payload['Token'] = $this->generateSimpleToken($payload, $password);

        try {
            $resp = self::httpClient(10)->post($url, $payload);
            $data = $resp->json();
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Ошибка запроса к Тинькофф: '.$e->getMessage(),
                'code' => 500,
            ];
        }

        if (! $resp->successful() || empty($data['Success'])) {
            return [
                'success' => false,
                'message' => $data['Message'] ?? 'Тинькофф вернул ошибку',
                'details' => $data['Details'] ?? null,
                'error_code' => $data['ErrorCode'] ?? null,
                'code' => 422,
            ];
        }

        return [
            'success' => true,
            'data' => $data,
        ];
    }

    private function sendGetStateRequest(string $paymentId, string $terminalKey, string $password): array
    {
        $payload = [
            'TerminalKey' => $terminalKey,
            'PaymentId' => $paymentId,
        ];

        $payload['Token'] = $this->generateSimpleToken($payload, $password);

        try {
            $resp = self::httpClient(10)->post('https://securepay.tinkoff.ru/v2/GetState', $payload);
            $data = $resp->json();
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Ошибка запроса к Тинькофф: '.$e->getMessage(),
                'code' => 500,
            ];
        }

        if (! $resp->successful() || empty($data['Success'])) {
            return [
                'success' => false,
                'message' => $data['Message'] ?? 'Тинькофф вернул ошибку',
                'details' => $data['Details'] ?? null,
                'error_code' => $data['ErrorCode'] ?? null,
                'code' => 422,
            ];
        }

        return [
            'success' => true,
            'status' => $data['Status'] ?? null,
            'data' => $data,
        ];
    }
}
