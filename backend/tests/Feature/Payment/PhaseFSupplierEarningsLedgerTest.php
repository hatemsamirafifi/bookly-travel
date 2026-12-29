<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Exceptions\DuplicateSettlementBlockedException;
use App\Domains\Payment\Exceptions\LedgerIdempotencyConflictException;
use App\Domains\Payment\Exceptions\MissingCommissionSnapshotException;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Services\BookingCommissionSnapshotService;
use App\Domains\Payment\Services\CommissionRuleService;
use App\Domains\Payment\Services\LedgerService;
use App\Domains\Payment\Services\SupplierEarningsLedgerService;
use App\Domains\Payment\Services\SupplierEarningsProjectionService;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

if (! function_exists('makeF4Scenario')) {
    /**
     * @return array{admin: User, partner: Partner, tour: Tour, traveler: User}
     */
    function makeF4Scenario(?Partner $existingPartner = null, bool $connectEnabled = true): array
    {
        $admin = User::factory()->admin()->create();
        $partner = $existingPartner ?? makePartner();

        if ($existingPartner === null && $connectEnabled) {
            $partner->update([
                'stripe_account_id' => 'acct_f4_' . Str::lower(Str::random(10)),
                'stripe_charges_enabled' => true,
            ]);
        }

        $category = Category::firstOrCreate(['slug' => 'f4-tours'], ['name' => 'F4 Tours']);
        $tour = Tour::create([
            'partner_id' => $partner->id,
            'category_id' => $category->id,
            'slug' => 'f4-tour-' . Str::lower(Str::random(8)),
            'location' => 'Aswan, Egypt',
            'duration_minutes' => 180,
            'duration_label' => '3 hours',
            'group_size_min' => 1,
            'group_size_max' => 10,
            'price_amount' => 10000,
            'currency' => 'EUR',
            'status' => 'published',
        ]);

        $traveler = User::factory()->traveler()->create(['email_verified_at' => now()]);

        return [
            'admin' => $admin,
            'partner' => $partner->fresh(),
            'tour' => $tour,
            'traveler' => $traveler,
        ];
    }
}

if (! function_exists('makeF4BookingAndChargePayment')) {
    /**
     * @return array{booking: Booking, payment: Payment, charge_id: string, intent_id: string}
     */
    function makeF4BookingAndChargePayment(User $traveler, Tour $tour, int $totalPrice, string $currency): array
    {
        $booking = Booking::create([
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

        $intentId = 'pi_f4_' . Str::lower(Str::random(12));
        $chargeId = 'ch_f4_' . Str::lower(Str::random(12));

        $payment = Payment::create([
            'booking_id' => $booking->id,
            'stripe_payment_intent_id' => $intentId,
            'type' => 'charge',
            'amount' => $totalPrice,
            'currency' => $currency,
            'status' => 'succeeded',
            'metadata' => [
                'provider_account' => 'platform',
                'livemode' => false,
            ],
        ]);

        return [
            'booking' => $booking,
            'payment' => $payment,
            'charge_id' => $chargeId,
            'intent_id' => $intentId,
        ];
    }
}

it('posts gross, supplier discount, itemized tax, and commission entries from snapshot on verified charge', function () {
    $f = makeF4Scenario(connectEnabled: true);
    $ruleService = app(CommissionRuleService::class);
    $snapshotService = app(BookingCommissionSnapshotService::class);
    $ledger = app(LedgerService::class);
    $projection = app(SupplierEarningsProjectionService::class);

    $ruleService->createRule($f['admin'], [
        'rule_code' => 'DEFAULT',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1500,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'OC-F-01 default',
    ], activate: true);

    $bp = makeF4BookingAndChargePayment($f['traveler'], $f['tour'], 20000, 'EUR');

    // Gross 20000, supplier discount 2000, platform discount 1000, tax 3000 -> base 15000, commission 2250, net 12750
    $snapshot = $snapshotService->captureForBooking(
        $bp['booking'],
        $f['partner'],
        CarbonImmutable::parse('2026-12-15T10:00:00Z'),
        supplierDiscountMinor: 2000,
        platformDiscountMinor: 1000,
        taxAmountMinor: 3000,
    );

    $effect = $ledger->recordVerifiedCharge($bp['payment'], new ChargeFacts(
        id: $bp['charge_id'],
        account: 'platform',
        livemode: false,
        paymentIntentId: $bp['intent_id'],
        invoiceId: null,
        amount: 20000,
        currency: 'EUR',
    ));

    $entries = SupplierEarningLedgerEntry::query()
        ->where('booking_id', $bp['booking']->id)
        ->get()
        ->keyBy('entry_type');

    expect($entries)->toHaveCount(4)
        ->and($entries['booking_gross_earning']->direction)->toBe('credit')
        ->and($entries['booking_gross_earning']->amount_minor)->toBe(20000)
        ->and($entries['booking_gross_earning']->provider_effect_id)->toBe($effect->id)
        ->and($entries['booking_gross_earning']->commission_snapshot_id)->toBe($snapshot->id)
        ->and($entries['booking_gross_earning']->provenance)->toBe(SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT)
        ->and($entries['booking_gross_earning']->balance_bucket)->toBe(SupplierEarningLedgerEntry::BUCKET_PENDING_EARNINGS)
        ->and($entries['booking_supplier_discount']->direction)->toBe('debit')
        ->and($entries['booking_supplier_discount']->amount_minor)->toBe(2000)
        ->and($entries['booking_tax_withholding']->direction)->toBe('debit')
        ->and($entries['booking_tax_withholding']->amount_minor)->toBe(3000)
        ->and($entries['booking_commission']->direction)->toBe('debit')
        ->and($entries['booking_commission']->amount_minor)->toBe(2250);

    $breakdown = $projection->bookingBreakdown($bp['booking']->id);
    expect($breakdown)->not->toBeNull()
        ->and($breakdown['amounts']['gross_minor'])->toBe('20000')
        ->and($breakdown['amounts']['supplier_discount_minor'])->toBe('2000')
        ->and($breakdown['amounts']['platform_discount_minor'])->toBe('1000')
        ->and($breakdown['amounts']['tax_withheld_minor'])->toBe('3000')
        ->and($breakdown['amounts']['commission_minor'])->toBe('2250')
        ->and($breakdown['amounts']['net_supplier_earnings_minor'])->toBe('12750');
});

it('is strictly idempotent on replay and surfaces reconciliation exception on conflict', function () {
    $f = makeF4Scenario(connectEnabled: true);
    app(CommissionRuleService::class)->createRule($f['admin'], [
        'rule_code' => 'DEFAULT',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1500,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'OC-F-01 default',
    ], activate: true);

    $bp = makeF4BookingAndChargePayment($f['traveler'], $f['tour'], 10000, 'EUR');
    app(BookingCommissionSnapshotService::class)->captureForBooking($bp['booking'], $f['partner']);

    $facts = new ChargeFacts(
        id: $bp['charge_id'],
        account: 'platform',
        livemode: false,
        paymentIntentId: $bp['intent_id'],
        invoiceId: null,
        amount: 10000,
        currency: 'EUR',
    );

    $ledger = app(LedgerService::class);
    $earningsService = app(SupplierEarningsLedgerService::class);

    $effect = $ledger->recordVerifiedCharge($bp['payment'], $facts);
    $firstIds = SupplierEarningLedgerEntry::query()->where('booking_id', $bp['booking']->id)->orderBy('id')->pluck('id')->all();

    // Replay 3 times through both LedgerService and SupplierEarningsLedgerService.
    for ($i = 0; $i < 3; $i++) {
        $ledger->recordVerifiedCharge($bp['payment'], $facts);
        $earningsService->recordVerifiedChargeEffect($effect);
    }

    $afterIds = SupplierEarningLedgerEntry::query()->where('booking_id', $bp['booking']->id)->orderBy('id')->pluck('id')->all();
    expect($afterIds)->toBe($firstIds)->toHaveCount(2);

    // Tampered amount against existing idempotency_key raises 409 + logs reconciliation exception.
    $mismatchedEffect = clone $effect;
    $mismatchedEffect->amount = 9999;

    expect(fn () => $earningsService->recordVerifiedChargeEffect($mismatchedEffect))
        ->toThrow(LedgerIdempotencyConflictException::class);

    expect(FinancialReconciliationException::query()
        ->where('booking_id', $bp['booking']->id)
        ->where('exception_type', 'charge_amount_mismatch')
        ->where('severity', FinancialReconciliationException::SEVERITY_CRITICAL)
        ->exists())->toBeTrue();
});

it('enforces append-only immutability at Eloquent and PostgreSQL trigger layers (55000)', function () {
    $f = makeF4Scenario(connectEnabled: true);
    app(CommissionRuleService::class)->createRule($f['admin'], [
        'rule_code' => 'DEFAULT',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1500,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'OC-F-01 default',
    ], activate: true);

    $bp = makeF4BookingAndChargePayment($f['traveler'], $f['tour'], 10000, 'EUR');
    app(BookingCommissionSnapshotService::class)->captureForBooking($bp['booking'], $f['partner']);

    app(LedgerService::class)->recordVerifiedCharge($bp['payment'], new ChargeFacts(
        id: $bp['charge_id'],
        account: 'platform',
        livemode: false,
        paymentIntentId: $bp['intent_id'],
        invoiceId: null,
        amount: 10000,
        currency: 'EUR',
    ));

    $entry = SupplierEarningLedgerEntry::query()->where('booking_id', $bp['booking']->id)->firstOrFail();

    $entry->amount_minor = 1;
    expect($entry->save())->toBeFalse()
        ->and($entry->delete())->toBeFalse();

    try {
        DB::transaction(fn () => DB::table('supplier_earning_ledger_entries')->where('id', $entry->id)->update(['amount_minor' => 1]));
        $this->fail('Expected SQLSTATE 55000 on UPDATE.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0] ?? $e->getCode())->toBe('55000');
    }

    try {
        DB::transaction(fn () => DB::table('supplier_earning_ledger_entries')->where('id', $entry->id)->delete());
        $this->fail('Expected SQLSTATE 55000 on DELETE.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0] ?? $e->getCode())->toBe('55000');
    }
});

it('reconciles multi-step partial refunds summing to full refund with exact zero residual across 0/2/3-decimal currencies (OC-F-03)', function () {
    $f = makeF4Scenario(connectEnabled: true);
    $ruleService = app(CommissionRuleService::class);
    $snapshotService = app(BookingCommissionSnapshotService::class);
    $ledger = app(LedgerService::class);
    $projection = app(SupplierEarningsProjectionService::class);

    $ruleService->createRule($f['admin'], [
        'rule_code' => 'DEFAULT',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1555,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'Odd bps zero-residual test',
    ], activate: true);

    $cases = [
        ['currency' => 'EUR', 'gross' => 10000, 'expected_commission' => 1555, 'partials' => [3333, 3333, 3334]],
        ['currency' => 'JPY', 'gross' => 10000, 'expected_commission' => 1555, 'partials' => [3333, 3333, 3334]],
        ['currency' => 'KWD', 'gross' => 100000, 'expected_commission' => 15550, 'partials' => [33333, 33333, 33334]],
    ];

    foreach ($cases as $case) {
        $bp = makeF4BookingAndChargePayment($f['traveler'], $f['tour'], $case['gross'], $case['currency']);
        $snapshot = $snapshotService->captureForBooking($bp['booking'], $f['partner']);
        expect($snapshot->commission_amount_minor)->toBe($case['expected_commission']);

        $ledger->recordVerifiedCharge($bp['payment'], new ChargeFacts(
            id: $bp['charge_id'],
            account: 'platform',
            livemode: false,
            paymentIntentId: $bp['intent_id'],
            invoiceId: null,
            amount: $case['gross'],
            currency: $case['currency'],
        ));

        foreach ($case['partials'] as $partAmount) {
            $refundId = 're_f4_' . Str::lower(Str::random(12));
            $refundFacts = new RefundFacts(
                id: $refundId,
                account: 'platform',
                livemode: false,
                chargeId: $bp['charge_id'],
                paymentIntentId: $bp['intent_id'],
                amount: $partAmount,
                currency: $case['currency'],
                status: 'succeeded',
            );

            $ledger->recordVerifiedRefund($bp['payment'], $refundFacts);
            // Replay same refund effect 3 times — zero duplicate rows, zero drift.
            for ($r = 0; $r < 3; $r++) {
                $ledger->recordVerifiedRefund($bp['payment'], $refundFacts);
            }
        }

        $breakdown = $projection->bookingBreakdown($bp['booking']->id);
        expect($breakdown['amounts']['refund_principal_minor'])->toBe((string) $case['gross'])
            ->and($breakdown['amounts']['refund_commission_reversal_minor'])->toBe((string) $case['expected_commission'])
            ->and($breakdown['amounts']['net_supplier_earnings_minor'])->toBe('0');

        expect(SupplierEarningLedgerEntry::query()
            ->where('booking_id', $bp['booking']->id)
            ->where('entry_type', 'refund_principal')
            ->count())->toBe(3);
    }
});

it('segregates multi-currency balances and separates stripe_destination_charge from platform_held_untransferred', function () {
    $ruleService = app(CommissionRuleService::class);
    $snapshotService = app(BookingCommissionSnapshotService::class);
    $ledger = app(LedgerService::class);
    $earningsService = app(SupplierEarningsLedgerService::class);
    $projection = app(SupplierEarningsProjectionService::class);

    $connect = makeF4Scenario(connectEnabled: true);
    $ruleService->createRule($connect['admin'], [
        'rule_code' => 'DEFAULT',
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1500,
        'effective_from' => '2026-12-01T00:00:00Z',
        'reason' => 'OC-F-01 default',
    ], activate: true);

    // Same partner: EUR (exp 2) and KWD (exp 3) via destination charge
    $eurBp = makeF4BookingAndChargePayment($connect['traveler'], $connect['tour'], 20000, 'EUR');
    $eurSnapshot = $snapshotService->captureForBooking($eurBp['booking'], $connect['partner']);
    $ledger->recordVerifiedCharge($eurBp['payment'], new ChargeFacts(
        id: $eurBp['charge_id'],
        account: 'platform',
        livemode: false,
        paymentIntentId: $eurBp['intent_id'],
        invoiceId: null,
        amount: 20000,
        currency: 'EUR',
    ));

    $kwdBp = makeF4BookingAndChargePayment($connect['traveler'], $connect['tour'], 100000, 'KWD');
    $snapshotService->captureForBooking($kwdBp['booking'], $connect['partner']);
    $ledger->recordVerifiedCharge($kwdBp['payment'], new ChargeFacts(
        id: $kwdBp['charge_id'],
        account: 'platform',
        livemode: false,
        paymentIntentId: $kwdBp['intent_id'],
        invoiceId: null,
        amount: 100000,
        currency: 'KWD',
    ));

    $balances = $projection->partnerBalances($connect['partner']->id);
    expect($balances['data']['coverage'])->toBe('complete')
        ->and($balances['data']['currencies'])->toHaveCount(2)
        ->and($balances['meta']['transfer_is_not_payout_notice'])->toBeTrue();

    $byCurrency = collect($balances['data']['currencies'])->keyBy('currency');
    expect($byCurrency['EUR']['minor_unit_exponent'])->toBe(2)
        ->and($byCurrency['EUR']['balances']['pending_earnings_minor'])->toBe('17000')
        ->and($byCurrency['EUR']['balances']['platform_obligation_minor'])->toBe('0')
        ->and($byCurrency['EUR']['balances']['settled_bank_payout_minor'])->toBe('0')
        ->and($byCurrency['EUR']['provenance_breakdown']['verified_provider_effect_minor'])->toBe('17000')
        ->and($byCurrency['KWD']['minor_unit_exponent'])->toBe(3)
        ->and($byCurrency['KWD']['balances']['pending_earnings_minor'])->toBe('85000')
        ->and($byCurrency['KWD']['balances']['platform_obligation_minor'])->toBe('0');

    // Anti-double-disbursement guard blocks manual payout for stripe_destination_charge.
    expect(fn () => $earningsService->assertPlatformDisbursementAllowed($eurSnapshot))
        ->toThrow(DuplicateSettlementBlockedException::class);

    // Non-Connect partner routes to platform_obligation_minor and permits future gated disbursement check.
    $platform = makeF4Scenario(connectEnabled: false);
    $jpyBp = makeF4BookingAndChargePayment($platform['traveler'], $platform['tour'], 10000, 'JPY');
    $jpySnapshot = $snapshotService->captureForBooking($jpyBp['booking'], $platform['partner']);
    $ledger->recordVerifiedCharge($jpyBp['payment'], new ChargeFacts(
        id: $jpyBp['charge_id'],
        account: 'platform',
        livemode: false,
        paymentIntentId: $jpyBp['intent_id'],
        invoiceId: null,
        amount: 10000,
        currency: 'JPY',
    ));

    $earningsService->assertPlatformDisbursementAllowed($jpySnapshot);

    $platformBalances = $projection->partnerBalances($platform['partner']->id);
    expect($platformBalances['data']['currencies'][0]['currency'])->toBe('JPY')
        ->and($platformBalances['data']['currencies'][0]['minor_unit_exponent'])->toBe(0)
        ->and($platformBalances['data']['currencies'][0]['balances']['platform_obligation_minor'])->toBe('8500')
        ->and($platformBalances['data']['currencies'][0]['balances']['pending_earnings_minor'])->toBe('0');
});

it('preserves prospective cutover boundary for pre-Phase-F bookings without snapshots (OC-F-07)', function () {
    $f = makeF4Scenario(connectEnabled: true);
    $ledger = app(LedgerService::class);
    $earningsService = app(SupplierEarningsLedgerService::class);
    $projection = app(SupplierEarningsProjectionService::class);

    $bp = makeF4BookingAndChargePayment($f['traveler'], $f['tour'], 12000, 'EUR');

    // No BookingCommissionSnapshot exists -> LedgerService succeeds silently without writing Phase F entries.
    $chargeEffect = $ledger->recordVerifiedCharge($bp['payment'], new ChargeFacts(
        id: $bp['charge_id'],
        account: 'platform',
        livemode: false,
        paymentIntentId: $bp['intent_id'],
        invoiceId: null,
        amount: 12000,
        currency: 'EUR',
    ));

    $refundEffect = $ledger->recordVerifiedRefund($bp['payment'], new RefundFacts(
        id: 're_pre_' . Str::lower(Str::random(10)),
        account: 'platform',
        livemode: false,
        chargeId: $bp['charge_id'],
        paymentIntentId: $bp['intent_id'],
        amount: 12000,
        currency: 'EUR',
        status: 'succeeded',
    ));

    expect(BookingCommissionSnapshot::where('booking_id', $bp['booking']->id)->exists())->toBeFalse()
        ->and(SupplierEarningLedgerEntry::where('booking_id', $bp['booking']->id)->count())->toBe(0)
        ->and($projection->bookingBreakdown($bp['booking']->id))->toBeNull();

    // Direct calls fail closed with MissingCommissionSnapshotException (409 PRE_PHASE_F_SNAPSHOT_UNAVAILABLE).
    expect(fn () => $earningsService->recordVerifiedChargeEffect($chargeEffect))
        ->toThrow(MissingCommissionSnapshotException::class);
    expect(fn () => $earningsService->recordVerifiedRefundEffect($refundEffect))
        ->toThrow(MissingCommissionSnapshotException::class);
});
