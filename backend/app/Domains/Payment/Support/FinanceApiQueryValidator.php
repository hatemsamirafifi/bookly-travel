<?php

namespace App\Domains\Payment\Support;

use App\Domains\Payment\Exceptions\InvalidDateRangeException;
use App\Domains\Payment\Exceptions\UnsupportedCurrencyException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Pure request-parameter validators for partner Phase F finance read/export APIs.
 * Zero DB writes, zero side effects.
 */
final class FinanceApiQueryValidator
{
    private const MAX_RANGE_DAYS = 366;

    /** @var list<string> */
    private const SUPPORTED_LOCALES = ['en', 'es', 'it'];

    /**
     * @return array{?CarbonImmutable, ?CarbonImmutable}
     */
    public static function resolveDateRange(Request $request, bool $defaultLast30Days = true): array
    {
        $rawFrom = $request->query('from');
        $rawTo = $request->query('to_exclusive');

        $hasFrom = $request->query->has('from') && $rawFrom !== null && $rawFrom !== '';
        $hasTo = $request->query->has('to_exclusive') && $rawTo !== null && $rawTo !== '';

        if (! $hasFrom && ! $hasTo) {
            if (! $defaultLast30Days) {
                return [null, null];
            }

            $todayUtc = CarbonImmutable::now('UTC')->startOfDay();

            return [$todayUtc->subDays(29), $todayUtc->addDay()];
        }

        if ($hasFrom !== $hasTo) {
            throw new InvalidDateRangeException('Both from and to_exclusive must be supplied together.');
        }

        if (! is_string($rawFrom) || ! is_string($rawTo)
            || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $rawFrom) !== 1
            || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $rawTo) !== 1) {
            throw new InvalidDateRangeException('Dates must use strict YYYY-MM-DD UTC format.');
        }

        $fromUtc = CarbonImmutable::createFromFormat('!Y-m-d', $rawFrom, 'UTC');
        $toExclusiveUtc = CarbonImmutable::createFromFormat('!Y-m-d', $rawTo, 'UTC');

        if ($fromUtc === null || $toExclusiveUtc === null
            || $fromUtc->toDateString() !== $rawFrom
            || $toExclusiveUtc->toDateString() !== $rawTo) {
            throw new InvalidDateRangeException('Invalid UTC calendar date.');
        }

        if ($toExclusiveUtc->lessThanOrEqualTo($fromUtc)) {
            throw new InvalidDateRangeException('to_exclusive must be strictly after from.');
        }

        if ($fromUtc->diffInDays($toExclusiveUtc) > self::MAX_RANGE_DAYS) {
            throw new InvalidDateRangeException('Date range cannot exceed 366 UTC calendar days.');
        }

        return [$fromUtc, $toExclusiveUtc];
    }

    /**
     * @return array{int, int}
     */
    public static function resolvePagination(Request $request): array
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return [
            isset($validated['page']) ? (int) $validated['page'] : 1,
            isset($validated['per_page']) ? (int) $validated['per_page'] : 25,
        ];
    }

    public static function resolveOptionalCurrency(Request $request): ?string
    {
        $raw = $request->query('currency');
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_string($raw)) {
            throw new UnsupportedCurrencyException('Currency must be a 3-letter ISO 4217 code.');
        }

        $normalized = CurrencyPrecision::normalize($raw);
        if ($normalized === null) {
            throw new UnsupportedCurrencyException("Invalid ISO 4217 currency code [{$raw}].");
        }

        return $normalized;
    }

    public static function resolveLocale(Request $request): string
    {
        $raw = $request->query('locale');
        if (is_string($raw) && trim($raw) !== '') {
            $candidate = strtolower(substr(trim($raw), 0, 2));
            if (in_array($candidate, self::SUPPORTED_LOCALES, true)) {
                return $candidate;
            }
        }

        $header = $request->header('Accept-Language');
        if (is_string($header) && trim($header) !== '') {
            foreach (explode(',', $header) as $part) {
                $tag = strtolower(substr(trim(explode(';', $part)[0]), 0, 2));
                if (in_array($tag, self::SUPPORTED_LOCALES, true)) {
                    return $tag;
                }
            }
        }

        return 'en';
    }
}
