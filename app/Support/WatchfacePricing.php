<?php

namespace App\Support;

use App\Models\Watchface;
use App\Services\ExchangeRateService;

class WatchfacePricing
{
    public const DEFAULT_CURRENCY = 'RUB';

    public const STORE_CURRENCIES = ['RUB', 'USD', 'EUR'];

    /** Германия, Италия, Франция, Испания, Великобритания — евро. Остальные рынки кроме СНГ — доллары. */
    public const EUR_COUNTRIES = ['DE', 'IT', 'FR', 'ES', 'GB'];

    public const ZERO_DECIMAL = ['JPY', 'KRW', 'VND', 'CLP', 'ISK'];

    /** ISO 4217 numeric codes for Tinkoff Amount/Currency. */
    public const NUMERIC_CODES = [
        'RUB' => '643',
        'USD' => '840',
        'EUR' => '978',
        'GBP' => '826',
        'CHF' => '756',
        'PLN' => '985',
        'CZK' => '203',
        'HUF' => '348',
        'RON' => '946',
        'BGN' => '975',
        'SEK' => '752',
        'NOK' => '578',
        'DKK' => '208',
        'TRY' => '949',
        'UAH' => '980',
        'KZT' => '398',
        'BYN' => '933',
        'CNY' => '156',
        'JPY' => '392',
        'KRW' => '410',
        'INR' => '356',
        'BRL' => '986',
        'CAD' => '124',
        'AUD' => '036',
        'MXN' => '484',
        'AED' => '784',
        'SAR' => '682',
        'ILS' => '376',
        'SGD' => '702',
        'HKD' => '344',
        'NZD' => '554',
        'THB' => '764',
        'MYR' => '458',
        'IDR' => '360',
        'PHP' => '608',
        'VND' => '704',
        'TWD' => '901',
        'EGP' => '818',
        'ZAR' => '710',
        'NGN' => '566',
        'KES' => '404',
        'MAD' => '504',
        'UZS' => '860',
        'AZN' => '944',
        'GEL' => '981',
        'AMD' => '051',
        'MDL' => '498',
        'RSD' => '941',
        'BAM' => '977',
        'MKD' => '807',
        'ALL' => '008',
        'QAR' => '634',
        'KWD' => '414',
        'BHD' => '048',
        'OMR' => '512',
        'JOD' => '400',
        'LBP' => '422',
        'IQD' => '368',
        'PKR' => '586',
        'BDT' => '050',
        'CLP' => '152',
        'COP' => '170',
        'PEN' => '604',
        'ARS' => '032',
        'ISK' => '352',
    ];

    public static function supportedCurrencies(): array
    {
        return array_keys(self::NUMERIC_CODES);
    }

    public static function storeCurrencies(): array
    {
        return self::STORE_CURRENCIES;
    }

    public static function isSupportedCurrency(?string $currency): bool
    {
        $currency = self::normalizeCurrency($currency);

        return $currency !== null && isset(self::NUMERIC_CODES[$currency]);
    }

    public static function isStoreCurrency(?string $currency): bool
    {
        $currency = self::normalizeCurrency($currency);

        return $currency !== null && in_array($currency, self::STORE_CURRENCIES, true);
    }

    public static function normalizeCurrency(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        $code = strtoupper(trim($value));

        return preg_match('/^[A-Z]{3}$/', $code) ? $code : null;
    }

    public static function currencyForCountry(?string $country): string
    {
        $country = WatchfaceLocale::normalizeCountry($country);
        if (! $country) {
            return self::DEFAULT_CURRENCY;
        }
        if (in_array($country, WatchfaceLocale::CIS_COUNTRIES, true)) {
            return 'RUB';
        }
        if (in_array($country, self::EUR_COUNTRIES, true)) {
            return 'EUR';
        }

        return 'USD';
    }

    public static function decimals(string $currency): int
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true) ? 0 : 2;
    }

    public static function minPrice(string $currency): float
    {
        return match (strtoupper($currency)) {
            'RUB' => 50.0,
            default => 0.99,
        };
    }

    public static function roundPrice(float $amount, string $currency): float
    {
        $decimals = self::decimals($currency);
        $rounded = round($amount, $decimals);

        return $decimals === 0 ? (float) (int) $rounded : $rounded;
    }

    public static function toMinorUnits(float $amount, string $currency): int
    {
        return (int) round($amount * (10 ** self::decimals($currency)));
    }

    public static function numericCode(string $currency): ?string
    {
        $currency = self::normalizeCurrency($currency);

        return $currency ? (self::NUMERIC_CODES[$currency] ?? null) : null;
    }

    /**
     * @return array{price: int, price_input: float, price_usd: float, price_eur: float, price_currency: string}
     */
    public static function convertInput(float $amount, string $currency): array
    {
        $currency = self::normalizeCurrency($currency) ?: self::DEFAULT_CURRENCY;
        if (! self::isStoreCurrency($currency)) {
            $currency = self::DEFAULT_CURRENCY;
        }

        $converted = app(ExchangeRateService::class)->convertAll($amount, $currency);

        return [
            'price' => (int) round($converted['RUB']),
            'price_input' => self::roundPrice($amount, $currency),
            'price_usd' => self::roundPrice($converted['USD'], 'USD'),
            'price_eur' => self::roundPrice($converted['EUR'], 'EUR'),
            'price_currency' => $currency,
        ];
    }

    /**
     * @return array{price: float, discount_price: float|null, currency: string}
     */
    public static function resolve(Watchface $watchface, ?string $country = null): array
    {
        $country ??= WatchfaceLocale::countryFromRequest();

        if ($watchface->is_free) {
            return [
                'price' => 0.0,
                'discount_price' => null,
                'currency' => self::currencyForCountry($country),
            ];
        }

        $currency = self::currencyForCountry($country);
        $price = self::storedAmount($watchface, $currency);

        $discountPrice = null;
        if ($watchface->hasActiveDiscount()) {
            if ($watchface->discount_percent) {
                $discountPrice = self::roundPrice(
                    $price * (1 - ((int) $watchface->discount_percent) / 100),
                    $currency
                );
            } elseif ($currency === self::DEFAULT_CURRENCY && $watchface->discount_price > 0) {
                $discountPrice = self::roundPrice((float) $watchface->discount_price, $currency);
            }
            if ($discountPrice !== null && $discountPrice >= $price) {
                $discountPrice = null;
            }
        }

        return [
            'price' => $price,
            'discount_price' => $discountPrice,
            'currency' => $currency,
        ];
    }

    public static function storedAmount(Watchface $watchface, string $currency): float
    {
        $currency = self::normalizeCurrency($currency) ?: self::DEFAULT_CURRENCY;
        $stored = match ($currency) {
            'USD' => $watchface->price_usd,
            'EUR' => $watchface->price_eur,
            default => $watchface->price,
        };

        if ($stored !== null && (float) $stored > 0) {
            return self::roundPrice((float) $stored, $currency);
        }

        $rub = (float) $watchface->price;
        if ($currency === self::DEFAULT_CURRENCY) {
            return self::roundPrice($rub, $currency);
        }

        return self::roundPrice(
            app(ExchangeRateService::class)->convert($rub, self::DEFAULT_CURRENCY, $currency),
            $currency
        );
    }

    /**
     * Цена к оплате (со скидкой, если она активна).
     *
     * @return array{amount: float, currency: string, regular_price: float, discount_price: float|null}
     */
    public static function payable(Watchface $watchface, ?string $country = null): array
    {
        $resolved = self::resolve($watchface, $country);
        $amount = $resolved['discount_price'] !== null
            ? (float) $resolved['discount_price']
            : (float) $resolved['price'];

        return [
            'amount' => $amount,
            'currency' => $resolved['currency'],
            'regular_price' => (float) $resolved['price'],
            'discount_price' => $resolved['discount_price'],
        ];
    }

    public static function apiPrice(float $amount, string $currency): int|float
    {
        if (strtoupper($currency) === self::DEFAULT_CURRENCY && abs($amount - round($amount)) < 0.001) {
            return (int) round($amount);
        }

        return self::roundPrice($amount, $currency);
    }
}
