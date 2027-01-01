<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class AwtrixPushService
{
    public function push(string $host, string $appId, string $text, ?string $username, ?string $password): array
    {
        $normalized = $this->normalizeHost($host);
        if ($normalized['error'] !== null) {
            return [
                'success' => false,
                'message' => $normalized['error'],
                'status_code' => null,
            ];
        }

        $url = $normalized['base'].'/api/custom/'.$appId;
        $headers = ['Content-Type' => 'application/json'];

        $client = Http::timeout(3);
        if (! empty($username) && ! empty($password)) {
            $client = $client->withBasicAuth($username, $password);
        }

        $attempts = 3;
        $delays = [200000, 500000, 1000000];
        $lastException = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = $client->withHeaders($headers)->post($url, ['text' => $text]);
            } catch (\Throwable $e) {
                $lastException = $e;
                if ($attempt < $attempts) {
                    usleep($delays[$attempt - 1] ?? 1000000);

                    continue;
                }

                return [
                    'success' => false,
                    'message' => 'Ошибка соединения с AWTRIX: '.$e->getMessage(),
                    'status_code' => null,
                ];
            }

            if ($response->successful()) {
                return [
                    'success' => true,
                    'status_code' => $response->status(),
                ];
            }

            if ($response->serverError() && $attempt < $attempts) {
                usleep($delays[$attempt - 1] ?? 1000000);

                continue;
            }

            $body = trim((string) $response->body());
            if ($body !== '') {
                $body = substr($body, 0, 300);
            }

            return [
                'success' => false,
                'message' => $body === ''
                    ? 'AWTRIX ответил ошибкой: '.$response->status()
                    : 'AWTRIX ответил ошибкой: '.$response->status().' - '.$body,
                'status_code' => $response->status(),
            ];
        }

        return [
            'success' => false,
            'message' => $lastException
                ? 'Ошибка соединения с AWTRIX: '.$lastException->getMessage()
                : 'Не удалось отправить данные в AWTRIX.',
            'status_code' => null,
        ];
    }

    public function normalizeHost(string $host): array
    {
        $trimmed = trim($host);
        if ($trimmed === '') {
            return [
                'base' => null,
                'error' => 'AWTRIX host is empty.',
            ];
        }

        if (str_contains($trimmed, '://')) {
            return [
                'base' => null,
                'error' => 'AWTRIX host должен быть без схемы (только host:port).',
            ];
        }

        if (str_contains($trimmed, '/')) {
            return [
                'base' => null,
                'error' => 'AWTRIX host не должен содержать путь.',
            ];
        }

        $trimmed = 'http://'.$trimmed;

        $parts = parse_url($trimmed);
        if (! is_array($parts) || empty($parts['host'])) {
            return [
                'base' => null,
                'error' => 'Некорректный AWTRIX host.',
            ];
        }

        if (($parts['scheme'] ?? '') !== 'http') {
            return [
                'base' => null,
                'error' => 'AWTRIX host должен начинаться с http://',
            ];
        }

        if (! empty($parts['user']) || ! empty($parts['pass'])) {
            return [
                'base' => null,
                'error' => 'AWTRIX host не должен содержать логин или пароль.',
            ];
        }

        if (! empty($parts['query']) || ! empty($parts['fragment'])) {
            return [
                'base' => null,
                'error' => 'AWTRIX host не должен содержать параметры.',
            ];
        }

        $host = strtolower($parts['host']);
        if ($host === 'localhost' || $host === '127.0.0.1' || $host === '0.0.0.0') {
            return [
                'base' => null,
                'error' => 'AWTRIX host должен быть в локальной сети (не localhost).',
            ];
        }

        if (str_ends_with($host, '.local')) {
            $resolved = gethostbynamel($host);
            if (empty($resolved)) {
                return [
                    'base' => null,
                    'error' => 'Не удалось определить IP для AWTRIX host.',
                ];
            }

            foreach ($resolved as $ip) {
                if (! $this->isPrivateIp($ip)) {
                    return [
                        'base' => null,
                        'error' => 'AWTRIX host должен резолвиться в приватную сеть.',
                    ];
                }
            }

            $base = 'http://'.$host;
            if (! empty($parts['port'])) {
                $base .= ':'.$parts['port'];
            }

            return ['base' => $base, 'error' => null];
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (! $this->isPrivateIp($host)) {
                return [
                    'base' => null,
                    'error' => 'AWTRIX host должен быть в приватной сети.',
                ];
            }

            $base = 'http://'.$host;
            if (! empty($parts['port'])) {
                $base .= ':'.$parts['port'];
            }

            return ['base' => $base, 'error' => null];
        }

        return [
            'base' => null,
            'error' => 'AWTRIX host должен быть IP в приватной сети или *.local.',
        ];
    }

    private function isPrivateIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }

            $ranges = [
                ['10.0.0.0', '10.255.255.255'],
                ['172.16.0.0', '172.31.255.255'],
                ['192.168.0.0', '192.168.255.255'],
            ];

            foreach ($ranges as [$start, $end]) {
                if ($long >= ip2long($start) && $long <= ip2long($end)) {
                    return true;
                }
            }

            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $lower = strtolower($ip);

            return str_starts_with($lower, 'fc') || str_starts_with($lower, 'fd');
        }

        return false;
    }
}
