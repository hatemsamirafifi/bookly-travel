<?php

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Domains\Payment\Actions\CreatePaymentIntentAction;
use App\Domains\Payment\Contracts\PaymentGateway;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\Data\CommissionCalculationInput;
use App\Domains\Payment\Exceptions\CommissionRuleImmutableException;
use App\Domains\Payment\Exceptions\CommissionRuleOverlapException;
use App\Domains\Payment\Exceptions\UnsupportedCurrencyException;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Services\ApplicationFeeCalculator;
use App\Domains\Payment\Services\BookingCommissionSnapshotService;
use App\Domains\Payment\Services\CommissionMathService;
use App\Domains\Payment\Services\CommissionRuleResolver;
use App\Domains\Payment\Services\CommissionRuleService;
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
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

uses(RefreshDatabase::class);

if (! function_exists('makeF3Fixtures')) {
    /**
     * @return array{admin: User, partner: Partner, tour: Tour, traveler: User}
     */
    function makeF3Fixtures(bool $connectEnabled = true): array
    {
        $admin = User::factory()->admin()->create();
        $partner = makePartner();
        if ($connectEnabled) {
            $partner->update([
                'stripe_account_id' => 'acct_f3_' . Str::lower(Str::random(10)),
                'stripe_charges_enabled' => true,
            ]);
        }

        $category = Category::firstOrCreate(['slug' => 'f3-tours'], ['name' => 'F3 Tours']);
        $tour = Tour::create([
            'partner_id' => $partner->id,
            'category_id' => $category->id,
            'slug' => 'f3-tour-' . Str::lower(Str::random(8)),
            'location' => 'Luxor, Egypt',
            'duration_minutes' => 180,
            'duration_label' => '3 hours',
            'group_size_min' => 1,
            'group_size_max' => 10,
            'price_amount' => 20000,
            'currency' => 'EUR',
            'status' => 'published',
        ]);

        $traveler = User::factory()->traveler()->create([
            'email_verified_at' => now(),
        ]);

        return [
            'admin' => $admin,
            'partner' => $partner->fresh(),
            'tour' => $tour,
            'traveler' => $traveler,
        ];
    }
}

if (! function_exists('makeF3Booking')) {
    function makeF3Booking(User $traveler, Tour $tour, int $totalPrice = 20000, string $currency = 'EUR'): Booking
    {
        return Booking::create([
            'reference' => Booking::generateReference(),
            'traveler_id' => $traveler->id,
            'tour_id' => $tour->id,
            'tour_date' => now()->addDays(14)->toDateString(),
            'participant_count' => 1,
            'price_per_person' => $totalPrice,
            'total_price' => $totalPrice,
            'currency' => $currency,
            'status' => Booking::STATUS_PENDING_PAYMENT,
            'pending_expires_at' => now()->addMinutes(30),
            'locale' => 'en',
        ]);
    }
}

it('resolves the full deterministic precedence ladder and falls back to 1500 bps', function () {
    config(['services.stripe.platform_commission_percent' => '15.00']);

    $f = makeF3Fixtures();
    $service = app(CommissionRuleService::class);
    $resolver = app(CommissionRuleResolver::class);
    $at = CarbonImmutable::parse('2026-12-15T12:00:00Z');

    // No DB rules yet -> OC-F-01 fallback (1500 bps / gross_minus_supplier_discount / proportional).
    $fallback = $resolver->resolve($f['partner']->id, $f['tour']->id, $at);
    expect($fallback->commissionRule)->toBeNull()
        ->and($fallback->ruleScope)->toBe(CommissionRule::SCOPE_PLATFORM_DEFAULT)
        ->and($fallback->rateBps)->toBe(1500)
        ->and($fallback->commissionBasePolicy)->toBe(CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT)
        ->and($fallback->partialRefundPolicy)->toBe(CommissionRule::REFUND_PROPORTIONAL);

    // 4. platform_default = 1500 bps
    $service->createRule($f['admin'], [
        'rule_code' => 'DEFAULT',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1500,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'OC-F-01 baseline',
    ], activate: true);

    $resolved = $resolver->resolve($f['partner']->id, $f['tour']->id, $at);
    expect($resolved->ruleScope)->toBe(CommissionRule::SCOPE_PLATFORM_DEFAULT)
        ->and($resolved->rateBps)->toBe(1500);

    // 3. performance_tier = 1200 bps (prospective tier active at $at)
    $service->createRule($f['admin'], [
        'rule_code' => 'TIER-GOLD',
        'scope_type' => CommissionRule::SCOPE_PERFORMANCE_TIER,
        'tier_code' => 'GOLD',
        'rate_bps' => 1200,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'Gold tier rate',
    ], activate: true);

    $service->assignPerformanceTier(
        actor: $f['admin'],
        partnerId: $f['partner']->id,
        tierCode: 'GOLD',
        evaluationPeriodStart: CarbonImmutable::parse('2026-09-01T00:00:00Z'),
        evaluationPeriodEnd: CarbonImmutable::parse('2026-12-01T00:00:00Z'),
        metricsSnapshot: ['completed_bookings' => 40, 'dispute_rate_bps' => 0],
        effectiveFrom: CarbonImmutable::parse('2026-12-01T00:00:00Z'),
        effectiveUntil: CarbonImmutable::parse('2027-03-01T00:00:00Z'),
    );

    $resolved = $resolver->resolve($f['partner']->id, $f['tour']->id, $at);
    expect($resolved->ruleScope)->toBe(CommissionRule::SCOPE_PERFORMANCE_TIER)
        ->and($resolved->rateBps)->toBe(1200)
        ->and($resolved->performanceTier)->not->toBeNull();

    // 2. supplier_override = 1000 bps beats performance_tier
    $service->createRule($f['admin'], [
        'rule_code' => 'SUP-' . $f['partner']->id,
        'scope_type' => CommissionRule::SCOPE_SUPPLIER_OVERRIDE,
        'partner_id' => $f['partner']->id,
        'rate_bps' => 1000,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'Negotiated supplier override',
    ], activate: true);

    $resolved = $resolver->resolve($f['partner']->id, $f['tour']->id, $at);
    expect($resolved->ruleScope)->toBe(CommissionRule::SCOPE_SUPPLIER_OVERRIDE)
        ->and($resolved->rateBps)->toBe(1000);

    // 1. product_override = 800 bps beats supplier_override
    $service->createRule($f['admin'], [
        'rule_code' => 'TOUR-' . $f['tour']->id,
        'scope_type' => CommissionRule::SCOPE_PRODUCT_OVERRIDE,
        'tour_id' => $f['tour']->id,
        'rate_bps' => 800,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'Flagship tour override',
    ], activate: true);

    $resolved = $resolver->resolve($f['partner']->id, $f['tour']->id, $at);
    expect($resolved->ruleScope)->toBe(CommissionRule::SCOPE_PRODUCT_OVERRIDE)
        ->and($resolved->rateBps)->toBe(800);
});

it('enforces half-open UTC effective-date boundaries and ignores non-active rules', function () {
    $f = makeF3Fixtures();
    $service = app(CommissionRuleService::class);
    $resolver = app(CommissionRuleResolver::class);

    $service->createRule($f['admin'], [
        'rule_code' => 'DEFAULT',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1500,
        'effective_from' => '2026-01-01T00:00:00Z',
        'reason' => 'Baseline',
    ], activate: true);

    // Draft rule must be ignored even if matching window.
    $service->createRule($f['admin'], [
        'rule_code' => 'SUP-DRAFT',
        'scope_type' => CommissionRule::SCOPE_SUPPLIER_OVERRIDE,
        'partner_id' => $f['partner']->id,
        'rate_bps' => 500,
        'effective_from' => '2026-12-01T00:00:00Z',
        'effective_until' => '2027-01-01T00:00:00Z',
        'reason' => 'Draft override',
    ], activate: false);

    // Active window [2026-12-10T00:00:00Z, 2026-12-20T00:00:00Z)
    $service->createRule($f['admin'], [
        'rule_code' => 'SUP-WINDOW',
        'scope_type' => CommissionRule::SCOPE_SUPPLIER_OVERRIDE,
        'partner_id' => $f['partner']->id,
        'rate_bps' => 900,
        'effective_from' => '2026-12-10T00:00:00Z',
        'effective_until' => '2026-12-20T00:00:00Z',
        'reason' => 'Bounded override',
    ], activate: true);

    // 1 second before start -> default
    expect($resolver->resolve($f['partner']->id, $f['tour']->id, CarbonImmutable::parse('2026-12-09T23:59:59Z'))->rateBps)->toBe(1500);
    // Exact start (inclusive) -> override
    expect($resolver->resolve($f['partner']->id, $f['tour']->id, CarbonImmutable::parse('2026-12-10T00:00:00Z'))->rateBps)->toBe(900);
    // Exact end (exclusive) -> default
    expect($resolver->resolve($f['partner']->id, $f['tour']->id, CarbonImmutable::parse('2026-12-20T00:00:00Z'))->rateBps)->toBe(1500);
    // After end -> default
    expect($resolver->resolve($f['partner']->id, $f['tour']->id, CarbonImmutable::parse('2026-12-25T00:00:00Z'))->rateBps)->toBe(1500);
});

it('rejects equal-priority overlaps via service and PostgreSQL 23P01 and rejects retroactive tiers', function () {
    $f = makeF3Fixtures();
    $service = app(CommissionRuleService::class);

    $service->createRule($f['admin'], [
        'rule_code' => 'DEFAULT',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1500,
        'effective_from' => '2026-12-01T00:00:00Z',
        'effective_until' => '2027-01-01T00:00:00Z',
        'reason' => 'Window 1',
    ], activate: true);

    // Service-level overlap rejection (HTTP 409 / COMMISSION_RULE_OVERLAP).
    expect(fn () => $service->createRule($f['admin'], [
        'rule_code' => 'DEFAULT-OVERLAP',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1800,
        'effective_from' => '2026-12-15T00:00:00Z',
        'effective_until' => '2027-02-01T00:00:00Z',
        'reason' => 'Overlapping',
    ], activate: true))->toThrow(CommissionRuleOverlapException::class);

    // Adjacent window [2027-01-01, 2027-02-01) succeeds.
    $adjacent = $service->createRule($f['admin'], [
        'rule_code' => 'DEFAULT',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1600,
        'effective_from' => '2027-01-01T00:00:00Z',
        'effective_until' => '2027-02-01T00:00:00Z',
        'reason' => 'Adjacent window',
    ], activate: true);
    expect($adjacent->status)->toBe(CommissionRule::STATUS_ACTIVE);

    // Raw DB bypass is still blocked by EXCLUDE USING gist (SQLSTATE 23P01).
    try {
        DB::transaction(function () use ($f): void {
            DB::table('commission_rules')->insert([
                'rule_code' => 'BYPASS-OVERLAP',
                'version' => 1,
                'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
                'rate_bps' => 1700,
                'commission_base_policy' => CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
                'partial_refund_policy' => CommissionRule::REFUND_PROPORTIONAL,
                'status' => CommissionRule::STATUS_ACTIVE,
                'effective_from' => '2026-12-20T00:00:00Z',
                'effective_until' => '2027-01-10T00:00:00Z',
                'reason' => 'DB bypass',
                'created_by_user_id' => $f['admin']->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
        $this->fail('Expected SQLSTATE 23P01 on overlapping active commission_rules row.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0] ?? $e->getCode())->toBe('23P01');
    }

    // Retroactive performance tier rejected.
    expect(fn () => $service->assignPerformanceTier(
        actor: $f['admin'],
        partnerId: $f['partner']->id,
        tierCode: 'GOLD',
        evaluationPeriodStart: CarbonImmutable::parse('2026-09-01T00:00:00Z'),
        evaluationPeriodEnd: CarbonImmutable::parse('2026-12-01T00:00:00Z'),
        metricsSnapshot: ['completed_bookings' => 30],
        effectiveFrom: CarbonImmutable::parse('2026-11-15T00:00:00Z'),
    ))->toThrow(InvalidArgumentException::class);

    // Active tier + overlapping tier rejected.
    $service->assignPerformanceTier(
        actor: $f['admin'],
        partnerId: $f['partner']->id,
        tierCode: 'GOLD',
        evaluationPeriodStart: CarbonImmutable::parse('2026-09-01T00:00:00Z'),
        evaluationPeriodEnd: CarbonImmutable::parse('2026-12-01T00:00:00Z'),
        metricsSnapshot: ['completed_bookings' => 30],
        effectiveFrom: CarbonImmutable::parse('2026-12-01T00:00:00Z'),
        effectiveUntil: CarbonImmutable::parse('2027-03-01T00:00:00Z'),
    );

    expect(fn () => $service->assignPerformanceTier(
        actor: $f['admin'],
        partnerId: $f['partner']->id,
        tierCode: 'PLATINUM',
        evaluationPeriodStart: CarbonImmutable::parse('2026-09-01T00:00:00Z'),
        evaluationPeriodEnd: CarbonImmutable::parse('2026-12-01T00:00:00Z'),
        metricsSnapshot: ['completed_bookings' => 60],
        effectiveFrom: CarbonImmutable::parse('2027-01-01T00:00:00Z'),
        effectiveUntil: CarbonImmutable::parse('2027-04-01T00:00:00Z'),
    ))->toThrow(CommissionRuleOverlapException::class);
});

it('computes integer-exact basis-point commission across 0/2/3-decimal currencies on gross_minus_supplier_discount', function () {
    $math = app(CommissionMathService::class);

    // 0-decimal JPY: gross 10000, supplier discount 1000, platform discount 500, tax 900, stripe fee 300
    // Base = 10000 - 1000 - 900 = 8100 (tax excluded, platform discount not deducted, Stripe fee absorbed by Bookly)
    // Commission = round_half_up(8100 * 1500 / 10000) = 1215
    // Net supplier obligation = 8100 - 1215 = 6885
    $jpy = $math->calculateBreakdown(
        new CommissionCalculationInput(
            grossAmountMinor: 10000,
            currency: 'JPY',
            supplierDiscountMinor: 1000,
            platformDiscountMinor: 500,
            taxAmountMinor: 900,
            stripeFeeMinor: 300,
        ),
        rateBps: 1500,
    );
    expect($jpy->minorUnitExponent)->toBe(0)
        ->and($jpy->commissionBaseMinor)->toBe(8100)
        ->and($jpy->commissionAmountMinor)->toBe(1215)
        ->and($jpy->netSupplierObligationMinor)->toBe(6885);

    // 2-decimal EUR odd half-up cases at 1555 bps
    $cases = [
        [10001, 1555], // 10001 * 1555 = 15551555 -> +5000 = 15556555 / 10000 = 1555
        [19999, 3110], // 19999 * 1555 = 31098445 -> +5000 = 31103445 / 10000 = 3110
        [3333, 518],   // 3333 * 1555 = 5182815 -> +5000 = 5187815 / 10000 = 518
    ];
    foreach ($cases as [$gross, $expectedCommission]) {
        $eur = $math->calculateBreakdown(
            new CommissionCalculationInput(grossAmountMinor: $gross, currency: 'EUR'),
            rateBps: 1555,
        );
        expect($eur->minorUnitExponent)->toBe(2)
            ->and($eur->commissionAmountMinor)->toBe($expectedCommission)
            ->and($eur->netSupplierObligationMinor)->toBe($gross - $expectedCommission);
    }

    // 3-decimal KWD / BHD
    $kwd = $math->calculateBreakdown(
        new CommissionCalculationInput(
            grossAmountMinor: 100000,
            currency: 'KWD',
            supplierDiscountMinor: 10000,
            taxAmountMinor: 5000,
        ),
        rateBps: 1500,
    );
    expect($kwd->minorUnitExponent)->toBe(3)
        ->and($kwd->commissionBaseMinor)->toBe(85000)
        ->and($kwd->commissionAmountMinor)->toBe(12750)
        ->and($kwd->netSupplierObligationMinor)->toBe(72250);

    // Unknown currency fails closed (never defaults to EUR / 2).
    expect(fn () => $math->calculateBreakdown(
        new CommissionCalculationInput(grossAmountMinor: 10000, currency: 'XYZ'),
        rateBps: 1500,
    ))->toThrow(UnsupportedCurrencyException::class);
});

it('computes cumulative proportional partial-refund commission with exact zero residual (OC-F-03)', function () {
    $math = app(CommissionMathService::class);

    // Multi-step EUR: gross 10000, commission 1500, refunds 3333 + 3333 + 3334 = 10000
    $r1 = $math->calculatePartialRefundCommission(10000, 1500, 0, 0, 3333);
    $r2 = $math->calculatePartialRefundCommission(10000, 1500, $r1->cumulativeRefundPrincipalMinor, $r1->cumulativeCommissionReversalMinor, 3333);
    $r3 = $math->calculatePartialRefundCommission(10000, 1500, $r2->cumulativeRefundPrincipalMinor, $r2->cumulativeCommissionReversalMinor, 3334);

    expect($r1->commissionReversalMinor + $r2->commissionReversalMinor + $r3->commissionReversalMinor)->toBe(1500)
        ->and($r3->cumulativeRefundPrincipalMinor)->toBe(10000)
        ->and($r3->cumulativeCommissionReversalMinor)->toBe(1500)
        ->and($r3->remainingCommissionMinor)->toBe(0)
        ->and($r1->netSupplierDeductionMinor + $r2->netSupplierDeductionMinor + $r3->netSupplierDeductionMinor)->toBe(8500);

    // Multi-step 3-decimal KWD odd commission: gross 100000, commission 15555, refunds 33333 + 33333 + 33334
    $k1 = $math->calculatePartialRefundCommission(100000, 15555, 0, 0, 33333);
    $k2 = $math->calculatePartialRefundCommission(100000, 15555, $k1->cumulativeRefundPrincipalMinor, $k1->cumulativeCommissionReversalMinor, 33333);
    $k3 = $math->calculatePartialRefundCommission(100000, 15555, $k2->cumulativeRefundPrincipalMinor, $k2->cumulativeCommissionReversalMinor, 33334);

    expect($k3->cumulativeCommissionReversalMinor)->toBe(15555)
        ->and($k3->remainingCommissionMinor)->toBe(0);

    // Non-refundable partial / refundable on full branch.
    $np1 = $math->calculatePartialRefundCommission(
        10000,
        1500,
        0,
        0,
        4000,
        CommissionRule::REFUND_NON_REFUNDABLE_PARTIAL_ONLY,
    );
    $np2 = $math->calculatePartialRefundCommission(
        10000,
        1500,
        4000,
        0,
        6000,
        CommissionRule::REFUND_NON_REFUNDABLE_PARTIAL_ONLY,
    );
    expect($np1->commissionReversalMinor)->toBe(0)
        ->and($np2->commissionReversalMinor)->toBe(1500)
        ->and($np2->remainingCommissionMinor)->toBe(0);

    // Strictly non-refundable branch.
    $sn = $math->calculatePartialRefundCommission(
        10000,
        1500,
        0,
        0,
        10000,
        CommissionRule::REFUND_STRICTLY_NON_REFUNDABLE,
    );
    expect($sn->commissionReversalMinor)->toBe(0)
        ->and($sn->remainingCommissionMinor)->toBe(1500);
});

it('captures immutable idempotent BookingCommissionSnapshot, wires CreatePaymentIntentAction, and survives rule superseding', function () {
    $f = makeF3Fixtures(connectEnabled: true);
    $ruleService = app(CommissionRuleService::class);
    $snapshotService = app(BookingCommissionSnapshotService::class);
    $math = app(CommissionMathService::class);

    $ruleV1 = $ruleService->createRule($f['admin'], [
        'rule_code' => 'DEFAULT',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1500,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'Initial v1',
    ], activate: true);

    $booking1 = makeF3Booking($f['traveler'], $f['tour'], 20000, 'EUR');

    $gatewayMock = Mockery::mock(PaymentGateway::class);
    $gatewayMock->shouldReceive('createPaymentIntent')
        ->once()
        ->with(
            20000,
            'EUR',
            $booking1->idempotency_key,
            $f['partner']->stripe_account_id,
            3000,
            Mockery::type('array'),
        )
        ->andReturn('pi_f3_snap_1_secret_abc');

    $action = new CreatePaymentIntentAction(
        $gatewayMock,
        Mockery::mock(PaymentRecoveryGateway::class),
        app(ApplicationFeeCalculator::class),
        $snapshotService,
    );

    expect($action->execute($booking1))->toBe('pi_f3_snap_1_secret_abc');

    $snapshot1 = BookingCommissionSnapshot::where('booking_id', $booking1->id)->firstOrFail();
    expect($snapshot1->rate_bps)->toBe(1500)
        ->and($snapshot1->commission_amount_minor)->toBe(3000)
        ->and($snapshot1->net_supplier_obligation_minor)->toBe(17000)
        ->and($snapshot1->settlement_channel)->toBe(BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE)
        ->and($snapshot1->destination_account_id)->toBe($f['partner']->stripe_account_id);

    // Retry is strictly idempotent and returns the exact same snapshot.
    $retry = $snapshotService->captureForBooking($booking1, $f['partner']);
    expect($retry->id)->toBe($snapshot1->id);

    // Price drift against existing snapshot fails closed with 409.
    $booking1->total_price = 25000;
    expect(fn () => $snapshotService->captureForBooking($booking1, $f['partner']))
        ->toThrow(ConflictHttpException::class);

    // Snapshot is immutable at both Eloquent and PostgreSQL trigger layers (SQLSTATE 55000).
    $snapshot1->rate_bps = 500;
    expect($snapshot1->save())->toBeFalse()
        ->and($snapshot1->delete())->toBeFalse();

    try {
        DB::transaction(function () use ($snapshot1): void {
            DB::table('booking_commission_snapshots')->where('id', $snapshot1->id)->update(['rate_bps' => 500]);
        });
        $this->fail('Expected SQLSTATE 55000 on snapshot UPDATE.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0] ?? $e->getCode())->toBe('55000');
    }

    // Snapshot-based refund helper matches OC-F-03.
    $alloc = $math->calculatePartialRefundFromSnapshot($snapshot1->fresh(), 0, 0, 10000);
    expect($alloc->commissionReversalMinor)->toBe(1500)
        ->and($alloc->netSupplierDeductionMinor)->toBe(8500);

    // Supersede v1 -> v2 (2000 bps): booking1 snapshot stays 1500 bps, booking2 gets 2000 bps.
    $ruleService->supersedeRule($f['admin'], $ruleV1, 'Scheduled rate update');
    $ruleService->createRule($f['admin'], [
        'rule_code' => 'DEFAULT',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 2000,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'Updated v2',
    ], activate: true);

    $booking2 = makeF3Booking($f['traveler'], $f['tour'], 20000, 'EUR');
    $snapshot2 = $snapshotService->captureForBooking($booking2, $f['partner']);

    expect($snapshot1->fresh()->rate_bps)->toBe(1500)
        ->and($snapshot2->rate_bps)->toBe(2000)
        ->and($snapshot2->commission_amount_minor)->toBe(4000);
});

it('captures platform_held_untransferred snapshots for non-Connect partners and omits fee on 0 bps', function () {
    $f = makeF3Fixtures(connectEnabled: false);
    $ruleService = app(CommissionRuleService::class);
    $snapshotService = app(BookingCommissionSnapshotService::class);

    $ruleService->createRule($f['admin'], [
        'rule_code' => 'DEFAULT-ZERO',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 0,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'Promo zero fee',
    ], activate: true);

    $booking = makeF3Booking($f['traveler'], $f['tour'], 15000, 'EUR');
    $snapshot = $snapshotService->captureForBooking($booking, $f['partner']);

    expect($snapshot->settlement_channel)->toBe(BookingCommissionSnapshot::CHANNEL_PLATFORM_HELD_UNTRANSFERRED)
        ->and($snapshot->destination_account_id)->toBeNull()
        ->and($snapshot->commission_amount_minor)->toBe(0)
        ->and($snapshot->net_supplier_obligation_minor)->toBe(15000);
});

it('records governance audit logs for rule/tier lifecycle and vetoes transaction on audit failure', function () {
    $f = makeF3Fixtures();
    $ruleService = app(CommissionRuleService::class);

    $rule = $ruleService->createRule($f['admin'], [
        'rule_code' => 'AUDIT-RULE',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1500,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'Audit verification',
    ], activate: false);

    $ruleService->activateRule($f['admin'], $rule);
    $ruleService->supersedeRule($f['admin'], $rule->fresh(), 'Retired after test');

    expect(fn () => $ruleService->supersedeRule($f['admin'], $rule->fresh(), 'Already superseded'))
        ->toThrow(CommissionRuleImmutableException::class);

    $actions = GovernanceAuditLog::query()
        ->where('target_type', 'commission_rule')
        ->where('target_id', $rule->id)
        ->pluck('action')
        ->all();

    expect($actions)->toBe([
        FinanceAuditActions::COMMISSION_RULE_CREATED,
        FinanceAuditActions::COMMISSION_RULE_ACTIVATED,
        FinanceAuditActions::COMMISSION_RULE_SUPERSEDED,
    ]);

    foreach ($actions as $action) {
        expect(strlen($action))->toBeLessThanOrEqual(40);
    }

    // Fail-closed HTTP 503 audit veto rolls back mutation.
    $writer = app(FinanceAuditWriter::class);
    $countBefore = CommissionRule::count();

    expect(fn () => $writer->withAuditedMutation(
        fn () => CommissionRule::create([
            'rule_code' => 'ROLLED-BACK',
            'version' => 1,
            'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
            'rate_bps' => 1500,
            'commission_base_policy' => CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
            'partial_refund_policy' => CommissionRule::REFUND_PROPORTIONAL,
            'status' => CommissionRule::STATUS_DRAFT,
            'effective_from' => '2026-12-01T00:00:00Z',
            'reason' => 'Should roll back',
            'created_by_user_id' => $f['admin']->id,
        ]),
        fn () => throw new RuntimeException('Simulated audit failure'),
    ))->toThrow(ServiceUnavailableHttpException::class);

    expect(CommissionRule::count())->toBe($countBefore);
});

it('keeps Search and organic ranking strictly decoupled from commission data (SCOPE-08)', function () {
    $searchDir = app_path('Domains/Search');
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($searchDir));

    $forbidden = [
        'commission_rules',
        'CommissionRule',
        'rate_bps',
        'partner_performance_tiers',
        'PartnerPerformanceTier',
        'booking_commission_snapshots',
        'BookingCommissionSnapshot',
        'CommissionRuleResolver',
        'CommissionMathService',
    ];

    $checkedFiles = 0;
    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $checkedFiles++;
        $contents = (string) file_get_contents($file->getPathname());
        foreach ($forbidden as $term) {
            expect($contents)->not->toContain($term, "SCOPE-08 violation: [{$term}] found in {$file->getPathname()}");
        }
    }

    expect($checkedFiles)->toBeGreaterThan(0);
});
