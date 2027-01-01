<?php

namespace App\Support;

use App\Models\User;
use App\Models\Watchface;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

class WatchfaceLocale
{
    public const SUPPORTED = ['ru', 'en', 'de', 'it', 'es', 'fr'];

    public const DEFAULT = 'ru';

    public const LOCALIZED_FILE_TYPES = ['screenshot', 'push_notification'];

    /** Россия и СНГ — один рынок: русский язык и рубли. */
    public const CIS_COUNTRIES = [
        'RU', 'BY', 'KZ', 'AM', 'KG', 'UZ', 'TJ', 'AZ', 'MD', 'GE',
    ];

    /** Основная страна рынка «Россия и СНГ». */
    public const DEFAULT_COUNTRY = 'RU';

    /** Служебный код «другие страны» (не ISO, не XX/ZZ). */
    public const OTHER_COUNTRY = 'XO';

    public const GROUP_COUNTRIES = [
        'cis' => self::CIS_COUNTRIES,
        'de' => ['DE'],
        'it' => ['IT'],
        'gb' => ['GB'],
        'es' => ['ES'],
        'fr' => ['FR'],
        'us' => ['US'],
        'other' => [self::OTHER_COUNTRY],
    ];

    public const GROUP_LOCALES = [
        'cis' => 'ru',
        'de' => 'de',
        'it' => 'it',
        'gb' => 'en',
        'es' => 'es',
        'fr' => 'fr',
        'us' => 'en',
        'other' => 'en',
    ];

    public static function fromRequest(?Request $request = null): string
    {
        $request ??= request();
        if (! $request) {
            return self::DEFAULT;
        }

        $candidates = [
            $request->query('lang'),
            $request->header('X-Locale'),
            $request->header('Accept-Language'),
        ];

        foreach ($candidates as $candidate) {
            $locale = self::normalizeLocale($candidate);
            if ($locale) {
                return $locale;
            }
        }

        return self::defaultLocaleForCountry(self::countryFromRequest($request));
    }

    public static function defaultLocaleForCountry(?string $country): string
    {
        $country = self::normalizeCountry($country);
        if (! $country || in_array($country, self::CIS_COUNTRIES, true)) {
            return self::DEFAULT;
        }

        foreach (self::GROUP_COUNTRIES as $group => $codes) {
            if ($group === 'cis' || $group === 'other') {
                continue;
            }
            if (in_array($country, $codes, true)) {
                return self::GROUP_LOCALES[$group] ?? 'en';
            }
        }

        return 'en';
    }

    public static function countryFromRequest(?Request $request = null): ?string
    {
        $request ??= request();
        if (! $request) {
            return null;
        }

        $profileCountry = self::normalizeCountry(self::authenticatedUser($request)?->country_code);
        if ($profileCountry) {
            return $profileCountry;
        }

        $candidates = [
            $request->query('country'),
            $request->header('X-Country'),
            $request->header('CF-IPCountry'),
        ];

        foreach ($candidates as $candidate) {
            $country = self::normalizeCountry($candidate);
            if ($country) {
                return $country;
            }
        }

        return null;
    }

    /** ISO 3166-1 alpha-2, без служебных кодов витрины (XO) и заглушек Cloudflare. */
    public static function isValidUserCountry(?string $value): bool
    {
        $country = self::normalizeCountry($value);

        return $country !== null && $country !== self::OTHER_COUNTRY;
    }

    private static function authenticatedUser(?Request $request): ?User
    {
        if (! $request) {
            return null;
        }

        try {
            $user = $request->user() ?? Auth::guard('sanctum')->user();

            return $user instanceof User ? $user : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Если страна не определена, витрина как у рынка «Россия и СНГ». */
    public static function resolvedCountry(?string $country = null): string
    {
        return self::normalizeCountry($country) ?: self::countryFromRequest() ?: self::DEFAULT_COUNTRY;
    }

    public static function normalizeLocale(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        $primary = strtolower(trim(explode(',', $value)[0]));
        $primary = explode(';', $primary)[0];
        $primary = explode('-', $primary)[0];
        $primary = explode('_', $primary)[0];

        return in_array($primary, self::SUPPORTED, true) ? $primary : null;
    }

    public static function normalizeCountry(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        $code = strtoupper(trim($value));
        if ($code === 'XX' || $code === 'ZZ' || $code === 'T1') {
            return null;
        }

        return preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
    }

    public static function fallbackChain(string $locale): array
    {
        $chain = [$locale];
        if ($locale !== 'en') {
            $chain[] = 'en';
        }
        if ($locale !== self::DEFAULT) {
            $chain[] = self::DEFAULT;
        }

        return array_values(array_unique($chain));
    }

    public static function localizedTitle(Watchface $watchface, ?string $locale = null): string
    {
        $locale ??= self::fromRequest();
        $watchface->loadMissing('translations');

        foreach (self::fallbackChain($locale) as $lang) {
            $row = $watchface->translations->firstWhere('locale', $lang);
            if ($row && trim((string) $row->title) !== '') {
                return $row->title;
            }
        }

        return (string) $watchface->title;
    }

    public static function localizedDescription(Watchface $watchface, ?string $locale = null): ?string
    {
        $locale ??= self::fromRequest();
        $watchface->loadMissing('translations');

        foreach (self::fallbackChain($locale) as $lang) {
            $row = $watchface->translations->firstWhere('locale', $lang);
            if ($row && $row->description !== null && trim((string) $row->description) !== '') {
                return $row->description;
            }
        }

        return $watchface->description;
    }

    public static function pickLocalizedFiles(Collection $files, string $type, ?string $locale = null): Collection
    {
        $locale ??= self::fromRequest();
        $ofType = $files
            ->where('type', $type)
            ->sortBy(fn ($file) => [$file->sort_order ?? 0, $file->id])
            ->values();

        foreach (self::fallbackChain($locale) as $lang) {
            $matched = $ofType->filter(fn ($file) => $file->locale === $lang)->values();
            if ($matched->isNotEmpty()) {
                return $matched;
            }
        }

        $unspecified = $ofType->filter(fn ($file) => empty($file->locale))->values();
        if ($unspecified->isNotEmpty()) {
            return $unspecified;
        }

        return $ofType;
    }

    public static function filesForLocale(Collection $files, ?string $locale = null): Collection
    {
        $locale ??= self::fromRequest();
        $localized = collect();
        foreach (self::LOCALIZED_FILE_TYPES as $type) {
            $localized = $localized->concat(self::pickLocalizedFiles($files, $type, $locale));
        }

        $rest = $files->filter(fn ($file) => ! in_array($file->type, self::LOCALIZED_FILE_TYPES, true));

        return $rest->concat($localized)
            ->sortBy(fn ($file) => [$file->sort_order ?? 0, $file->id])
            ->values();
    }

    public static function defaultCountryCodes(): array
    {
        return self::CIS_COUNTRIES;
    }

    /**
     * Россия и СНГ — один рынок: любой код СНГ раскрывается во все страны группы.
     *
     * @param  array<int, string|null>  $codes
     * @return list<string>
     */
    public static function expandMarketCodes(array $codes): array
    {
        $normalized = collect($codes)
            ->map(fn ($code) => is_string($code) ? self::normalizeCountry($code) : null)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (count(array_intersect($normalized, self::CIS_COUNTRIES)) > 0) {
            $normalized = array_values(array_unique(array_merge($normalized, self::CIS_COUNTRIES)));
        }

        return $normalized;
    }

    public static function isCisCountry(?string $country): bool
    {
        $country = self::normalizeCountry($country);

        return $country !== null && in_array($country, self::CIS_COUNTRIES, true);
    }

    public static function namedMarketCountries(): array
    {
        $named = [];
        foreach (self::GROUP_COUNTRIES as $group => $codes) {
            if ($group === 'other') {
                continue;
            }
            $named = array_merge($named, $codes);
        }

        return array_values(array_unique($named));
    }

    /**
     * @param  array<int, string>  $codes
     * @return list<string>
     */
    public static function requiredLocalesForCountries(array $codes): array
    {
        $normalized = collect($codes)
            ->map(fn ($code) => is_string($code) ? self::normalizeCountry($code) : null)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($normalized === []) {
            return self::SUPPORTED;
        }

        $locales = [];
        foreach (self::GROUP_COUNTRIES as $group => $groupCodes) {
            $locale = self::GROUP_LOCALES[$group] ?? null;
            if (! $locale) {
                continue;
            }
            if ($group === 'other') {
                $named = self::namedMarketCountries();
                $hasOther = in_array(self::OTHER_COUNTRY, $normalized, true)
                    || collect($normalized)->contains(fn ($code) => ! in_array($code, $named, true) && $code !== self::OTHER_COUNTRY);
                if ($hasOther) {
                    $locales[] = $locale;
                }

                continue;
            }
            if (count(array_intersect($normalized, $groupCodes)) > 0) {
                $locales[] = $locale;
            }
        }

        $order = array_flip(self::SUPPORTED);

        return collect($locales)->unique()->sortBy(fn ($locale) => $order[$locale] ?? 99)->values()->all();
    }

    public static function matchesOtherCountries(?string $country): bool
    {
        $country = self::normalizeCountry($country);

        return $country !== null && ! in_array($country, self::namedMarketCountries(), true);
    }

    public static function scopeVisibleInCountry($query, ?string $country = null)
    {
        $country = self::resolvedCountry($country);

        return $query->where(function ($q) use ($country) {
            $q->whereDoesntHave('countries');
            $q->orWhereHas('countries', function ($countries) use ($country) {
                $countries->where('country_code', $country);
            });
            if (self::isCisCountry($country)) {
                $q->orWhereHas('countries', function ($countries) {
                    $countries->whereIn('country_code', self::CIS_COUNTRIES);
                });
            }
            if (self::matchesOtherCountries($country)) {
                $q->orWhereHas('countries', function ($countries) {
                    $countries->where('country_code', self::OTHER_COUNTRY);
                });
            }
        });
    }

    public static function isVisibleInCountry(Watchface $watchface, ?string $country = null): bool
    {
        $watchface->loadMissing('countries');
        if ($watchface->countries->isEmpty()) {
            return true;
        }

        $country = self::resolvedCountry($country);

        if ($watchface->countries->contains(fn ($row) => $row->country_code === $country)) {
            return true;
        }

        if (self::isCisCountry($country)
            && $watchface->countries->contains(fn ($row) => in_array($row->country_code, self::CIS_COUNTRIES, true))) {
            return true;
        }

        return self::matchesOtherCountries($country)
            && $watchface->countries->contains(fn ($row) => $row->country_code === self::OTHER_COUNTRY);
    }
}
