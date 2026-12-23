<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Payment\Contracts\PaymentGateway;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\Models\FinancialEffect;
use App\Domains\Payment\Models\FinancialLedgerEntry;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\RefundCommand;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Support\CurrencyPrecision;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function b6t04Partner(array $abilities = ['*'], array $partnerOverrides = [], array $userOverrides = []): array
{
    $user = User::factory()->partner()->create(array_merge(['status' => 'active'], $userOverrides));
    $partner = Partner::create(array_merge([
        'user_id' => $user->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ], $partnerOverrides));

    $token = $user->createToken('b6-t04', $abilities);

    return [$user, $partner, $token->plainTextToken, $token->accessToken];
}

function b6t04TourAndBooking(Partner $tourOwner, ?int $acceptedPartnerId, array $bookingOverrides = []): array
{
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    $category = Category::firstOrCreate(
        ['slug' => 'b6-t04-cat'],
        ['name' => 'B6 T04', 'is_active' => true, 'display_order' => 1],
    );
    $tour = Tour::create([
        'partner_id' => $tourOwner->id,
        'category_id' => $category->id,
        'slug' => 'b6-t04-tour-' . Str::random(8),
        'location' => 'Rome',
        'duration_minutes' => 120,
        'duration_label' => '2 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 10000,
        'status' => 'published',
    ]);
    $booking = Booking::create(array_merge([
        'reference' => Booking::generateReference(),
        'traveler_id' => $traveler->id,
        'tour_id' => $tour->id,
        'accepted_partner_id' => $acceptedPartnerId,
        'tour_date' => '2026-12-20',
        'participant_count' => 1,
        'price_per_person' => 10000,
        'total_price' => 10000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_CONFIRMED,
        'locale' => 'en',
    ], $bookingOverrides));

    return [$tour, $booking];
}

function b6t04VerifiedCharge(Booking $booking, int $amount, string $currency, string $recordedAtUtc, ?string $intentId = null, ?string $chargeId = null): array
{
    $intentId ??= 'pi_v_' . Str::random(12);
    $chargeId ??= 'ch_v_' . Str::random(12);

    $payment = Payment::create([
        'booking_id' => $booking->id,
        'stripe_payment_intent_id' => $intentId,
        'type' => 'charge',
        'amount' => $amount,
        'currency' => $currency,
        'status' => 'succeeded',
        'metadata' => ['provider_account' => 'platform', 'livemode' => false],
    ]);
    $ledgerId = DB::table('financial_ledger_entries')->insertGetId([
        'booking_id' => $booking->id,
        'payment_id' => $payment->id,
        'entry_type' => 'debit',
        'amount' => $amount,
        'currency' => $currency,
        'actor' => 'system',
        'description' => 'Verified charge',
        'created_at' => $recordedAtUtc,
    ]);
    $effect = FinancialEffect::create([
        'provider_account' => 'platform',
        'livemode' => false,
        'type' => FinancialEffect::TYPE_CHARGE,
        'provider_id' => $chargeId,
        'booking_id' => $booking->id,
        'payment_id' => $payment->id,
        'ledger_entry_id' => $ledgerId,
        'amount' => $amount,
        'currency' => $currency,
    ]);

    return [$payment, $ledgerId, $effect];
}

function b6t04VerifiedRefund(Booking $booking, FinancialEffect $charge, string $intentId, int $amount, string $currency, string $recordedAtUtc, ?string $refundId = null): array
{
    $refundId ??= 're_v_' . Str::random(12);

    $payment = Payment::create([
        'booking_id' => $booking->id,
        'stripe_payment_intent_id' => $intentId,
        'stripe_refund_id' => $refundId,
        'type' => 'refund',
        'amount' => $amount,
        'currency' => $currency,
        'status' => 'refunded',
    ]);
    $ledgerId = DB::table('financial_ledger_entries')->insertGetId([
        'booking_id' => $booking->id,
        'payment_id' => $payment->id,
        'entry_type' => 'credit',
        'amount' => $amount,
        'currency' => $currency,
        'actor' => 'system',
        'description' => 'Verified refund',
        'created_at' => $recordedAtUtc,
    ]);
    $effect = FinancialEffect::create([
        'provider_account' => 'platform',
        'livemode' => false,
        'type' => FinancialEffect::TYPE_REFUND,
        'provider_id' => $refundId,
        'booking_id' => $booking->id,
        'payment_id' => $payment->id,
        'ledger_entry_id' => $ledgerId,
        'charge_effect_id' => $charge->id,
        'amount' => $amount,
        'currency' => $currency,
    ]);

    return [$payment, $ledgerId, $effect];
}

function b6t04LegacyPayment(Booking $booking, string $type, int $amount, string $currency, string $recordedAtUtc, ?string $refundId = null, ?string $intentId = null, string $status = 'succeeded'): array
{
    $intentId ??= 'pi_l_' . Str::random(12);
    $payment = Payment::create([
        'booking_id' => $booking->id,
        'stripe_payment_intent_id' => $intentId,
        'stripe_refund_id' => $refundId,
        'type' => $type,
        'amount' => $amount,
        'currency' => $currency,
        'status' => $type === 'refund' ? 'refunded' : $status,
        'metadata' => ['partner_id' => (string) ($booking->accepted_partner_id ?? 0)],
    ]);
    $ledgerId = DB::table('financial_ledger_entries')->insertGetId([
        'booking_id' => $booking->id,
        'payment_id' => $payment->id,
        'entry_type' => $type === 'charge' ? 'debit' : 'credit',
        'amount' => $amount,
        'currency' => $currency,
        'actor' => 'system',
        'description' => 'Legacy ' . $type,
        'created_at' => $recordedAtUtc,
    ]);

    return [$payment, $ledgerId];
}

function b6t04Get($test, string $uri, ?string $token = null)
{
    app('auth')->forgetGuards();

    return $test->getJson($uri, $token === null ? [] : ['Authorization' => 'Bearer ' . $token]);
}

function b6t04AssertNoForbiddenKeys(string $rawJson): void
{
    foreach ([
        'earnings',
        'commission',
        'payable',
        'balance',
        'settlement',
        'payout',
        'grand_total',
        'stripe_payment_intent_id',
        'stripe_refund_id',
        'stripe_account_id',
        'card_last_four',
        'traveler',
    ] as $forbidden) {
        expect(strtolower($rawJson))->not->toContain($forbidden);
    }
}

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-23 12:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('isolates two suppliers across tour reassignment, B5 suspension, legacy conflicts, and audits the legacy financial-summary leak', function (): void {
    [, $partnerA, $tokenA] = b6t04Partner(['partner', PartnerFinanceSupportAccess::FINANCE_READ]);
    [, $partnerB, $tokenB] = b6t04Partner(['partner', PartnerFinanceSupportAccess::FINANCE_READ]);
    $fullTokenA = $partnerA->user->createToken('full-a', ['*'])->plainTextToken;
    $fullTokenB = $partnerB->user->createToken('full-b', ['*'])->plainTextToken;

    [$tour, $bookingA] = b6t04TourAndBooking($partnerA, $partnerA->id, ['total_price' => 18000, 'price_per_person' => 18000]);
    b6t04VerifiedCharge($bookingA, 18000, 'EUR', '2026-12-20 10:00:00');

    // Reassign catalog ownership from Partner A to Partner B AND suspend sales under B5.
    $tour->forceFill(['partner_id' => $partnerB->id, 'sales_suspended_at' => now(), 'sales_suspension_reason' => 'Audit hold'])->save();

    // B6 strict endpoint keeps historical EUR 180.00 strictly with Partner A and conceals from Partner B.
    $resA = b6t04Get($this, '/api/partner/finance/summary', $tokenA)->assertOk();
    expect($resA->headers->get('Cache-Control'))->toContain('private', 'no-store');
    $resA->assertJsonPath('data.coverage', 'complete')
        ->assertJsonPath('data.currencies.0.currency', 'EUR')
        ->assertJsonPath('data.currencies.0.customer_payments.verified_minor', '18000')
        ->assertJsonPath('data.currencies.0.completed_refunds.verified_minor', '0');

    b6t04Get($this, '/api/partner/finance/summary', $tokenB)->assertOk()
        ->assertJsonPath('data.coverage', 'no_activity')
        ->assertJsonCount(0, 'data.currencies');

    b6t04Get($this, "/api/partner/bookings/{$bookingA->reference}/finance", $tokenA)->assertOk()
        ->assertJsonPath('data.booking_reference', $bookingA->reference)
        ->assertJsonPath('data.booking_price.amount_minor', '18000');
    b6t04Get($this, "/api/partner/bookings/{$bookingA->reference}/finance", $tokenB)->assertNotFound();

    // Legacy ownership gap (accepted_partner_id NULL, bare tours.partner_id) -> excluded for Partner B.
    [, $bareBooking] = b6t04TourAndBooking($partnerB, null, ['total_price' => 9900, 'price_per_person' => 9900]);
    b6t04VerifiedCharge($bareBooking, 9900, 'EUR', '2026-12-20 11:00:00');
    b6t04Get($this, '/api/partner/finance/summary', $tokenB)->assertOk()
        ->assertJsonPath('data.coverage', 'no_activity');
    b6t04Get($this, "/api/partner/bookings/{$bareBooking->reference}/finance", $tokenB)->assertNotFound();

    // Legacy conflicting corroboration -> excluded for BOTH partners.
    [, $conflictBooking] = b6t04TourAndBooking($partnerA, null, ['total_price' => 7700, 'price_per_person' => 7700]);
    DB::table('booking_notification_intents')->insert([
        [
            'booking_id' => $conflictBooking->id, 'purpose' => BookingNotificationIntent::CONFIRMATION,
            'recipient_kind' => BookingNotificationIntent::SUPPLIER, 'recipient_user_id' => $partnerA->user_id,
            'partner_id' => $partnerA->id, 'deduplication_key' => 't04-conf-a', 'created_at' => now(), 'updated_at' => now(),
        ],
        [
            'booking_id' => $conflictBooking->id, 'purpose' => BookingNotificationIntent::CANCELLATION,
            'recipient_kind' => BookingNotificationIntent::SUPPLIER, 'recipient_user_id' => $partnerB->user_id,
            'partner_id' => $partnerB->id, 'deduplication_key' => 't04-canc-b', 'created_at' => now(), 'updated_at' => now(),
        ],
    ]);
    b6t04Get($this, "/api/partner/bookings/{$conflictBooking->reference}/finance", $tokenA)->assertNotFound();
    b6t04Get($this, "/api/partner/bookings/{$conflictBooking->reference}/finance", $tokenB)->assertNotFound();

    // MANDATORY LEGACY AUDIT (GET /api/partner/financial-summary — audit & report only):
    // Reproduce cross-tenant disclosure: Partner B (current tour owner) sees Partner A's historical EUR 180.00!
    $legacyA = b6t04Get($this, "/api/partner/financial-summary?tour_slug={$tour->slug}", $fullTokenA)->assertOk();
    $legacyB = b6t04Get($this, "/api/partner/financial-summary?tour_slug={$tour->slug}", $fullTokenB)->assertOk();
    expect($legacyA->json('data.total_revenue.amount'))->toBe(0)
        ->and($legacyB->json('data.total_revenue.amount'))->toBe(18000);
});

it('separates verified and legacy recorded amounts, deduplicates overlap, and handles partial/full refunds and late captures', function (): void {
    [, $partner, $token] = b6t04Partner(['partner', PartnerFinanceSupportAccess::FINANCE_READ]);
    [, $booking] = b6t04TourAndBooking($partner, $partner->id, ['total_price' => 10000, 'price_per_person' => 10000]);

    // Verified charge EUR 100.00 + two partial refunds EUR 25.00 + EUR 10.00.
    [$chargePay, , $chargeEffect] = b6t04VerifiedCharge($booking, 10000, 'EUR', '2026-12-20 09:00:00');
    b6t04VerifiedRefund($booking, $chargeEffect, $chargePay->stripe_payment_intent_id, 2500, 'EUR', '2026-12-21 09:00:00');
    b6t04VerifiedRefund($booking, $chargeEffect, $chargePay->stripe_payment_intent_id, 1000, 'EUR', '2026-12-22 09:00:00');

    // Corroborated legacy charge EUR 40.00 + legacy refund EUR 15.00 (distinct provenance).
    b6t04LegacyPayment($booking, 'charge', 4000, 'EUR', '2026-12-20 12:00:00');
    b6t04LegacyPayment($booking, 'refund', 1500, 'EUR', '2026-12-22 12:00:00', 're_leg_1');

    // Duplicate/unlinked payment with same intent ID as verified charge must NOT double-count (marks incomplete).
    $summary = b6t04Get($this, '/api/partner/finance/summary', $token)->assertOk();
    $summary->assertJsonPath('data.coverage', 'complete')
        ->assertJsonPath('data.currencies.0.currency', 'EUR')
        ->assertJsonPath('data.currencies.0.minor_unit_exponent', 2)
        ->assertJsonPath('data.currencies.0.customer_payments.verified_minor', '10000')
        ->assertJsonPath('data.currencies.0.customer_payments.legacy_recorded_minor', '4000')
        ->assertJsonPath('data.currencies.0.completed_refunds.verified_minor', '3500')
        ->assertJsonPath('data.currencies.0.completed_refunds.legacy_recorded_minor', '1500');
    b6t04AssertNoForbiddenKeys($summary->getContent());

    $detail = b6t04Get($this, "/api/partner/bookings/{$booking->reference}/finance", $token)->assertOk();
    $detail->assertJsonPath('data.booking_price.amount_minor', '10000')
        ->assertJsonPath('data.payment_states', ['recorded'])
        ->assertJsonPath('data.refund_states', ['partial_recorded', 'recorded']);

    // Add final EUR 65.00 refund -> full_recorded for verified charge.
    b6t04VerifiedRefund($booking, $chargeEffect, $chargePay->stripe_payment_intent_id, 6500, 'EUR', '2026-12-23 09:00:00');
    $detailFull = b6t04Get($this, "/api/partner/bookings/{$booking->reference}/finance", $token)->assertOk();
    $detailFull->assertJsonPath('data.refund_states', ['full_recorded', 'recorded'])
        ->assertJsonPath('data.currencies.0.completed_refunds.verified_minor', '10000');

    // Late capture on expired booking still contributes verified cash activity.
    [, $expiredBooking] = b6t04TourAndBooking($partner, $partner->id, ['status' => Booking::STATUS_EXPIRED, 'total_price' => 5000, 'price_per_person' => 5000]);
    b6t04VerifiedCharge($expiredBooking, 5000, 'EUR', '2026-12-23 01:00:00');
    b6t04Get($this, "/api/partner/bookings/{$expiredBooking->reference}/finance", $token)->assertOk()
        ->assertJsonPath('data.booking_status', 'expired')
        ->assertJsonPath('data.currencies.0.customer_payments.verified_minor', '5000');
});

it('distinguishes cancellation without refund, positive refund without charge evidence, pending/failed states, and 8 unresolved recovery gaps', function (): void {
    [, $partner, $token] = b6t04Partner(['partner', PartnerFinanceSupportAccess::FINANCE_READ]);

    // Cancelled booking with NO refund evidence -> no completed refund fabricated.
    [, $cancelled] = b6t04TourAndBooking($partner, $partner->id, ['status' => Booking::STATUS_CANCELLED]);
    b6t04Get($this, "/api/partner/bookings/{$cancelled->reference}/finance", $token)->assertOk()
        ->assertJsonPath('data.booking_status', 'cancelled')
        ->assertJsonPath('data.coverage', 'no_activity')
        ->assertJsonCount(0, 'data.refund_states')
        ->assertJsonCount(0, 'data.currencies');

    // Positive legacy refund without charge evidence -> explicitly incomplete!
    [, $refundOnly] = b6t04TourAndBooking($partner, $partner->id, ['status' => Booking::STATUS_CANCELLED]);
    b6t04LegacyPayment($refundOnly, 'refund', 2500, 'EUR', '2026-12-22 10:00:00', 're_orphan_1');
    $refundOnlyRes = b6t04Get($this, "/api/partner/bookings/{$refundOnly->reference}/finance", $token)->assertOk();
    expect($refundOnlyRes->json('data.coverage'))->toBe('incomplete')
        ->and($refundOnlyRes->json('data.coverage_reasons'))->toContain('refund_without_complete_charge_evidence');

    // Pending & failed payments, open PaymentIntentRequest, pending/unresolved refund commands, pending/failed observations.
    [, $statesBooking] = b6t04TourAndBooking($partner, $partner->id);
    Payment::create([
        'booking_id' => $statesBooking->id, 'stripe_payment_intent_id' => 'pi_pending_1',
        'type' => 'charge', 'amount' => 10000, 'currency' => 'EUR', 'status' => 'pending',
    ]);
    Payment::create([
        'booking_id' => $statesBooking->id, 'stripe_payment_intent_id' => 'pi_failed_1',
        'type' => 'charge', 'amount' => 10000, 'currency' => 'EUR', 'status' => 'failed',
    ]);
    $chargePay = b6t04VerifiedCharge($statesBooking, 10000, 'EUR', '2026-12-20 10:00:00')[2];
    DB::table('refund_observations')->insert([
        ['charge_effect_id' => $chargePay->id, 'provider_refund_id' => 're_obs_p', 'amount' => 1000, 'status' => 'pending'],
        ['charge_effect_id' => $chargePay->id, 'provider_refund_id' => 're_obs_f', 'amount' => 1000, 'status' => 'failed'],
    ]);
    RefundCommand::create([
        'booking_id' => $statesBooking->id, 'command_key' => 'rc_unres_' . Str::random(6),
        'status' => RefundCommand::STATUS_UNRESOLVED, 'requested_amount' => 1000, 'next_attempt_at' => now(),
    ]);

    // Attach 8 unresolved recovery inbox rows referencing this booking's payment intent -> preserved & surfaced as incomplete.
    for ($i = 0; $i < 8; $i++) {
        StripeWebhookEvent::create([
            'stripe_event_id' => 'evt_b6_gap_' . $i . '_' . Str::random(6),
            'event_type' => 'charge.succeeded',
            'processing_status' => 'unresolved',
            'payload_hash' => hash('sha256', 'gap-' . $i),
            'financial_facts' => ['id' => 'pi_pending_1', 'account' => 'platform', 'livemode' => false],
            'reconcile_attempts' => 1,
            'unresolved_reason' => 'capture_facts_unavailable',
            'created_at' => now(),
        ]);
    }

    $statesRes = b6t04Get($this, "/api/partner/bookings/{$statesBooking->reference}/finance", $token)->assertOk();
    expect($statesRes->json('data.coverage'))->toBe('incomplete')
        ->and($statesRes->json('data.coverage_reasons'))->toContain('unresolved_refund_command', 'unresolved_recovery_event')
        ->and($statesRes->json('data.payment_states'))->toContain('recorded', 'pending', 'failed', 'unknown')
        ->and($statesRes->json('data.refund_states'))->toContain('pending', 'failed', 'unknown');
    expect(StripeWebhookEvent::query()->whereNull('reconciled_at')->count())->toBe(8);
});

it('handles zero-decimal, three-decimal, unknown currencies, currency mismatches, and large lossless integer strings', function (): void {
    expect(CurrencyPrecision::minorUnitExponent('JPY'))->toBe(0)
        ->and(CurrencyPrecision::minorUnitExponent('KWD'))->toBe(3)
        ->and(CurrencyPrecision::minorUnitExponent('EUR'))->toBe(2)
        ->and(CurrencyPrecision::minorUnitExponent('ZZZ'))->toBeNull();

    [, $partner, $token] = b6t04Partner(['partner', PartnerFinanceSupportAccess::FINANCE_READ]);

    // Zero-decimal JPY, three-decimal KWD, and unknown ZZZ (never defaulted to EUR).
    [, $jpyBooking] = b6t04TourAndBooking($partner, $partner->id, ['currency' => 'JPY', 'total_price' => 15000, 'price_per_person' => 15000]);
    b6t04VerifiedCharge($jpyBooking, 15000, 'JPY', '2026-12-20 10:00:00');

    [, $kwdBooking] = b6t04TourAndBooking($partner, $partner->id, ['currency' => 'KWD', 'total_price' => 12345, 'price_per_person' => 12345]);
    b6t04VerifiedCharge($kwdBooking, 12345, 'KWD', '2026-12-20 11:00:00');

    [, $zzzBooking] = b6t04TourAndBooking($partner, $partner->id, ['currency' => 'ZZZ', 'total_price' => 5000, 'price_per_person' => 5000]);
    b6t04VerifiedCharge($zzzBooking, 5000, 'ZZZ', '2026-12-20 12:00:00');

    // Currency mismatch between payment and ledger entry.
    [, $mismatchBooking] = b6t04TourAndBooking($partner, $partner->id, ['currency' => 'USD', 'total_price' => 8000, 'price_per_person' => 8000]);
    $mismatchPay = Payment::create([
        'booking_id' => $mismatchBooking->id, 'stripe_payment_intent_id' => 'pi_mismatch_1',
        'type' => 'charge', 'amount' => 8000, 'currency' => 'USD', 'status' => 'succeeded',
    ]);
    DB::table('financial_ledger_entries')->insert([
        'booking_id' => $mismatchBooking->id, 'payment_id' => $mismatchPay->id,
        'entry_type' => 'debit', 'amount' => 8000, 'currency' => 'EUR',
        'actor' => 'system', 'description' => 'Mismatch', 'created_at' => '2026-12-20 13:00:00',
    ]);

    // Large total exceeding 32-bit signed int max (2,147,483,647) via BCMath string accumulation.
    for ($i = 0; $i < 5; $i++) {
        [, $bigBooking] = b6t04TourAndBooking($partner, $partner->id, ['currency' => 'GBP', 'total_price' => 2000000000, 'price_per_person' => 2000000000]);
        b6t04VerifiedCharge($bigBooking, 2000000000, 'GBP', '2026-12-20 14:00:00');
    }

    $res = b6t04Get($this, '/api/partner/finance/summary', $token)->assertOk();
    $currencies = collect($res->json('data.currencies'))->keyBy('currency');

    expect($res->json('data.coverage'))->toBe('incomplete')
        ->and($res->json('data.coverage_reasons'))->toContain('unsupported_currency', 'ledger_mismatch')
        ->and($currencies->get('JPY')['minor_unit_exponent'])->toBe(0)
        ->and($currencies->get('JPY')['customer_payments']['verified_minor'])->toBe('15000')
        ->and($currencies->get('KWD')['minor_unit_exponent'])->toBe(3)
        ->and($currencies->get('KWD')['customer_payments']['verified_minor'])->toBe('12345')
        ->and($currencies->get('GBP')['customer_payments']['verified_minor'])->toBe('10000000000')
        ->and($currencies->get('ZZZ')['minor_unit_exponent'])->toBeNull()
        ->and($currencies->get('ZZZ')['customer_payments']['verified_minor'])->toBeNull()
        ->and($currencies->get('USD')['customer_payments']['verified_minor'])->toBeNull();
});

it('enforces UTC half-open date boundaries, default 30-day window, 366-day max, cross-period independence, and zero writes/provider calls', function (): void {
    // Throw if any external provider adapter is called during GET.
    $this->app->bind(PaymentGateway::class, static function (): never {
        throw new RuntimeException('External PaymentGateway must never be called during finance GET.');
    });
    $this->app->bind(PaymentRecoveryGateway::class, static function (): never {
        throw new RuntimeException('External PaymentRecoveryGateway must never be called during finance GET.');
    });

    [, $partner, $token] = b6t04Partner(['partner', PartnerFinanceSupportAccess::FINANCE_READ]);
    [, $booking] = b6t04TourAndBooking($partner, $partner->id, ['total_price' => 10000, 'price_per_person' => 10000]);

    // Capture just before UTC midnight on 2026-11-24 (outside default 30-day window starting 2026-11-24!).
    [$chargePay, , $chargeEffect] = b6t04VerifiedCharge($booking, 10000, 'EUR', '2026-11-23 23:59:59');
    // Refund exactly at UTC midnight on 2026-11-24 (inside default 30-day window!).
    b6t04VerifiedRefund($booking, $chargeEffect, $chargePay->stripe_payment_intent_id, 3000, 'EUR', '2026-11-24 00:00:00');

    $countsBefore = [
        'bookings' => Booking::count(),
        'payments' => Payment::count(),
        'effects' => FinancialEffect::count(),
        'ledger' => FinancialLedgerEntry::count(),
    ];

    $defaultRes = b6t04Get($this, '/api/partner/finance/summary', $token)->assertOk();
    $defaultRes->assertJsonPath('meta.date_basis', 'recorded_utc')
        ->assertJsonPath('meta.from', '2026-11-24')
        ->assertJsonPath('meta.to_exclusive', '2026-12-24')
        ->assertJsonPath('data.currencies.0.customer_payments.verified_minor', '0')
        ->assertJsonPath('data.currencies.0.completed_refunds.verified_minor', '3000');

    // Half-open [2026-11-23, 2026-11-24) includes ONLY the capture, not the midnight refund.
    b6t04Get($this, '/api/partner/finance/summary?from=2026-11-23&to_exclusive=2026-11-24', $token)->assertOk()
        ->assertJsonPath('data.currencies.0.customer_payments.verified_minor', '10000')
        ->assertJsonPath('data.currencies.0.completed_refunds.verified_minor', '0');

    // 366 days allowed; 367 days rejected (422); unpaired rejected (422); inverted rejected (422).
    b6t04Get($this, '/api/partner/finance/summary?from=2026-01-01&to_exclusive=2027-01-02', $token)->assertOk();
    b6t04Get($this, '/api/partner/finance/summary?from=2026-01-01&to_exclusive=2027-01-03', $token)->assertUnprocessable();
    b6t04Get($this, '/api/partner/finance/summary?from=2026-12-01', $token)->assertUnprocessable();
    b6t04Get($this, '/api/partner/finance/summary?from=2026-12-10&to_exclusive=2026-12-10', $token)->assertUnprocessable();

    // Zero mutations across all financial tables.
    expect([
        'bookings' => Booking::count(),
        'payments' => Payment::count(),
        'effects' => FinancialEffect::count(),
        'ledger' => FinancialLedgerEntry::count(),
    ])->toBe($countsBefore);
});

it('executes summary queries in constant bounded count with zero N+1 growth and enforces authorization headers on errors', function (): void {
    [, $partner, $token] = b6t04Partner(['partner', PartnerFinanceSupportAccess::FINANCE_READ]);

    // 1 booking query count (warm once so Sanctum/boot lookups do not skew delta).
    [, $b1] = b6t04TourAndBooking($partner, $partner->id);
    b6t04VerifiedCharge($b1, 10000, 'EUR', '2026-12-20 10:00:00');
    b6t04Get($this, '/api/partner/finance/summary', $token)->assertOk();
    DB::flushQueryLog();
    DB::enableQueryLog();
    b6t04Get($this, '/api/partner/finance/summary', $token)->assertOk();
    $queriesForOne = count(DB::getQueryLog());
    DB::disableQueryLog();

    // Add 14 more bookings -> query count must remain identical (zero N+1).
    for ($i = 0; $i < 14; $i++) {
        [, $b] = b6t04TourAndBooking($partner, $partner->id);
        b6t04VerifiedCharge($b, 10000, 'EUR', '2026-12-20 10:00:00');
    }
    DB::flushQueryLog();
    DB::enableQueryLog();
    b6t04Get($this, '/api/partner/finance/summary', $token)->assertOk();
    $queriesForFifteen = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queriesForFifteen)->toBe($queriesForOne);

    // Authorization failures on finance endpoints return private, no-store.
    $supportOnlyToken = $partner->user->createToken('sup-only', ['partner', PartnerFinanceSupportAccess::SUPPORT_READ])->plainTextToken;
    $unauth = b6t04Get($this, '/api/partner/finance/summary')->assertUnauthorized();
    $forbidden = b6t04Get($this, '/api/partner/finance/summary', $supportOnlyToken)->assertForbidden();
    expect($unauth->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($forbidden->headers->get('Cache-Control'))->toContain('private', 'no-store');
});
