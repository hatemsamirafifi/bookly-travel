<?php

namespace App\Domains\Payment\Controllers\Partner;

use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Payment\Services\PartnerFinanceApiQueryService;
use App\Domains\Payment\Support\FinanceApiQueryValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * E1 OC-E1-02d zero-PII partner finance booking breakdown index.
 */
final class PartnerFinanceBookingsController
{
    public function index(Request $request, PartnerFinanceApiQueryService $queryService): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);

        [$fromUtc, $toExclusiveUtc] = FinanceApiQueryValidator::resolveDateRange($request, defaultLast30Days: true);
        [$page, $perPage] = FinanceApiQueryValidator::resolvePagination($request);
        $currency = FinanceApiQueryValidator::resolveOptionalCurrency($request);

        $validated = $request->validate([
            'booking_status' => ['sometimes', 'nullable', 'string', 'max:40'],
            'settlement_channel' => ['sometimes', 'nullable', 'string', Rule::in([
                'stripe_destination_charge',
                'platform_held_untransferred',
                'pre_phase_f',
            ])],
            'reconciliation_status' => ['sometimes', 'nullable', 'string', Rule::in([
                'reconciled',
                'pending',
                'discrepancy',
                'incomplete',
            ])],
            'search' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        assert($fromUtc !== null && $toExclusiveUtc !== null);

        $result = $queryService->bookingsIndex(
            $partner,
            $fromUtc,
            $toExclusiveUtc,
            [
                'currency' => $currency,
                'booking_status' => isset($validated['booking_status']) ? (string) $validated['booking_status'] : null,
                'settlement_channel' => isset($validated['settlement_channel']) ? (string) $validated['settlement_channel'] : null,
                'reconciliation_status' => isset($validated['reconciliation_status']) ? (string) $validated['reconciliation_status'] : null,
                'search' => isset($validated['search']) ? (string) $validated['search'] : null,
            ],
            $page,
            $perPage,
        );

        return response()
            ->json($result)
            ->header('Cache-Control', 'private, no-store');
    }
}
