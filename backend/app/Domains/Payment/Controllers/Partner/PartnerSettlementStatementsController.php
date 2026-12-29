<?php

namespace App\Domains\Payment\Controllers\Partner;

use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Payment\Exceptions\StatementNotFiscalInvoiceException;
use App\Domains\Payment\Models\SettlementStatement;
use App\Domains\Payment\Services\PartnerFinanceApiQueryService;
use App\Domains\Payment\Services\SettlementStatementExportService;
use App\Domains\Payment\Support\FinanceApiQueryValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * F4 partner-visible monthly settlement statements and governed PDF/CSV downloads.
 */
final class PartnerSettlementStatementsController
{
    public function index(Request $request, PartnerFinanceApiQueryService $queryService): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);
        [$page, $perPage] = FinanceApiQueryValidator::resolvePagination($request);
        $currency = FinanceApiQueryValidator::resolveOptionalCurrency($request);
        $locale = FinanceApiQueryValidator::resolveLocale($request);

        $validated = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:2020', 'max:2100'],
            'month' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:12'],
            'document_type' => ['sometimes', 'nullable', 'string', Rule::in(SettlementStatement::DOCUMENT_TYPES)],
        ]);

        $result = $queryService->statementsIndex(
            $partner,
            [
                'currency' => $currency,
                'year' => $validated['year'] ?? null,
                'month' => $validated['month'] ?? null,
                'document_type' => isset($validated['document_type']) ? (string) $validated['document_type'] : null,
            ],
            $page,
            $perPage,
            $locale,
        );

        return response()
            ->json($result)
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(
        Request $request,
        string $statementNumber,
        PartnerFinanceApiQueryService $queryService,
    ): JsonResponse {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);
        [$page, $perPage] = FinanceApiQueryValidator::resolvePagination($request);
        $locale = FinanceApiQueryValidator::resolveLocale($request);

        $result = $queryService->statementShow($partner, $statementNumber, $page, $perPage, $locale);
        abort_if($result === null, 404);

        return response()
            ->json($result)
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(
        Request $request,
        string $statementNumber,
        PartnerFinanceApiQueryService $queryService,
        SettlementStatementExportService $exportService,
    ): Response {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);
        $locale = FinanceApiQueryValidator::resolveLocale($request);

        $statement = $queryService->findVisibleStatement($partner, $statementNumber);
        abort_if($statement === null, 404);

        $mode = strtolower(trim((string) $request->query('mode', '')));
        $requestedClassification = strtolower(trim((string) $request->query('document_classification', '')));
        if ($mode === 'tax_invoice' || $requestedClassification === 'tax_invoice' || $request->boolean('fiscal')) {
            throw new StatementNotFiscalInvoiceException;
        }

        $format = (string) $request->query('format', SettlementStatementExportService::FORMAT_PDF);
        $exported = $exportService->export($statement, $format, $request->user(), $locale);

        return response($exported->content, 200, $exported->headers);
    }
}
