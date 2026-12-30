<?php

namespace App\Domains\Payment\Controllers\Partner;

use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Payment\Services\PartnerFinanceApiQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * F2 read-only partner commission terms endpoint.
 */
final class PartnerCommissionTermsController
{
    public function show(Request $request, PartnerFinanceApiQueryService $queryService): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);

        return response()
            ->json($queryService->commissionTerms($partner))
            ->header('Cache-Control', 'private, no-store');
    }
}
