<?php

namespace App\Domains\Payment\Controllers\Partner;

use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Payment\Services\PartnerFinanceApiQueryService;
use App\Domains\Payment\Support\FinanceApiQueryValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * F3 read-only Stripe settlement object endpoints (zero live Stripe calls).
 */
final class PartnerSettlementsController
{
    public function transfers(Request $request, PartnerFinanceApiQueryService $queryService): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);
        [$filters, $page, $perPage] = $this->parseFilters($request);

        return response()
            ->json($queryService->settlementsTransfers($partner, $filters, $page, $perPage))
            ->header('Cache-Control', 'private, no-store');
    }

    public function payouts(Request $request, PartnerFinanceApiQueryService $queryService): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);
        [$filters, $page, $perPage] = $this->parseFilters($request);

        return response()
            ->json($queryService->settlementsPayouts($partner, $filters, $page, $perPage))
            ->header('Cache-Control', 'private, no-store');
    }

    public function disputes(Request $request, PartnerFinanceApiQueryService $queryService): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);
        [$filters, $page, $perPage] = $this->parseFilters($request);

        return response()
            ->json($queryService->settlementsDisputes($partner, $filters, $page, $perPage))
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * @return array{array<string, mixed>, int, int}
     */
    private function parseFilters(Request $request): array
    {
        [$fromUtc, $toExclusiveUtc] = FinanceApiQueryValidator::resolveDateRange($request, defaultLast30Days: false);
        [$page, $perPage] = FinanceApiQueryValidator::resolvePagination($request);
        $currency = FinanceApiQueryValidator::resolveOptionalCurrency($request);

        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        return [
            [
                'from' => $fromUtc,
                'to_exclusive' => $toExclusiveUtc,
                'currency' => $currency,
                'status' => isset($validated['status']) ? (string) $validated['status'] : null,
            ],
            $page,
            $perPage,
        ];
    }
}
