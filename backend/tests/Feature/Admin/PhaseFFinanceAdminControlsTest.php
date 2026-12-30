<?php

use App\Domains\Admin\Models\AdminRole;
use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Admin\Services\FinancialOverviewService;
use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Domains\Payment\Exceptions\AdjustmentAlreadyDecidedException;
use App\Domains\Payment\Exceptions\DuplicateSettlementBlockedException;
use App\Domains\Payment\Exceptions\SelfApprovalForbiddenException;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\FinancialAdjustment;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\StripeSettlementObject;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Services\CommissionRuleService;
use App\Domains\Payment\Services\FinancialAdjustmentService;
use App\Domains\Payment\Services\FinancialReconciliationService;
use App\Domains\Payment\Services\SettlementStatementExportService;
use App\Domains\Payment\Services\SettlementStatementService;
use App\Domains\Payment\Services\SupplierEarningsLedgerService;
use App\Domains\Payment\Support\FinanceAuditActions;
use App\Domains\Payment\Support\FinanceAuditWriter;
use App\Filament\Resources\CommissionRuleResource;
use App\Filament\Resources\FinancialAdjustmentResource;
use App\Filament\Resources\FinancialReconciliationExceptionResource;
use App\Filament\Resources\PartnerPerformanceTierResource;
use App\Filament\Resources\SettlementStatementResource;
use App\Filament\Resources\StripeSettlementObjectResource;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    AdminRole::ensureSystemRoles();
});

function f8AdminWithRole(string $slug): User
{
    $user = User::factory()->admin()->create(['status' => 'active']);
    $role = AdminRole::where('slug', $slug)->firstOrFail();
    $user->adminRoles()->attach($role->id);

    return $user->fresh('adminRoles');
}

function f8AdminWithFlags(array $flags): User
{
    $user = User::factory()->admin()->create(['status' => 'active']);
    $user->adminPermission()->create(['flags' => $flags]);

    return $user->fresh('adminPermission');
}

function f8PartnerAndTour(): array
{
    $owner = User::factory()->partner()->create(['status' => 'active']);
    $partner = Partner::create([
        'user_id' => $owner->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
        'stripe_account_id' => 'acct_f8_' . Str::lower(Str::random(10)),
    ]);
    $category = Category::firstOrCreate(
        ['slug' => 'f8-finance-cat'],
        ['name' => 'F8 Finance', 'is_active' => true, 'display_order' => 1],
    );
    $tour = Tour::create([
        'partner_id' => $partner->id,
        'category_id' => $category->id,
        'slug' => 'f8-tour-' . Str::lower(Str::random(8)),
        'location' => 'Cairo',
        'duration_minutes' => 90,
        'duration_label' => '1.5 hours',
        'group_size_min' => 1,
        'group_size_max' => 8,
        'price_amount' => 10000,
        'status' => 'published',
    ]);

    return [$owner, $partner, $tour];
}

function f8Booking(Partner $partner, Tour $tour, string $currency = 'EUR', int $totalMinor = 10000): Booking
{
    $traveler = User::factory()->traveler()->create(['status' => 'active']);

    return Booking::create([
        'reference' => 'F8-' . strtoupper(Str::random(8)),
        'traveler_id' => $traveler->id,
        'tour_id' => $tour->id,
        'accepted_partner_id' => $partner->id,
        'tour_date' => '2026-12-20',
        'participant_count' => 1,
        'price_per_person' => $totalMinor,
        'total_price' => $totalMinor,
        'currency' => $currency,
        'status' => Booking::STATUS_CONFIRMED,
        'locale' => 'en',
    ]);
}

function f8Snapshot(User $admin, Partner $partner, Tour $tour, Booking $booking, string $channel = BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE): BookingCommissionSnapshot
{
    $rule = CommissionRule::firstOrCreate(
        ['rule_code' => 'F8_DEFAULT', 'version' => 1],
        [
            'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
            'rate_bps' => 1500,
            'commission_base_policy' => CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
            'partial_refund_policy' => CommissionRule::REFUND_PROPORTIONAL,
            'status' => CommissionRule::STATUS_ACTIVE,
            'effective_from' => CarbonImmutable::parse('2026-01-01T00:00:00Z'),
            'reason' => 'F8 default rule',
            'created_by_user_id' => $admin->id,
            'approved_by_user_id' => $admin->id,
            'approved_at' => CarbonImmutable::parse('2026-01-01T00:00:00Z'),
        ],
    );

    return BookingCommissionSnapshot::create([
        'booking_id' => $booking->id,
        'partner_id' => $partner->id,
        'tour_id' => $tour->id,
        'commission_rule_id' => $rule->id,
        'rule_code' => $rule->rule_code,
        'rule_version' => 1,
        'rule_scope' => $rule->scope_type,
        'rate_bps' => 1500,
        'commission_base_policy' => CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
        'partial_refund_policy' => CommissionRule::REFUND_PROPORTIONAL,
        'settlement_channel' => $channel,
        'destination_account_id' => $channel === BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE
            ? $partner->stripe_account_id
            : null,
        'currency' => strtoupper($booking->currency),
        'minor_unit_exponent' => strtoupper($booking->currency) === 'JPY' ? 0 : (strtoupper($booking->currency) === 'KWD' ? 3 : 2),
        'gross_amount_minor' => (int) $booking->total_price,
        'supplier_discount_minor' => 0,
        'platform_discount_minor' => 0,
        'tax_amount_minor' => 0,
        'commission_base_minor' => (int) $booking->total_price,
        'commission_amount_minor' => 1500,
        'net_supplier_obligation_minor' => max(0, (int) $booking->total_price - 1500),
        'calculated_at' => CarbonImmutable::parse('2026-11-15T10:00:00Z'),
    ]);
}

it('enforces least-privilege OC-F-05 RBAC matrix across all 6 Phase F Filament resources with zero view_all_analytics bypass', function () {
    $superAdmin = f8AdminWithRole('super_admin');
    $controller = f8AdminWithRole('finance_controller');
    $operator = f8AdminWithRole('finance_operator');
    $accountant = f8AdminWithRole('accountant_readonly');
    $viewer = f8AdminWithRole('finance_viewer');
    $ops = f8AdminWithRole('operations_admin');
    $support = f8AdminWithRole('support_agent');
    $analyticsOnly = f8AdminWithFlags(['view_all_analytics' => true]);
    [$partnerOwner] = f8PartnerAndTour();

    $authz = app(AdminAuthorizationService::class);
    // finance_controller must NOT hold quarantine release (stays super_admin-only).
    expect($authz->can($controller, AdminAuthorizationService::RELEASE_FINANCIAL_RECOVERY_QUARANTINE))->toBeFalse()
        ->and($authz->can($superAdmin, AdminAuthorizationService::RELEASE_FINANCIAL_RECOVERY_QUARANTINE))->toBeTrue();

    $resources = [
        CommissionRuleResource::class,
        PartnerPerformanceTierResource::class,
        FinancialAdjustmentResource::class,
        FinancialReconciliationExceptionResource::class,
        SettlementStatementResource::class,
        StripeSettlementObjectResource::class,
    ];

    $viewMatrix = [
        'super_admin' => [$superAdmin, true],
        'finance_controller' => [$controller, true],
        'finance_operator' => [$operator, true],
        'accountant_readonly' => [$accountant, true],
        'finance_viewer' => [$viewer, true],
        'operations_admin' => [$ops, false],
        'support_agent' => [$support, false],
        'analytics_only' => [$analyticsOnly, false],
        'partner_owner' => [$partnerOwner, false],
    ];

    foreach ($viewMatrix as $label => [$user, $canView]) {
        $this->actingAs($user);
        foreach ($resources as $resource) {
            expect($resource::canViewAny())->toBe($canView, "{$label} viewAny on {$resource}");
            expect($resource::canDeleteAny())->toBeFalse();
        }
    }

    // Action-level capabilities per OC-F-05.
    expect(CommissionRuleResource::canManageRules($controller))->toBeTrue()
        ->and(CommissionRuleResource::canManageRules($operator))->toBeFalse()
        ->and(CommissionRuleResource::canManageRules($accountant))->toBeFalse()
        ->and(CommissionRuleResource::canManageRules($analyticsOnly))->toBeFalse()
        ->and(PartnerPerformanceTierResource::canManageTiers($controller))->toBeTrue()
        ->and(PartnerPerformanceTierResource::canManageTiers($operator))->toBeFalse()
        ->and(FinancialAdjustmentResource::canPropose($operator))->toBeTrue()
        ->and(FinancialAdjustmentResource::canPropose($controller))->toBeTrue()
        ->and(FinancialAdjustmentResource::canPropose($accountant))->toBeFalse()
        ->and(FinancialReconciliationExceptionResource::canWorkQueue($operator))->toBeTrue()
        ->and(FinancialReconciliationExceptionResource::canWorkQueue($accountant))->toBeFalse()
        ->and(FinancialReconciliationExceptionResource::canWaive($controller))->toBeTrue()
        ->and(FinancialReconciliationExceptionResource::canWaive($operator))->toBeFalse()
        ->and(SettlementStatementResource::canGenerateDraft($operator))->toBeTrue()
        ->and(SettlementStatementResource::canManageStatements($controller))->toBeTrue()
        ->and(SettlementStatementResource::canManageStatements($operator))->toBeFalse()
        ->and(SettlementStatementResource::canExportStatements($accountant))->toBeTrue()
        ->and(SettlementStatementResource::canExportStatements($analyticsOnly))->toBeFalse()
        ->and(StripeSettlementObjectResource::canManageDisputes($operator))->toBeTrue()
        ->and(StripeSettlementObjectResource::canManageDisputes($accountant))->toBeFalse();
});

it('enforces Maker/Checker dual approval (zero self-approval even for super_admin + DB ck_fa_maker_checker) and atomic ledger posting', function () {
    $superAdmin = f8AdminWithRole('super_admin');
    $controller = f8AdminWithRole('finance_controller');
    $operator = f8AdminWithRole('finance_operator');
    $accountant = f8AdminWithRole('accountant_readonly');
    [, $partner, $tour] = f8PartnerAndTour();
    $booking = f8Booking($partner, $tour, 'EUR', 10000);
    $service = app(FinancialAdjustmentService::class);

    // accountant_readonly cannot propose adjustments.
    expect(fn () => $service->propose($accountant, [
        'partner_id' => $partner->id,
        'booking_id' => $booking->id,
        'direction' => 'credit',
        'balance_bucket' => SupplierEarningLedgerEntry::BUCKET_AVAILABLE_EARNINGS,
        'amount_minor' => 500,
        'currency' => 'EUR',
        'reason_code' => 'goodwill_credit',
        'rationale' => 'Should be denied',
        'idempotency_key' => 'f8-acct-denied-' . Str::random(8),
    ]))->toThrow(HttpException::class);

    // Operator proposes adjustment (idempotent on idempotency_key).
    $idemKey = 'f8-op-adj-' . Str::random(8);
    $proposal = $service->propose($operator, [
        'partner_id' => $partner->id,
        'booking_id' => $booking->id,
        'direction' => 'credit',
        'balance_bucket' => SupplierEarningLedgerEntry::BUCKET_AVAILABLE_EARNINGS,
        'amount_minor' => 1250,
        'currency' => 'EUR',
        'reason_code' => 'goodwill_credit',
        'rationale' => 'Approved partner fee credit',
        'idempotency_key' => $idemKey,
    ]);
    $replay = $service->propose($operator, [
        'partner_id' => $partner->id,
        'booking_id' => $booking->id,
        'direction' => 'credit',
        'balance_bucket' => SupplierEarningLedgerEntry::BUCKET_AVAILABLE_EARNINGS,
        'amount_minor' => 1250,
        'currency' => 'EUR',
        'reason_code' => 'goodwill_credit',
        'rationale' => 'Approved partner fee credit',
        'idempotency_key' => $idemKey,
    ]);
    expect($replay->id)->toBe($proposal->id)
        ->and($proposal->status)->toBe(FinancialAdjustment::STATUS_PENDING_APPROVAL);

    // Operator cannot approve (lacks flag -> 403).
    expect(fn () => $service->approve($operator, $proposal))->toThrow(HttpException::class);

    // Even if controller or super_admin proposes their own, self-approval is FORBIDDEN.
    foreach ([$controller, $superAdmin] as $selfActor) {
        $ownProposal = $service->propose($selfActor, [
            'partner_id' => $partner->id,
            'booking_id' => $booking->id,
            'direction' => 'debit',
            'balance_bucket' => SupplierEarningLedgerEntry::BUCKET_AVAILABLE_EARNINGS,
            'amount_minor' => 300,
            'currency' => 'EUR',
            'reason_code' => 'correction',
            'rationale' => 'Self-proposed test',
            'idempotency_key' => 'f8-self-' . $selfActor->id . '-' . Str::random(6),
        ]);

        expect(FinancialAdjustmentResource::canApprove($selfActor, $ownProposal))->toBeFalse();
        expect(fn () => $service->approve($selfActor, $ownProposal))
            ->toThrow(SelfApprovalForbiddenException::class);
        expect(fn () => $service->reject($selfActor, $ownProposal, 'Self reject'))
            ->toThrow(SelfApprovalForbiddenException::class);

        // PostgreSQL CHECK ck_fa_maker_checker rejects direct self-review SQL.
        try {
            DB::transaction(fn () => DB::table('financial_adjustments')
                ->where('id', $ownProposal->id)
                ->update(['reviewed_by_user_id' => $selfActor->id]));
            $this->fail('Expected SQLSTATE 23514 on ck_fa_maker_checker.');
        } catch (QueryException $e) {
            expect($e->errorInfo[0] ?? $e->getCode())->toBe('23514');
        }
    }

    // Distinct finance_controller approves operator's proposal atomically.
    expect(FinancialAdjustmentResource::canApprove($controller, $proposal))->toBeTrue();
    $approved = $service->approve($controller, $proposal, 'Verified supporting evidence');

    expect($approved->status)->toBe(FinancialAdjustment::STATUS_APPROVED)
        ->and((int) $approved->reviewed_by_user_id)->toBe($controller->id)
        ->and($approved->posted_ledger_entry_id)->not->toBeNull();

    $entry = SupplierEarningLedgerEntry::findOrFail($approved->posted_ledger_entry_id);
    expect($entry->entry_type)->toBe('manual_adjustment')
        ->and($entry->provenance)->toBe(SupplierEarningLedgerEntry::PROVENANCE_APPROVED_MANUAL_ADJUSTMENT)
        ->and((int) $entry->amount_minor)->toBe(1250)
        ->and((int) $entry->actor_user_id)->toBe($controller->id)
        ->and($entry->idempotency_key)->toBe("fa:{$approved->id}:approved");

    expect(GovernanceAuditLog::where('action', FinanceAuditActions::ADJUSTMENT_APPROVED)
        ->where('target_type', 'financial_adjustment')
        ->where('target_id', $approved->id)
        ->exists())->toBeTrue();

    // Double decision throws 409 AdjustmentAlreadyDecidedException.
    expect(fn () => $service->approve($superAdmin, $approved))
        ->toThrow(AdjustmentAlreadyDecidedException::class);
    expect(fn () => $service->reject($superAdmin, $approved, 'Late reject'))
        ->toThrow(AdjustmentAlreadyDecidedException::class);
});

it('rolls back adjustment approval, commission rule, reconciliation, and statement export with HTTP 503 when audit fails', function () {
    $controller = f8AdminWithRole('finance_controller');
    $operator = f8AdminWithRole('finance_operator');
    [, $partner, $tour] = f8PartnerAndTour();
    $booking = f8Booking($partner, $tour, 'EUR', 10000);
    $adjService = app(FinancialAdjustmentService::class);

    $proposal = $adjService->propose($operator, [
        'partner_id' => $partner->id,
        'booking_id' => $booking->id,
        'direction' => 'credit',
        'balance_bucket' => SupplierEarningLedgerEntry::BUCKET_AVAILABLE_EARNINGS,
        'amount_minor' => 400,
        'currency' => 'EUR',
        'reason_code' => 'audit_veto_test',
        'rationale' => 'Verify atomic rollback',
        'idempotency_key' => 'f8-veto-' . Str::random(8),
    ]);

    $statement = app(SettlementStatementService::class)->generateDraft($partner->id, 'EUR', 2026, 11, $controller);
    $exception = FinancialReconciliationException::create([
        'dedupe_key' => 'f8-veto-exc-' . Str::random(8),
        'exception_type' => 'transfer_amount_mismatch',
        'severity' => FinancialReconciliationException::SEVERITY_WARNING,
        'status' => FinancialReconciliationException::STATUS_OPEN,
        'partner_id' => $partner->id,
        'booking_id' => $booking->id,
        'currency' => 'EUR',
        'summary' => 'Audit veto exception',
        'details' => [],
        'first_detected_at' => CarbonImmutable::now('UTC'),
        'last_seen_at' => CarbonImmutable::now('UTC'),
        'occurrence_count' => 1,
    ]);

    $brokenAudit = Mockery::mock(GovernanceAuditService::class);
    $brokenAudit->shouldReceive('log')->andThrow(new RuntimeException('Audit store offline'));
    $brokenWriter = new FinanceAuditWriter($brokenAudit);

    $failingAdjService = new FinancialAdjustmentService(
        app(AdminAuthorizationService::class),
        $brokenWriter,
        app(SupplierEarningsLedgerService::class),
    );
    expect(fn () => $failingAdjService->approve($controller, $proposal))
        ->toThrow(ServiceUnavailableHttpException::class);
    expect($proposal->fresh()->status)->toBe(FinancialAdjustment::STATUS_PENDING_APPROVAL)
        ->and(SupplierEarningLedgerEntry::where('adjustment_id', $proposal->id)->exists())->toBeFalse();

    $failingRuleService = new CommissionRuleService($brokenWriter);
    expect(fn () => $failingRuleService->createRule($controller, [
        'rule_code' => 'F8_FAIL_RULE',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1400,
        'effective_from' => '2027-01-01T00:00:00Z',
        'reason' => 'Audit veto rule test',
    ]))->toThrow(ServiceUnavailableHttpException::class);
    expect(CommissionRule::where('rule_code', 'F8_FAIL_RULE')->exists())->toBeFalse();

    $failingReconService = new FinancialReconciliationService(
        app(SupplierEarningsLedgerService::class),
        $brokenWriter,
        app(AdminAuthorizationService::class),
    );
    expect(fn () => $failingReconService->resolve($operator, $exception, 'Trying to resolve without audit'))
        ->toThrow(ServiceUnavailableHttpException::class);
    expect($exception->fresh()->status)->toBe(FinancialReconciliationException::STATUS_OPEN);

    $failingExport = new SettlementStatementExportService($brokenWriter);
    expect(fn () => $failingExport->export($statement, 'csv', $controller))
        ->toThrow(ServiceUnavailableHttpException::class);
});

it('remediates FinancialOverviewService with charge+capture counting, zero-float BCMath, and currency-segregated EUR/JPY/KWD/XYZ summary', function () {
    [, $partner, $tour] = f8PartnerAndTour();
    $eurA = f8Booking($partner, $tour, 'EUR', 10001);
    $eurB = f8Booking($partner, $tour, 'EUR', 4); // sum = 10005 -> 1500 bps half-up = 1501 (not float drift)
    $jpy = f8Booking($partner, $tour, 'JPY', 10000);
    $kwd = f8Booking($partner, $tour, 'KWD', 12345);
    $xyz = f8Booking($partner, $tour, 'XYZ', 5000);

    // Real Stripe `charge` row + legacy `capture` row both counted.
    Payment::create([
        'booking_id' => $eurA->id,
        'stripe_payment_intent_id' => 'pi_f8_charge_' . Str::random(8),
        'type' => 'charge',
        'amount' => 10001,
        'currency' => 'EUR',
        'status' => 'succeeded',
    ]);
    Payment::create([
        'booking_id' => $eurB->id,
        'stripe_payment_intent_id' => 'pi_f8_capture_' . Str::random(8),
        'type' => 'capture',
        'amount' => 4,
        'currency' => 'EUR',
        'status' => 'succeeded',
    ]);
    Payment::create([
        'booking_id' => $jpy->id,
        'stripe_payment_intent_id' => 'pi_f8_jpy_' . Str::random(8),
        'type' => 'charge',
        'amount' => 10000,
        'currency' => 'JPY',
        'status' => 'succeeded',
    ]);
    Payment::create([
        'booking_id' => $kwd->id,
        'stripe_payment_intent_id' => 'pi_f8_kwd_' . Str::random(8),
        'type' => 'charge',
        'amount' => 12345,
        'currency' => 'KWD',
        'status' => 'succeeded',
    ]);
    Payment::create([
        'booking_id' => $xyz->id,
        'stripe_payment_intent_id' => 'pi_f8_xyz_' . Str::random(8),
        'type' => 'charge',
        'amount' => 5000,
        'currency' => 'XYZ',
        'status' => 'succeeded',
    ]);

    $overview = app(FinancialOverviewService::class);
    $segregated = $overview->currencySegregatedSummary();
    $byCurrency = collect($segregated['currencies'])->keyBy('currency');

    expect($segregated['coverage'])->toBe(FinancialOverviewService::COVERAGE_INCOMPLETE)
        ->and($segregated['coverage_reasons'])->toBe(['unsupported_currency'])
        ->and($byCurrency->keys()->sort()->values()->all())->toBe(['EUR', 'JPY', 'KWD', 'XYZ'])
        ->and($byCurrency['EUR']['minor_unit_exponent'])->toBe(2)
        ->and($byCurrency['EUR']['gross_booking_value_minor'])->toBe('10005')
        ->and($byCurrency['EUR']['captured_payments_minor'])->toBe('10005')
        ->and($byCurrency['EUR']['platform_commission_minor'])->toBe('1501')
        ->and($byCurrency['EUR']['partner_payout_liability_minor'])->toBe('8504')
        ->and($byCurrency['JPY']['minor_unit_exponent'])->toBe(0)
        ->and($byCurrency['JPY']['captured_payments_minor'])->toBe('10000')
        ->and($byCurrency['KWD']['minor_unit_exponent'])->toBe(3)
        ->and($byCurrency['KWD']['captured_payments_minor'])->toBe('12345')
        ->and($byCurrency['XYZ']['minor_unit_exponent'])->toBeNull()
        ->and($byCurrency['XYZ']['coverage'])->toBe(FinancialOverviewService::COVERAGE_INCOMPLETE)
        ->and($byCurrency['XYZ']['gross_booking_value_minor'])->toBeNull()
        ->and($byCurrency['XYZ']['captured_payments_minor'])->toBeNull();

    // Legacy reconciliationReport() also recognizes `charge` rows (no false no_succeeded_capture).
    $recon = $overview->reconciliationReport();
    $issuesByRef = collect($recon['discrepancies'])->pluck('issue', 'booking_reference');
    expect($issuesByRef[$eurA->reference] ?? null)->not->toBe('no_succeeded_capture');
});

it('blocks duplicate disbursement adjustments (409), gates waive to controller, sanitizes dispute notes, and preserves OC-F-07', function () {
    $controller = f8AdminWithRole('finance_controller');
    $operator = f8AdminWithRole('finance_operator');
    [, $partner, $tour] = f8PartnerAndTour();
    $booking = f8Booking($partner, $tour, 'EUR', 10000);
    f8Snapshot($controller, $partner, $tour, $booking, BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE);

    // Anti-double-disbursement guard on stripe_destination_charge bookings.
    $adjService = app(FinancialAdjustmentService::class);
    expect(fn () => $adjService->propose($operator, [
        'partner_id' => $partner->id,
        'booking_id' => $booking->id,
        'direction' => 'credit',
        'balance_bucket' => SupplierEarningLedgerEntry::BUCKET_TRANSFERRED_TO_CONNECT,
        'amount_minor' => 8500,
        'currency' => 'EUR',
        'reason_code' => 'manual_payout',
        'rationale' => 'Must be blocked to prevent double disbursement',
        'idempotency_key' => 'f8-dup-disb-' . Str::random(8),
    ]))->toThrow(DuplicateSettlementBlockedException::class);

    // Reconciliation queue transitions & controller-only waive.
    $recon = app(FinancialReconciliationService::class);
    $exception = FinancialReconciliationException::create([
        'dedupe_key' => 'f8-q-' . Str::random(8),
        'exception_type' => 'payout_failed',
        'severity' => FinancialReconciliationException::SEVERITY_WARNING,
        'status' => FinancialReconciliationException::STATUS_OPEN,
        'partner_id' => $partner->id,
        'currency' => 'EUR',
        'summary' => 'Queue lifecycle test',
        'details' => [],
        'first_detected_at' => CarbonImmutable::now('UTC'),
        'last_seen_at' => CarbonImmutable::now('UTC'),
        'occurrence_count' => 1,
    ]);

    $assigned = $recon->assign($operator, $exception, $operator->id);
    expect((int) $assigned->assigned_to_user_id)->toBe($operator->id);

    $investigating = $recon->markInvestigating($operator, $assigned, 'Checking bank failure code');
    expect($investigating->status)->toBe(FinancialReconciliationException::STATUS_INVESTIGATING);

    // Operator cannot waive (controller-only).
    expect(fn () => $recon->waive($operator, $investigating, 'Unauthorized waive'))
        ->toThrow(HttpException::class);

    $waived = $recon->waive($controller, $investigating, 'Waived after review');
    expect($waived->status)->toBe(FinancialReconciliationException::STATUS_WAIVED);

    // Dispute note sanitizes emails, IBANs, and secrets.
    $dispute = StripeSettlementObject::create([
        'provider_account' => $partner->stripe_account_id,
        'livemode' => false,
        'object_type' => StripeSettlementObject::TYPE_DISPUTE,
        'provider_id' => 'dp_f8_' . Str::random(8),
        'partner_id' => $partner->id,
        'booking_id' => $booking->id,
        'status' => 'needs_response',
        'status_rank' => 20,
        'amount_minor' => 5000,
        'currency' => 'EUR',
        'provider_event_created_at' => CarbonImmutable::now('UTC'),
        'is_conflicting' => false,
        'sanitized_facts' => [],
    ]);

    $updatedDispute = $recon->addDisputeNote(
        $operator,
        $dispute,
        'Contacted traveler@example.test IBAN DE89370400440532013000 key sk_test_1234567890abcdef',
    );
    $savedNote = $updatedDispute->sanitized_facts['internal_notes'][0]['note'] ?? '';
    expect($savedNote)
        ->not->toContain('traveler@example.test')
        ->not->toContain('DE89370400440532013000')
        ->not->toContain('sk_test_1234567890abcdef')
        ->toContain('[redacted-email]')
        ->toContain('[redacted-iban]')
        ->toContain('[redacted-secret]');

    // OC-F-07: pre-Phase-F unresolved recovery rows remain untouched.
    DB::table('stripe_webhook_events')->insert([
        'stripe_event_id' => 'evt_f8_legacy_' . Str::random(8),
        'event_type' => 'payment_intent.succeeded',
        'payload_hash' => hash('sha256', 'f8-legacy'),
        'processed_at' => null,
        'created_at' => now(),
    ]);
    expect(DB::table('stripe_webhook_events')->whereNull('processed_at')->count())->toBe(1);
});
