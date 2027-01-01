<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Исходящие запросы к Telegram Bot API с автоматическим failover:
 * запомненный рабочий канал → прокси → напрямую.
 */
class TelegramApiTransport
{
    public const CACHE_KEY = 'telegram.working_transport';

    public const CACHE_TTL_SECONDS = 900;

    public function post(string $botToken, string $method, array $payload, int $timeout = 15): array
    {
        return $this->send($botToken, $method, $payload, null, $timeout);
    }

    /**
     * Multipart-запрос (например sendPhoto с локальным файлом) с тем же failover, что и post().
     * Файл открывается заново на каждую попытку (stream нельзя перечитывать).
     *
     * @param  array<string, mixed>  $payload
     * @param  array{name: string, path: string, filename?: string}  $file
     * @return array<string, mixed>
     */
    public function postMultipart(string $botToken, string $method, array $payload, array $file, int $timeout = 30): array
    {
        return $this->send($botToken, $method, $payload, $file, $timeout);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{name: string, path: string, filename?: string}|null  $file
     * @return array<string, mixed>
     */
    private function send(string $botToken, string $method, array $payload, ?array $file, int $timeout): array
    {
        $url = $this->url($botToken, $method);
        $lastError = null;
        $transports = $this->orderedTransports();

        foreach ($transports as $index => $transport) {
            $maxAttempts = $index === 0 ? 3 : 2;
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                $handle = null;
                try {
                    $request = Http::timeout($timeout);
                    if ($transport === 'proxy' && $proxy = $this->proxy()) {
                        $request = $request->withOptions(['proxy' => $proxy]);
                    }

                    if ($file !== null) {
                        $path = (string) ($file['path'] ?? '');
                        if ($path === '' || ! is_file($path)) {
                            throw new \RuntimeException('Telegram multipart file missing');
                        }
                        $handle = fopen($path, 'r');
                        if ($handle === false) {
                            throw new \RuntimeException('Telegram multipart file open failed');
                        }
                        $request = $request->attach(
                            (string) $file['name'],
                            $handle,
                            (string) ($file['filename'] ?? basename($path))
                        );
                    }

                    $response = $request->post($url, $payload);
                    if (! $response->successful()) {
                        throw new \RuntimeException($response->json('description') ?? 'Telegram API error');
                    }

                    $this->remember($transport);

                    return $response->json();
                } catch (\Throwable $e) {
                    $lastError = $e;
                    if ($this->isConnectionError($e) && $transport === $this->workingTransport()) {
                        $this->forgetWorkingTransport();
                    }
                    $hasMore = $attempt < $maxAttempts || $index < count($transports) - 1;
                    if ($hasMore && $this->isConnectionError($e)) {
                        Log::warning('Telegram API connection error, retrying', [
                            'method' => $method,
                            'transport' => $transport,
                            'attempt' => $attempt,
                            'multipart' => $file !== null,
                            'error' => $this->redact($e->getMessage()),
                        ]);
                        if (! app()->environment('testing')) {
                            usleep(400_000);
                        }

                        continue;
                    }
                    throw $e;
                } finally {
                    if (is_resource($handle)) {
                        fclose($handle);
                    }
                }
            }
        }

        Cache::forget(self::CACHE_KEY);

        throw $lastError ?? new \RuntimeException('Telegram API error');
    }

    public function probe(string $botToken): bool
    {
        if ($botToken === '') {
            return false;
        }

        try {
            $json = $this->post($botToken, 'getMe', [], 10);

            return (bool) ($json['ok'] ?? false);
        } catch (\Throwable $e) {
            Log::warning('Telegram probe failed', [
                'error' => $this->redact($e->getMessage()),
            ]);

            return false;
        }
    }

    public function isConnectionError(\Throwable $e): bool
    {
        $msg = mb_strtolower($e->getMessage());

        return $e instanceof ConnectionException
            || str_contains($msg, 'connection')
            || str_contains($msg, 'timeout')
            || str_contains($msg, 'ssl')
            || str_contains($msg, 'curl error 28')
            || str_contains($msg, 'curl error 35')
            || str_contains($msg, 'curl error 56');
    }

    public function workingTransport(): ?string
    {
        $value = Cache::get(self::CACHE_KEY);

        return is_string($value) ? $value : null;
    }

    public function proxyHost(): ?string
    {
        $proxy = $this->proxy();
        if (! $proxy) {
            return null;
        }

        return parse_url($proxy, PHP_URL_HOST) ?: null;
    }

    public function proxyPort(): ?int
    {
        $proxy = $this->proxy();
        if (! $proxy) {
            return null;
        }

        $port = parse_url($proxy, PHP_URL_PORT);

        return is_int($port) || is_numeric($port) ? (int) $port : null;
    }

    public function forgetWorkingTransport(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return list<string>
     */
    public function orderedTransports(): array
    {
        $available = [];
        if ($this->proxy()) {
            $available[] = 'proxy';
        }
        $available[] = 'direct';

        $cached = $this->workingTransport();
        if ($cached && in_array($cached, $available, true)) {
            return array_values(array_unique([$cached, ...$available]));
        }

        return $available;
    }

    private function remember(string $transport): void
    {
        Cache::put(self::CACHE_KEY, $transport, self::CACHE_TTL_SECONDS);
    }

    private function proxy(): ?string
    {
        $proxy = trim((string) (config('services.telegram.proxy') ?? ''));

        return $proxy !== '' ? $proxy : null;
    }

    private function url(string $botToken, string $method): string
    {
        $base = rtrim((string) config('services.telegram.api_base_url', 'https://api.telegram.org'), '/');

        return sprintf('%s/bot%s/%s', $base, $botToken, $method);
    }

    private function redact(string $message): string
    {
        return (string) preg_replace('/bot\d+:[A-Za-z0-9_-]+/', 'bot***', $message);
    }
}
