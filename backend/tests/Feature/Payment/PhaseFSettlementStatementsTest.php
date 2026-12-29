<?php

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Exceptions\StatementHasOpenDiscrepanciesException;
use App\Domains\Payment\Exceptions\StatementImmutableException;
use App\Domains\Payment\Exceptions\StatementNotFiscalInvoiceException;
use App\Domains\Payment\Exceptions\UnsupportedExportFormatException;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\SettlementStatement;
use App\Domains\Payment\Models\SettlementStatementLine;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Services\BookingCommissionSnapshotService;
use App\Domains\Payment\Services\CommissionRuleService;
use App\Domains\Payment\Services\LedgerService;
use App\Domains\Payment\Services\SettlementStatementExportService;
use App\Domains\Payment\Services\SettlementStatementService;
use App\Domains\Payment\Support\FinanceAuditActions;
use App\Domains\Payment\Support\FinanceAuditWriter;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

uses(RefreshDatabase::class);

if (! function_exists('seedF6LedgerActivity')) {
    /**
     * @return array{admin: User, partner: Partner, tour: Tour, traveler: User, booking_eur: Booking, booking_jpy: Booking, booking_kwd: Booking}
     */
    function seedF6LedgerActivity(): array
    {
        $admin = User::factory()->admin()->create();
        $partner = makePartner();
        $partner->update([
            'stripe_account_id' => 'acct_f6_' . Str::lower(Str::random(10)),
            'stripe_charges_enabled' => true,
        ]);

        $category = Category::firstOrCreate(['slug' => 'f6-tours'], ['name' => 'F6 Tours']);
        $tour = Tour::create([
            'partner_id' => $partner->id,
            'category_id' => $category->id,
            'slug' => 'f6-tour-' . Str::lower(Str::random(8)),
            'location' => 'Rome, Italy',
            'duration_minutes' => 180,
            'duration_label' => '3 hours',
            'group_size_min' => 1,
            'group_size_max' => 10,
            'price_amount' => 20000,
            'currency' => 'EUR',
            'status' => 'published',
        ]);

        $traveler = User::factory()->traveler()->create([
            'name' => 'Secret Traveler PII',
            'email' => 'secret-traveler-pii@example.test',
            'email_verified_at' => now(),
        ]);

        app(CommissionRuleService::class)->createRule($admin, [
            'rule_code' => 'DEFAULT',
            'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
            'rate_bps' => 1500,
            'effective_from' => '2026-10-01T00:00:00Z',
            'reason' => 'OC-F-01 baseline',
        ], activate: true);

        $snapshotService = app(BookingCommissionSnapshotService::class);
        $ledger = app(LedgerService::class);
        $effectiveAt = CarbonImmutable::parse('2026-11-15T12:00:00Z');

        $make = function (int $gross, string $currency) use ($traveler, $tour, $partner, $snapshotService, $ledger, $effectiveAt): array {
            $booking = Booking::create([
                'reference' => Booking::generateReference(),
                'traveler_id' => $traveler->id,
                'tour_id' => $tour->id,
                'tour_date' => '2026-11-20',
                'participant_count' => 1,
                'price_per_person' => $gross,
                'total_price' => $gross,
                'currency' => $currency,
                'status' => Booking::STATUS_CONFIRMED,
                'locale' => 'en',
            ]);
            $pi = 'pi_f6_' . Str::lower(Str::random(12));
            $ch = 'ch_f6_' . Str::lower(Str::random(12));
            $payment = Payment::create([
                'booking_id' => $booking->id,
                'stripe_payment_intent_id' => $pi,
                'type' => 'charge',
                'amount' => $gross,
                'currency' => $currency,
                'status' => 'succeeded',
                'metadata' => ['provider_account' => 'platform', 'livemode' => false],
            ]);
            $snapshotService->captureForBooking($booking, $partner->fresh(), $effectiveAt);
            $ledger->recordVerifiedCharge($payment, new ChargeFacts(
                id: $ch,
                account: 'platform',
                livemode: false,
                paymentIntentId: $pi,
                invoiceId: null,
                amount: $gross,
                currency: $currency,
            ));

            // Backdate effective_at into November 2026 for previous-month schedule testing.
            DB::statement(
                'ALTER TABLE supplier_earning_ledger_entries DISABLE TRIGGER trg_sele_append_only',
            );
            DB::table('supplier_earning_ledger_entries')
                ->where('booking_id', $booking->id)
                ->update(['effective_at' => $effectiveAt]);
            DB::statement(
                'ALTER TABLE supplier_earning_ledger_entries ENABLE TRIGGER trg_sele_append_only',
            );

            return ['booking' => $booking, 'payment' => $payment, 'pi' => $pi, 'ch' => $ch];
        };

        $eur = $make(20000, 'EUR');
        // Partial refund 10000 EUR (proportional commission reversal 1500)
        $ledger->recordVerifiedRefund($eur['payment'], new RefundFacts(
            id: 're_f6_' . Str::lower(Str::random(10)),
            account: 'platform',
            livemode: false,
            chargeId: $eur['ch'],
            paymentIntentId: $eur['pi'],
            amount: 10000,
            currency: 'EUR',
            status: 'succeeded',
        ));
        DB::statement('ALTER TABLE supplier_earning_ledger_entries DISABLE TRIGGER trg_sele_append_only');
        DB::table('supplier_earning_ledger_entries')
            ->where('booking_id', $eur['booking']->id)
            ->update(['effective_at' => $effectiveAt]);
        DB::statement('ALTER TABLE supplier_earning_ledger_entries ENABLE TRIGGER trg_sele_append_only');

        $jpy = $make(10000, 'JPY');
        $kwd = $make(100000, 'KWD');

        return [
            'admin' => $admin,
            'partner' => $partner->fresh(),
            'tour' => $tour,
            'traveler' => $traveler,
            'booking_eur' => $eur['booking'],
            'booking_jpy' => $jpy['booking'],
            'booking_kwd' => $kwd['booking'],
        ];
    }
}

it('generates UTC day-1 drafts and auto-issues on UTC day-5 strictly segregated by currency with exact accounting identity', function () {
    $f = seedF6LedgerActivity();
    $service = app(SettlementStatementService::class);

    // Day 1 (2026-12-01 02:00 UTC): generate drafts for November 2026.
    $drafts = $service->generateMonthlyDraftsForPreviousMonth(CarbonImmutable::parse('2026-12-01T02:00:00Z'));
    expect($drafts)->toHaveCount(3);

    // Re-running day-1 generation is strictly idempotent (zero duplicates).
    $draftsAgain = $service->generateMonthlyDraftsForPreviousMonth(CarbonImmutable::parse('2026-12-01T02:05:00Z'));
    expect(SettlementStatement::where('partner_id', $f['partner']->id)->count())->toBe(3)
        ->and($draftsAgain)->toHaveCount(3);

    $byCurrency = collect($drafts)->keyBy('currency');

    // EUR: gross 20000 - commission 3000 - refund 10000 + refund_comm_rev 1500 = closing 8500
    $eur = $byCurrency['EUR'];
    expect($eur->status)->toBe(SettlementStatement::STATUS_DRAFT)
        ->and($eur->document_classification)->toBe(SettlementStatement::CLASSIFICATION_NON_FISCAL)
        ->and($eur->minor_unit_exponent)->toBe(2)
        ->and($eur->gross_sales_minor)->toBe(20000)
        ->and($eur->commission_minor)->toBe(3000)
        ->and($eur->refund_principal_minor)->toBe(10000)
        ->and($eur->refund_commission_reversal_minor)->toBe(1500)
        ->and($eur->closing_balance_minor)->toBe(8500)
        ->and($eur->lines)->toHaveCount(4);

    // JPY (exp 0): gross 10000 - commission 1500 = 8500
    expect($byCurrency['JPY']->minor_unit_exponent)->toBe(0)
        ->and($byCurrency['JPY']->closing_balance_minor)->toBe(8500);

    // KWD (exp 3): gross 100000 - commission 15000 = 85000
    expect($byCurrency['KWD']->minor_unit_exponent)->toBe(3)
        ->and($byCurrency['KWD']->closing_balance_minor)->toBe(85000);

    // Day 5 (2026-12-05 02:00 UTC): auto-issue cleanly with zero critical discrepancies.
    $result = $service->autoIssuePendingDraftsForPreviousMonth(CarbonImmutable::parse('2026-12-05T02:00:00Z'));
    expect($result['issued'])->toHaveCount(3)
        ->and($result['held_discrepancy'])->toBeEmpty();

    foreach ($result['issued'] as $issued) {
        expect($issued->status)->toBe(SettlementStatement::STATUS_ISSUED)
            ->and($issued->content_sha256)->toMatch('/\A[0-9a-f]{64}\z/')
            ->and($issued->issued_at)->not->toBeNull();
    }
});

it('holds statements in held_discrepancy when open critical exceptions exist and issues cleanly once resolved', function () {
    $f = seedF6LedgerActivity();
    $service = app(SettlementStatementService::class);

    $draft = $service->generateDraft($f['partner']->id, 'EUR', 2026, 11, $f['admin']);

    $exception = FinancialReconciliationException::create([
        'dedupe_key' => 'f6-critical-' . Str::random(8),
        'exception_type' => 'transfer_amount_mismatch',
        'severity' => FinancialReconciliationException::SEVERITY_CRITICAL,
        'status' => FinancialReconciliationException::STATUS_OPEN,
        'partner_id' => $f['partner']->id,
        'booking_id' => $f['booking_eur']->id,
        'currency' => 'EUR',
        'expected_amount_minor' => 17000,
        'observed_amount_minor' => 16999,
        'delta_minor' => -1,
        'summary' => 'Critical mismatch blocking auto-issue',
        'details' => [],
        'first_detected_at' => CarbonImmutable::parse('2026-11-20T00:00:00Z'),
        'last_seen_at' => CarbonImmutable::parse('2026-11-20T00:00:00Z'),
        'occurrence_count' => 1,
    ]);

    // Auto-issue holds instead of throwing.
    $auto = $service->autoIssuePendingDraftsForPreviousMonth(CarbonImmutable::parse('2026-12-05T02:00:00Z'));
    expect($auto['issued'])->toBeEmpty()
        ->and($auto['held_discrepancy'])->toHaveCount(1);

    $held = $draft->fresh();
    expect($held->status)->toBe(SettlementStatement::STATUS_DRAFT)
        ->and($held->has_open_discrepancies)->toBeTrue()
        ->and($held->isHeldForDiscrepancy())->toBeTrue()
        ->and($held->effectiveIssuanceState())->toBe(SettlementStatement::ISSUANCE_STATE_HELD_DISCREPANCY);

    // Manual issue throws 422 while critical exception remains open.
    expect(fn () => $service->issueStatement($held, $f['admin'], autoIssue: false))
        ->toThrow(StatementHasOpenDiscrepanciesException::class);

    // Resolve exception -> statement issues cleanly!
    $exception->update([
        'status' => FinancialReconciliationException::STATUS_RESOLVED,
        'resolved_by_user_id' => $f['admin']->id,
        'resolved_at' => now(),
        'resolution_notes' => 'Resolved discrepancy',
    ]);

    $issued = $service->issueStatement($held->fresh(), $f['admin']);
    expect($issued->status)->toBe(SettlementStatement::STATUS_ISSUED)
        ->and($issued->has_open_discrepancies)->toBeFalse()
        ->and($issued->content_sha256)->toMatch('/\A[0-9a-f]{64}\z/');
});

it('enforces immutability (55000), non-fiscal F5 gate, and explicit v+1 correction superseding', function () {
    $f = seedF6LedgerActivity();
    $service = app(SettlementStatementService::class);

    // F5 gate: fiscal tax-invoice classification rejected.
    expect(fn () => $service->generateDraft($f['partner']->id, 'EUR', 2026, 11, $f['admin'], 'tax_invoice'))
        ->toThrow(StatementNotFiscalInvoiceException::class);

    $v1 = $service->generateDraft($f['partner']->id, 'EUR', 2026, 11, $f['admin']);
    $v1 = $service->issueStatement($v1, $f['admin']);

    // Re-issuing an already issued statement throws 409 STATEMENT_IMMUTABLE.
    expect(fn () => $service->issueStatement($v1, $f['admin']))
        ->toThrow(StatementImmutableException::class);

    // Eloquent guard blocks mutation & deletion.
    $v1->gross_sales_minor = 999999;
    expect($v1->save())->toBeFalse()
        ->and($v1->delete())->toBeFalse();

    // PostgreSQL triggers veto UPDATE/DELETE with SQLSTATE 55000.
    try {
        DB::transaction(fn () => DB::table('settlement_statements')->where('id', $v1->id)->update(['gross_sales_minor' => 999999]));
        $this->fail('Expected SQLSTATE 55000 on issued statement UPDATE.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0] ?? $e->getCode())->toBe('55000');
    }

    $line = SettlementStatementLine::where('statement_id', $v1->id)->firstOrFail();
    try {
        DB::transaction(fn () => DB::table('settlement_statement_lines')->where('id', $line->id)->update(['amount_minor' => 1]));
        $this->fail('Expected SQLSTATE 55000 on statement line UPDATE.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0] ?? $e->getCode())->toBe('55000');
    }

    // Create explicit v2 correction statement superseding v1.
    $v2 = $service->createCorrectionStatement($v1->fresh(), 'Post-close reconciliation credit adjustment', $f['admin']);
    $v1Reloaded = $v1->fresh();

    expect($v2->version)->toBe(2)
        ->and($v2->status)->toBe(SettlementStatement::STATUS_ISSUED)
        ->and($v2->document_type)->toBe(SettlementStatement::TYPE_ADJUSTMENT)
        ->and($v2->supersedes_statement_id)->toBe($v1->id)
        ->and($v2->document_classification)->toBe(SettlementStatement::CLASSIFICATION_NON_FISCAL)
        ->and($v1Reloaded->status)->toBe(SettlementStatement::STATUS_SUPERSEDED)
        ->and($v1Reloaded->superseded_by_statement_id)->toBe($v2->id);
});

it('exports governed PDF (EN/ES/IT non-fiscal) and formula-safe CSV with zero traveler PII, rejects XLSX, and enforces audit veto', function () {
    $f = seedF6LedgerActivity();
    $statementService = app(SettlementStatementService::class);
    $exportService = app(SettlementStatementExportService::class);

    $draft = $statementService->generateDraft($f['partner']->id, 'EUR', 2026, 11, $f['admin']);

    // Inject a formula-injection payload directly into an extra statement line description.
    SettlementStatementLine::create([
        'statement_id' => $draft->id,
        'line_number' => 99,
        'booking_id' => $f['booking_eur']->id,
        'booking_reference' => '=CMD|\' /C calc\'!A0',
        'line_type' => 'booking_gross_earning',
        'direction' => 'credit',
        'amount_minor' => 100,
        'currency' => 'EUR',
        'provenance' => SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT,
        'description' => '+1+1 @SUM(A1:A10)',
        'effective_at' => CarbonImmutable::parse('2026-11-16T00:00:00Z'),
    ]);

    $issued = $statementService->issueStatement($draft, $f['admin']);

    // XLSX deferred under OC-F-04 -> 422 UNSUPPORTED_EXPORT_FORMAT.
    expect(fn () => $exportService->export($issued, 'xlsx', $f['admin']))
        ->toThrow(UnsupportedExportFormatException::class);

    // PDF export via barryvdh/laravel-dompdf -> valid %PDF- bytes, non-fiscal headers, zero traveler PII.
    $pdf = $exportService->export($issued, 'pdf', $f['admin'], 'en');
    expect($pdf->mimeType)->toBe('application/pdf')
        ->and(str_starts_with($pdf->content, '%PDF-'))->toBeTrue()
        ->and(strlen($pdf->content))->toBeGreaterThan(500)
        ->and($pdf->headers['Cache-Control'])->toBe('private, no-store')
        ->and($pdf->headers['X-Document-Classification'])->toBe(SettlementStatement::CLASSIFICATION_NON_FISCAL);

    // Verify EN/ES/IT disclaimers & zero traveler PII in rendered HTML.
    $lines = SettlementStatementLine::where('statement_id', $issued->id)->orderBy('line_number')->get();
    foreach (['en', 'es', 'it'] as $locale) {
        $html = $exportService->renderHtml($issued, $lines, $locale);
        expect($html)->toContain(SettlementStatementExportService::localizedDisclaimer($locale))
            ->not->toContain('Secret Traveler PII')
            ->not->toContain('secret-traveler-pii@example.test');
    }

    // Governed CSV export -> formula-injection cells neutralized, zero traveler PII.
    $csv = $exportService->export($issued, 'csv', $f['admin'], 'en');
    expect($csv->mimeType)->toBe('text/csv; charset=UTF-8')
        ->and($csv->content)->toContain('settlement_statement_non_fiscal')
        ->and($csv->content)->toContain(SettlementStatementExportService::localizedDisclaimer('en'))
        ->and($csv->content)->toContain("\"'=CMD|' /C calc'!A0\"")
        ->and($csv->content)->toContain("'+1+1 @SUM(A1:A10)")
        ->and($csv->content)->not->toContain('Secret Traveler PII')
        ->and($csv->content)->not->toContain('secret-traveler-pii@example.test');

    // Audit records exist for both exports.
    expect(GovernanceAuditLog::where('action', FinanceAuditActions::STATEMENT_EXPORTED)
        ->where('target_type', 'settlement_statement')
        ->where('target_id', $issued->id)
        ->count())->toBe(2);

    // Unit checks on direct formula neutralizer & exact decimal-shift formatter.
    expect(SettlementStatementExportService::neutralizeCsvCell('=1+1'))->toBe("'=1+1")
        ->and(SettlementStatementExportService::neutralizeCsvCell('+1+1'))->toBe("'+1+1")
        ->and(SettlementStatementExportService::neutralizeCsvCell('-1+1'))->toBe("'-1+1")
        ->and(SettlementStatementExportService::neutralizeCsvCell('@SUM(A1)'))->toBe("'@SUM(A1)")
        ->and(SettlementStatementExportService::formatMinorUnits(10000, 0))->toBe('10000')
        ->and(SettlementStatementExportService::formatMinorUnits(12345, 2))->toBe('123.45')
        ->and(SettlementStatementExportService::formatMinorUnits(12345, 3))->toBe('12.345')
        ->and(SettlementStatementExportService::formatMinorUnits(-50, 2))->toBe('-0.50');

    // Audit-veto rollback: simulate GovernanceAuditService throwing -> 503, zero bytes exported.
    $brokenAudit = Mockery::mock(GovernanceAuditService::class);
    $brokenAudit->shouldReceive('log')->andThrow(new RuntimeException('Audit store offline'));
    $failingExporter = new SettlementStatementExportService(new FinanceAuditWriter($brokenAudit));

    expect(fn () => $failingExporter->export($issued, 'csv', $f['admin']))
        ->toThrow(ServiceUnavailableHttpException::class);
});
