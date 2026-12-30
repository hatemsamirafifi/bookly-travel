<?php

namespace App\Domains\Payment\Controllers\Partner;

use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Services\PartnerFinanceApiQueryService;
use App\Domains\Payment\Support\FinanceApiQueryValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * F1 partner currency-segregated earnings balances and ledger history endpoint.
 */
final class PartnerFinanceEarningsController
{
    public function index(Request $request, PartnerFinanceApiQueryService $queryService): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);

        [$fromUtc, $toExclusiveUtc] = FinanceApiQueryValidator::resolveDateRange($request, defaultLast30Days: true);
        [$page, $perPage] = FinanceApiQueryValidator::resolvePagination($request);
        $currency = FinanceApiQueryValidator::resolveOptionalCurrency($request);

        $validated = $request->validate([
            'bucket' => ['sometimes', 'nullable', 'string', Rule::in(SupplierEarningLedgerEntry::BALANCE_BUCKETS)],
            'entry_type' => ['sometimes', 'nullable', 'string', Rule::in(SupplierEarningLedgerEntry::ENTRY_TYPES)],
        ]);

        assert($fromUtc !== null && $toExclusiveUtc !== null);

        $result = $queryService->earningsIndex(
            $partner,
            $fromUtc,
            $toExclusiveUtc,
            [
                'currency' => $currency,
                'bucket' => isset($validated['bucket']) ? (string) $validated['bucket'] : null,
                'entry_type' => isset($validated['entry_type']) ? (string) $validated['entry_type'] : null,
            ],
            $page,
            $perPage,
        );

        return response()
            ->json($result)
            ->header('Cache-Control', 'private, no-store');
    }
}
