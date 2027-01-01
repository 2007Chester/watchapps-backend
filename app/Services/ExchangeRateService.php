<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ExchangeRateService
{
    public const CACHE_KEY = 'cbr_rub_rates';

    public const CACHE_TTL_SECONDS = 6 * 60 * 60;

    /**
     * Сколько рублей стоит 1 единица валюты.
     *
     * @return array{USD: float, EUR: float}
     */
    public function ratesToRub(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function () {
            if (app()->runningUnitTests()) {
                return $this->fallbackRates();
            }

            return $this->fetchRates() ?? $this->fallbackRates();
        });
    }

    /**
     * @return array{RUB: float, USD: float, EUR: float}
     */
    public function convertAll(float $amount, string $from): array
    {
        $from = strtoupper($from);
        $rates = $this->ratesToRub();
        $usdRate = $rates['USD'];
        $eurRate = $rates['EUR'];

        $rub = match ($from) {
            'USD' => $amount * $usdRate,
            'EUR' => $amount * $eurRate,
            default => $amount,
        };

        return [
            'RUB' => $rub,
            'USD' => $usdRate > 0 ? $rub / $usdRate : 0.0,
            'EUR' => $eurRate > 0 ? $rub / $eurRate : 0.0,
        ];
    }

    public function convert(float $amount, string $from, string $to): float
    {
        $to = strtoupper($to);
        $converted = $this->convertAll($amount, $from);

        return $converted[$to] ?? $converted['RUB'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{USD: float, EUR: float}|null
     */
    public function parseCbrPayload(array $payload): ?array
    {
        $valute = $payload['Valute'] ?? null;
        if (! is_array($valute)) {
            return null;
        }

        $usd = $this->rateFromValute($valute['USD'] ?? null);
        $eur = $this->rateFromValute($valute['EUR'] ?? null);
        if ($usd === null || $eur === null) {
            return null;
        }

        return [
            'USD' => $usd,
            'EUR' => $eur,
        ];
    }

    /**
     * @return array{USD: float, EUR: float}
     */
    public function fallbackRates(): array
    {
        return [
            'USD' => (float) config('services.cbr.fallback_usd', 90),
            'EUR' => (float) config('services.cbr.fallback_eur', 98),
        ];
    }

    /**
     * @return array{USD: float, EUR: float}|null
     */
    private function fetchRates(): ?array
    {
        $url = (string) config('services.cbr.url', 'https://www.cbr-xml-daily.ru/daily_json.js');

        try {
            $response = Http::timeout(8)->acceptJson()->get($url);
            if (! $response->successful()) {
                Log::warning('CBR rates request failed', ['status' => $response->status()]);

                return null;
            }

            $parsed = $this->parseCbrPayload($response->json() ?? []);
            if ($parsed === null) {
                Log::warning('CBR rates payload is invalid');
            }

            return $parsed;
        } catch (\Throwable $e) {
            Log::warning('CBR rates request exception', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function rateFromValute(mixed $row): ?float
    {
        if (! is_array($row)) {
            return null;
        }

        $value = isset($row['Value']) ? (float) $row['Value'] : 0.0;
        $nominal = isset($row['Nominal']) ? (float) $row['Nominal'] : 1.0;
        if ($value <= 0 || $nominal <= 0) {
            return null;
        }

        return $value / $nominal;
    }
}
