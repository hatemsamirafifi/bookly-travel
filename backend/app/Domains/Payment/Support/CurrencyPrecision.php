<?php

namespace App\Domains\Payment\Support;

/**
 * ISO 4217 minor-unit exponents for B6 strict financial projections.
 *
 * Unknown or invalid currency codes return null — never default to EUR or 2.
 */
final class CurrencyPrecision
{
    /** @var array<string, int> */
    private const EXPONENTS = [
        // Zero-decimal currencies (ISO 4217)
        'BIF' => 0,
        'CLP' => 0,
        'DJF' => 0,
        'GNF' => 0,
        'ISK' => 0,
        'JPY' => 0,
        'KMF' => 0,
        'KRW' => 0,
        'PYG' => 0,
        'RWF' => 0,
        'UGX' => 0,
        'VND' => 0,
        'VUV' => 0,
        'XAF' => 0,
        'XOF' => 0,
        'XPF' => 0,

        // Three-decimal currencies (ISO 4217)
        'BHD' => 3,
        'IQD' => 3,
        'JOD' => 3,
        'KWD' => 3,
        'LYD' => 3,
        'OMR' => 3,
        'TND' => 3,

        // Two-decimal currencies (commonly supported ISO 4217 set)
        'AED' => 2,
        'ARS' => 2,
        'AUD' => 2,
        'BGN' => 2,
        'BRL' => 2,
        'CAD' => 2,
        'CHF' => 2,
        'CNY' => 2,
        'COP' => 2,
        'CZK' => 2,
        'DKK' => 2,
        'EGP' => 2,
        'EUR' => 2,
        'GBP' => 2,
        'HKD' => 2,
        'HRK' => 2,
        'HUF' => 2,
        'IDR' => 2,
        'ILS' => 2,
        'INR' => 2,
        'KES' => 2,
        'MAD' => 2,
        'MXN' => 2,
        'MYR' => 2,
        'NGN' => 2,
        'NOK' => 2,
        'NZD' => 2,
        'PEN' => 2,
        'PHP' => 2,
        'PLN' => 2,
        'QAR' => 2,
        'RON' => 2,
        'SAR' => 2,
        'SEK' => 2,
        'SGD' => 2,
        'THB' => 2,
        'TRY' => 2,
        'TWD' => 2,
        'TZS' => 2,
        'UAH' => 2,
        'USD' => 2,
        'ZAR' => 2,
    ];

    public static function normalize(?string $currency): ?string
    {
        if (! is_string($currency)) {
            return null;
        }

        $normalized = strtoupper(trim($currency));

        return preg_match('/\A[A-Z]{3}\z/', $normalized) === 1 ? $normalized : null;
    }

    public static function minorUnitExponent(?string $currency): ?int
    {
        $normalized = self::normalize($currency);

        return $normalized !== null ? (self::EXPONENTS[$normalized] ?? null) : null;
    }
}
