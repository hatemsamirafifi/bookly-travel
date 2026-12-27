<?php

namespace App\Domains\Payment\Controllers\Partner;

use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Domains\Payment\Services\PartnerFinanceProjectionService;
use App\Domains\Payment\Services\StripeConnectReadinessService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Strict B6 supplier finance read endpoints (D1, D2, D4, D7, D8).
 *
 * Read-only: zero external provider calls, zero financial writes, strict
 * historical accepted-supplier isolation, lossless integer-string minor units.
 */
final class PartnerFinanceController
{
    public function summary(Request $request, PartnerFinanceProjectionService $projection): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);

        [$fromUtc, $toExclusiveUtc] = $this->resolveDateRange($request);

        return response()
            ->json($projection->summary($partner, $fromUtc, $toExclusiveUtc))
            ->header('Cache-Control', 'private, no-store');
    }

    public function booking(Request $request, string $reference, PartnerFinanceProjectionService $projection): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);

        $result = $projection->bookingFinance($partner, $reference);
        abort_if($result === null, 404);

        return response()
            ->json($result)
            ->header('Cache-Control', 'private, no-store');
    }

    public function connectReadiness(Request $request, StripeConnectReadinessService $readiness): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);
        $canInitiateOnboarding = ! PartnerReadAccess::isRestricted($request->user());

        return response()
            ->json($readiness->readiness($partner, $canInitiateOnboarding))
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function resolveDateRange(Request $request): array
    {
        $hasFrom = $request->query->has('from');
        $hasTo = $request->query->has('to_exclusive');

        if (! $hasFrom && ! $hasTo) {
            $todayUtc = CarbonImmutable::now('UTC')->startOfDay();

            return [$todayUtc->subDays(29), $todayUtc->addDay()];
        }

        if ($hasFrom !== $hasTo) {
            throw ValidationException::withMessages([
                'from' => ['Both from and to_exclusive must be supplied together.'],
                'to_exclusive' => ['Both from and to_exclusive must be supplied together.'],
            ]);
        }

        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to_exclusive' => ['required', 'date_format:Y-m-d'],
        ]);

        $fromUtc = CarbonImmutable::createFromFormat('!Y-m-d', (string) $validated['from'], 'UTC');
        $toExclusiveUtc = CarbonImmutable::createFromFormat('!Y-m-d', (string) $validated['to_exclusive'], 'UTC');

        if ($fromUtc === null || $toExclusiveUtc === null
            || $fromUtc->toDateString() !== $validated['from']
            || $toExclusiveUtc->toDateString() !== $validated['to_exclusive']) {
            throw ValidationException::withMessages([
                'from' => ['Invalid UTC calendar date.'],
            ]);
        }

        if ($toExclusiveUtc->lessThanOrEqualTo($fromUtc)) {
            throw ValidationException::withMessages([
                'to_exclusive' => ['to_exclusive must be after from.'],
            ]);
        }

        if ($fromUtc->diffInDays($toExclusiveUtc) > 366) {
            throw ValidationException::withMessages([
                'to_exclusive' => ['Date range cannot exceed 366 UTC calendar days.'],
            ]);
        }

        return [$fromUtc, $toExclusiveUtc];
    }
}
