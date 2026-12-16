<?php

declare(strict_types=1);

namespace App\Support;

class LocalizedMoney
{
    public static function format(float|int $amount, ?string $locale = null): string
    {
        $fallback = (string) config('routes.fallback', 'it');
        $locales = config('routes.locales', []);
        $locale = is_string($locale) && in_array($locale, $locales, true) ? $locale : $fallback;

        [$decimalSeparator, $thousandsSeparator] = match ($locale) {
            'en' => ['.', ','],
            'fr' => [',', ' '],
            default => [',', '.'],
        };

        return number_format($amount, 2, $decimalSeparator, $thousandsSeparator);
    }
}
