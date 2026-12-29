<?php

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Exceptions\DuplicateSettlementBlockedException;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\StripeSettlementObject;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Services\BookingCommissionSnapshotService;
use App\Domains\Payment\Services\CommissionRuleService;
use App\Domains\Payment\Services\FinancialReconciliationService;
use App\Domains\Payment\Services\LedgerService;
use App\Domains\Payment\Services\SupplierEarningsProjectionService;
use App\Domains\Payment\Support\FinanceAuditActions;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.stripe.key' => 'pk_test_f5',
        'services.stripe.secret' => 'sk_test_f5',
        'services.stripe.webhook_secret' => 'whsec_platform_f5',
        'services.stripe.connect_webhook_secret' => 'whsec_connect_f5',
    ]);
});

if (! function_exists('signStripeWebhook')) {
    function signStripeWebhook(string $payload, string $secret): string
    {
        $ts = time();

        return "t={$ts},v1=" . hash_hmac('sha256', "{$ts}.{$payload}", $secret);
    }
}

if (! function_exists('makeF5Booking')) {
    /**
     * @return array{admin: User, partner: Partner, tour: Tour, traveler: User, booking: Booking, payment: Payment, snapshot: BookingCommissionSnapshot, charge_id: string, intent_id: string}
     */
    function makeF5Booking(int $totalPrice = 20000, string $currency = 'EUR', bool $withSnapshot = true, ?Partner $existingPartner = null): array
    {
        $admin = User::factory()->admin()->create();
        $partner = $existingPartner ?? makePartner();
        if ($existingPartner === null) {
            $partner->update([
                'stripe_account_id' => 'acct_f5_' . Str::lower(Str::random(10)),
                'stripe_charges_enabled' => true,
            ]);
        }

        $category = Category::firstOrCreate(['slug' => 'f5-tours'], ['name' => 'F5 Tours']);
        $tour = Tour::create([
            'partner_id' => $partner->id,
            'category_id' => $category->id,
            'slug' => 'f5-tour-' . Str::lower(Str::random(8)),
            'location' => 'Alexandria, Egypt',
            'duration_minutes' => 180,
            'duration_label' => '3 hours',
            'group_size_min' => 1,
            'group_size_max' => 10,
            'price_amount' => $totalPrice,
            'currency' => $currency,
            'status' => 'published',
        ]);

        $traveler = User::factory()->traveler()->create(['email_verified_at' => now()]);
        $booking = Booking::create([
            'reference' => Booking::generateReference(),
            'traveler_id' => $traveler->id,
            'tour_id' => $tour->id,
            'tour_date' => now()->addDays(14)->toDateString(),
            'participant_count' => 1,
            'price_per_person' => $totalPrice,
            'total_price' => $totalPrice,
            'currency' => $currency,
            'status' => Booking::STATUS_CONFIRMED,
            'locale' => 'en',
        ]);

        $intentId = 'pi_f5_' . Str::lower(Str::random(12));
        $chargeId = 'ch_f5_' . Str::lower(Str::random(12));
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

        $snapshot = null;
        if ($withSnapshot) {
            if (! CommissionRule::where('scope_type', CommissionRule::SCOPE_PLATFORM_DEFAULT)->where('status', CommissionRule::STATUS_ACTIVE)->exists()) {
                app(CommissionRuleService::class)->createRule($admin, [
                    'rule_code' => 'DEFAULT',
                    'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
                    'rate_bps' => 1500,
                    'effective_from' => '2026-12-01T00:00:00Z',
                    'reason' => 'OC-F-01 default',
                ], activate: true);
            }

            $snapshot = app(BookingCommissionSnapshotService::class)->captureForBooking($booking, $partner->fresh());
        }

        app(LedgerService::class)->recordVerifiedCharge($payment, new ChargeFacts(
            id: $chargeId,
            account: 'platform',
            livemode: false,
            paymentIntentId: $intentId,
            invoiceId: null,
            amount: $totalPrice,
            currency: $currency,
        ));

        return [
            'admin' => $admin,
            'partner' => $partner->fresh(),
            'tour' => $tour,
            'traveler' => $traveler,
            'booking' => $booking,
            'payment' => $payment,
            'snapshot' => $snapshot,
            'charge_id' => $chargeId,
            'intent_id' => $intentId,
        ];
    }
}

it('verifies STRIPE_CONNECT_WEBHOOK_SECRET strictly and rejects missing, empty, or platform-signed webhooks (OC-F-06)', function () {
    $f = makeF5Booking();
    $payload = json_encode([
        'id' => 'evt_conn_auth_' . Str::lower(Str::random(10)),
        'type' => 'payout.created',
        'livemode' => false,
        'account' => $f['partner']->stripe_account_id,
        'created' => time(),
        'data' => [
            'object' => [
                'id' => 'po_auth_' . Str::lower(Str::random(10)),
                'amount' => 17000,
                'currency' => 'eur',
                'status' => 'pending',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    // Missing signature -> 400
    $this->call('POST', '/api/public/webhooks/stripe-connect', [], [], [], ['CONTENT_TYPE' => 'application/json'], $payload)
        ->assertStatus(400);

    // Signed with platform secret instead of Connect secret -> 400
    $this->call('POST', '/api/public/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($payload, 'whsec_platform_f5'),
    ], $payload)->assertStatus(400);

    // Missing/empty connect_webhook_secret -> 400 (no fallback to platform secret)
    config(['services.stripe.connect_webhook_secret' => '']);
    $this->call('POST', '/api/public/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($payload, 'whsec_platform_f5'),
    ], $payload)->assertStatus(400);

    // Valid Connect signature -> 200 with Cache-Control: private, no-store
    config(['services.stripe.connect_webhook_secret' => 'whsec_connect_f5']);
    $response = $this->call('POST', '/api/public/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($payload, 'whsec_connect_f5'),
    ], $payload);

    $response->assertOk()->assertJson(['received' => true]);
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('ingests full 4-stage F3 lifecycle, preserves monotonic status, handles payout failure and replay idempotency', function () {
    $f = makeF5Booking(totalPrice: 20000, currency: 'EUR');
    $projection = app(SupplierEarningsProjectionService::class);
    $nowTs = time();

    // After charge capture: pending_earnings = 17000, transferred = 0, bank payout = 0
    $b0 = $projection->partnerBalances($f['partner']->id)['data']['currencies'][0]['balances'];
    expect($b0['pending_earnings_minor'])->toBe('17000')
        ->and($b0['transferred_to_connect_minor'])->toBe('0')
        ->and($b0['settled_bank_payout_minor'])->toBe('0');

    // 1. Platform transfer.created (17000) + application_fee.created (3000)
    $transferId = 'tr_f5_' . Str::lower(Str::random(10));
    $transferPayload = json_encode([
        'id' => 'evt_tr_' . Str::lower(Str::random(10)),
        'type' => 'transfer.created',
        'livemode' => false,
        'created' => $nowTs,
        'data' => [
            'object' => [
                'id' => $transferId,
                'amount' => 17000,
                'amount_reversed' => 0,
                'currency' => 'eur',
                'destination' => $f['partner']->stripe_account_id,
                'source_transaction' => $f['charge_id'],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    // Deliver 3 times (replay idempotency).
    for ($i = 0; $i < 3; $i++) {
        $this->call('POST', '/api/public/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($transferPayload, 'whsec_platform_f5'),
        ], $transferPayload)->assertOk();
    }

    $feeId = 'fee_f5_' . Str::lower(Str::random(10));
    $feePayload = json_encode([
        'id' => 'evt_fee_' . Str::lower(Str::random(10)),
        'type' => 'application_fee.created',
        'livemode' => false,
        'created' => $nowTs,
        'data' => [
            'object' => [
                'id' => $feeId,
                'amount' => 3000,
                'amount_refunded' => 0,
                'currency' => 'eur',
                'account' => $f['partner']->stripe_account_id,
                'charge' => $f['charge_id'],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/public/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($feePayload, 'whsec_platform_f5'),
    ], $feePayload)->assertOk();

    // Transfer is NOT bank payout: pending=0, transferred=17000, settled_bank_payout=0
    $b1 = $projection->partnerBalances($f['partner']->id)['data']['currencies'][0]['balances'];
    expect($b1['pending_earnings_minor'])->toBe('0')
        ->and($b1['transferred_to_connect_minor'])->toBe('17000')
        ->and($b1['settled_bank_payout_minor'])->toBe('0')
        ->and(StripeSettlementObject::where('provider_id', $transferId)->count())->toBe(1)
        ->and(SupplierEarningLedgerEntry::where('booking_id', $f['booking']->id)->where('entry_type', 'transfer_to_connect')->count())->toBe(2);

    // 2. Connect payout.paid (17000), replayed 3x, followed by delayed payout.created (monotonic guard!)
    $payoutId = 'po_f5_' . Str::lower(Str::random(10));
    $payoutPaidPayload = json_encode([
        'id' => 'evt_po_paid_' . Str::lower(Str::random(10)),
        'type' => 'payout.paid',
        'livemode' => false,
        'account' => $f['partner']->stripe_account_id,
        'created' => $nowTs + 60,
        'data' => [
            'object' => [
                'id' => $payoutId,
                'amount' => 17000,
                'currency' => 'eur',
                'status' => 'paid',
                'arrival_date' => $nowTs + 86400,
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    for ($i = 0; $i < 3; $i++) {
        $this->call('POST', '/api/public/webhooks/stripe-connect', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($payoutPaidPayload, 'whsec_connect_f5'),
        ], $payoutPaidPayload)->assertOk();
    }

    $delayedPendingPayload = json_encode([
        'id' => 'evt_po_pend_' . Str::lower(Str::random(10)),
        'type' => 'payout.created',
        'livemode' => false,
        'account' => $f['partner']->stripe_account_id,
        'created' => $nowTs + 5,
        'data' => [
            'object' => [
                'id' => $payoutId,
                'amount' => 17000,
                'currency' => 'eur',
                'status' => 'pending',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/public/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($delayedPendingPayload, 'whsec_connect_f5'),
    ], $delayedPendingPayload)->assertOk();

    $payoutRow = StripeSettlementObject::where('provider_id', $payoutId)->firstOrFail();
    expect($payoutRow->status)->toBe('paid')
        ->and($payoutRow->status_rank)->toBe(30);

    $b2 = $projection->partnerBalances($f['partner']->id)['data']['currencies'][0]['balances'];
    expect($b2['settled_bank_payout_minor'])->toBe('17000')
        ->and(SupplierEarningLedgerEntry::where('partner_id', $f['partner']->id)->where('entry_type', 'bank_payout_settled')->count())->toBe(1);

    // 3. payout.failed scrubs IBAN/account digits and leaves settled_bank_payout unchanged.
    $failedPayoutId = 'po_fail_' . Str::lower(Str::random(10));
    $failedPayload = json_encode([
        'id' => 'evt_po_fail_' . Str::lower(Str::random(10)),
        'type' => 'payout.failed',
        'livemode' => false,
        'account' => $f['partner']->stripe_account_id,
        'created' => $nowTs + 120,
        'data' => [
            'object' => [
                'id' => $failedPayoutId,
                'amount' => 5000,
                'currency' => 'eur',
                'status' => 'failed',
                'failure_code' => 'insufficient_funds',
                'failure_message' => 'Failed sending to DE89370400440532013000 account 1234567890',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/public/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($failedPayload, 'whsec_connect_f5'),
    ], $failedPayload)->assertOk();

    $failedObj = StripeSettlementObject::where('provider_id', $failedPayoutId)->firstOrFail();
    expect($failedObj->failure_message)->not->toContain('DE89370400440532013000')
        ->and($failedObj->failure_message)->not->toContain('1234567890')
        ->and($projection->partnerBalances($f['partner']->id)['data']['currencies'][0]['balances']['settled_bank_payout_minor'])->toBe('17000')
        ->and(FinancialReconciliationException::where('exception_type', 'payout_failed')->where('settlement_object_id', $failedObj->id)->exists())->toBeTrue();

    // 4. Conflicting terminal payout event (paid -> failed) flags is_conflicting + opens critical exception.
    $conflictPayload = json_encode([
        'id' => 'evt_po_conf_' . Str::lower(Str::random(10)),
        'type' => 'payout.failed',
        'livemode' => false,
        'account' => $f['partner']->stripe_account_id,
        'created' => $nowTs + 180,
        'data' => [
            'object' => [
                'id' => $payoutId,
                'amount' => 17000,
                'currency' => 'eur',
                'status' => 'failed',
                'failure_code' => 'account_closed',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/public/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($conflictPayload, 'whsec_connect_f5'),
    ], $conflictPayload)->assertOk();

    $payoutRow->refresh();
    expect($payoutRow->status)->toBe('paid')
        ->and($payoutRow->is_conflicting)->toBeTrue()
        ->and(FinancialReconciliationException::where('exception_type', 'conflicting_settlement_event')->where('settlement_object_id', $payoutRow->id)->exists())->toBeTrue();

    // 5. transfer.reversed + application_fee.refunded
    app(LedgerService::class)->recordVerifiedRefund($f['payment'], new RefundFacts(
        id: 're_f5_' . Str::lower(Str::random(10)),
        account: 'platform',
        livemode: false,
        chargeId: $f['charge_id'],
        paymentIntentId: $f['intent_id'],
        amount: 10000,
        currency: 'EUR',
        status: 'succeeded',
    ));

    $trRevPayload = json_encode([
        'id' => 'evt_trr_' . Str::lower(Str::random(10)),
        'type' => 'transfer.reversed',
        'livemode' => false,
        'created' => $nowTs + 200,
        'data' => [
            'object' => [
                'id' => $transferId,
                'amount' => 17000,
                'amount_reversed' => 8500,
                'currency' => 'eur',
                'destination' => $f['partner']->stripe_account_id,
                'source_transaction' => $f['charge_id'],
                'reversals' => [
                    'data' => [
                        ['id' => 'trr_f5_' . Str::lower(Str::random(10)), 'amount' => 8500, 'currency' => 'eur'],
                    ],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/public/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($trRevPayload, 'whsec_platform_f5'),
    ], $trRevPayload)->assertOk();

    $feeRefPayload = json_encode([
        'id' => 'evt_fr_' . Str::lower(Str::random(10)),
        'type' => 'application_fee.refunded',
        'livemode' => false,
        'created' => $nowTs + 210,
        'data' => [
            'object' => [
                'id' => $feeId,
                'amount' => 3000,
                'amount_refunded' => 1500,
                'currency' => 'eur',
                'account' => $f['partner']->stripe_account_id,
                'charge' => $f['charge_id'],
                'refunds' => [
                    'data' => [
                        ['id' => 'fr_f5_' . Str::lower(Str::random(10)), 'amount' => 1500, 'currency' => 'eur'],
                    ],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/public/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($feeRefPayload, 'whsec_platform_f5'),
    ], $feeRefPayload)->assertOk();

    $b3 = $projection->partnerBalances($f['partner']->id)['data']['currencies'][0]['balances'];
    expect($b3['transferred_to_connect_minor'])->toBe('8500')
        ->and(FinancialReconciliationException::where('exception_type', 'refund_reversal_mismatch')->exists())->toBeFalse();
});

it('handles extended dispute hold, release (won), and loss with fee without double-holding', function () {
    $projection = app(SupplierEarningsProjectionService::class);
    $nowTs = time();

    // Dispute 1: created -> funds_withdrawn -> closed(won)
    $won = makeF5Booking(totalPrice: 20000, currency: 'EUR');
    $dpWon = 'dp_won_' . Str::lower(Str::random(10));

    foreach ([
        ['type' => 'charge.dispute.created', 'status' => 'needs_response'],
        ['type' => 'charge.dispute.funds_withdrawn', 'status' => 'under_review'],
    ] as $step) {
        $payload = json_encode([
            'id' => 'evt_' . Str::lower(Str::random(12)),
            'type' => $step['type'],
            'livemode' => false,
            'created' => $nowTs++,
            'data' => [
                'object' => [
                    'id' => $dpWon,
                    'charge' => $won['charge_id'],
                    'payment_intent' => $won['intent_id'],
                    'amount' => 5000,
                    'currency' => 'eur',
                    'status' => $step['status'],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/public/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($payload, 'whsec_platform_f5'),
        ], $payload)->assertOk();
    }

    // Single hold only (no double-hold from created + funds_withdrawn)
    $heldBalances = $projection->partnerBalances($won['partner']->id)['data']['currencies'][0]['balances'];
    expect($heldBalances['held_dispute_minor'])->toBe('5000')
        ->and($heldBalances['pending_earnings_minor'])->toBe('12000')
        ->and($projection->bookingBreakdown($won['booking']->id)['amounts']['dispute_hold_minor'])->toBe('5000');

    // Close won -> hold released, pending restored to 17000
    $wonClosed = json_encode([
        'id' => 'evt_dp_won_' . Str::lower(Str::random(10)),
        'type' => 'charge.dispute.closed',
        'livemode' => false,
        'created' => $nowTs++,
        'data' => [
            'object' => [
                'id' => $dpWon,
                'charge' => $won['charge_id'],
                'payment_intent' => $won['intent_id'],
                'amount' => 5000,
                'currency' => 'eur',
                'status' => 'won',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/public/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($wonClosed, 'whsec_platform_f5'),
    ], $wonClosed)->assertOk();

    $releasedBalances = $projection->partnerBalances($won['partner']->id)['data']['currencies'][0]['balances'];
    expect($releasedBalances['held_dispute_minor'])->toBe('0')
        ->and($releasedBalances['pending_earnings_minor'])->toBe('17000')
        ->and($projection->bookingBreakdown($won['booking']->id)['amounts']['dispute_hold_minor'])->toBe('0');

    // Dispute 2: created -> closed(lost) with dispute fee 1500
    $lost = makeF5Booking(totalPrice: 20000, currency: 'EUR');
    $dpLost = 'dp_lost_' . Str::lower(Str::random(10));

    $lostOpen = json_encode([
        'id' => 'evt_dp_lo_' . Str::lower(Str::random(10)),
        'type' => 'charge.dispute.created',
        'livemode' => false,
        'created' => $nowTs++,
        'data' => [
            'object' => [
                'id' => $dpLost,
                'charge' => $lost['charge_id'],
                'payment_intent' => $lost['intent_id'],
                'amount' => 5000,
                'currency' => 'eur',
                'status' => 'needs_response',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $lostClosed = json_encode([
        'id' => 'evt_dp_lc_' . Str::lower(Str::random(10)),
        'type' => 'charge.dispute.closed',
        'livemode' => false,
        'created' => $nowTs++,
        'data' => [
            'object' => [
                'id' => $dpLost,
                'charge' => $lost['charge_id'],
                'payment_intent' => $lost['intent_id'],
                'amount' => 5000,
                'currency' => 'eur',
                'status' => 'lost',
                'balance_transactions' => [['fee' => 1500]],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    foreach ([$lostOpen, $lostClosed] as $p) {
        $this->call('POST', '/api/public/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($p, 'whsec_platform_f5'),
        ], $p)->assertOk();
    }

    $lostBreakdown = $projection->bookingBreakdown($lost['booking']->id)['amounts'];
    expect($lostBreakdown['dispute_hold_minor'])->toBe('0')
        ->and($lostBreakdown['dispute_loss_minor'])->toBe('5000')
        ->and($lostBreakdown['dispute_fee_minor'])->toBe('1500')
        ->and($lostBreakdown['net_supplier_earnings_minor'])->toBe('10500');
});

it('detects transfer/fee/refund mismatches, orphaned accounts, audits without leaking secrets, and blocks double disbursement', function () {
    $f = makeF5Booking(totalPrice: 20000, currency: 'EUR');
    $reconciliation = app(FinancialReconciliationService::class);

    // Mismatched transfer (16999 vs 17000)
    $badTrId = 'tr_bad_' . Str::lower(Str::random(10));
    $badTrPayload = json_encode([
        'id' => 'evt_bad_tr_' . Str::lower(Str::random(10)),
        'type' => 'transfer.created',
        'livemode' => false,
        'created' => time(),
        'data' => [
            'object' => [
                'id' => $badTrId,
                'amount' => 16999,
                'currency' => 'eur',
                'destination' => $f['partner']->stripe_account_id,
                'source_transaction' => $f['charge_id'],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/public/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($badTrPayload, 'whsec_platform_f5'),
    ], $badTrPayload)->assertOk();

    $trException = FinancialReconciliationException::where('exception_type', 'transfer_amount_mismatch')
        ->where('booking_id', $f['booking']->id)
        ->firstOrFail();
    expect($trException->severity)->toBe('critical')
        ->and($trException->delta_minor)->toBe(-1);

    // Re-running reconciliation increments occurrence_count (zero duplicates).
    $badTrObj = StripeSettlementObject::where('provider_id', $badTrId)->firstOrFail();
    $reconciliation->reconcileTransfer($badTrObj, $f['snapshot']);
    expect($trException->fresh()->occurrence_count)->toBe(2)
        ->and(FinancialReconciliationException::where('exception_type', 'transfer_amount_mismatch')->count())->toBe(1);

    // Mismatched application_fee (2900 vs 3000)
    $badFeePayload = json_encode([
        'id' => 'evt_bad_fee_' . Str::lower(Str::random(10)),
        'type' => 'application_fee.created',
        'livemode' => false,
        'created' => time(),
        'data' => [
            'object' => [
                'id' => 'fee_bad_' . Str::lower(Str::random(10)),
                'amount' => 2900,
                'currency' => 'eur',
                'account' => $f['partner']->stripe_account_id,
                'charge' => $f['charge_id'],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/public/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($badFeePayload, 'whsec_platform_f5'),
    ], $badFeePayload)->assertOk();

    expect(FinancialReconciliationException::where('exception_type', 'application_fee_mismatch')->where('delta_minor', -100)->exists())->toBeTrue();

    // Unknown Connect account payout -> orphaned exception, zero partners auto-created.
    $partnerCountBefore = Partner::count();
    $orphanPayload = json_encode([
        'id' => 'evt_orphan_' . Str::lower(Str::random(10)),
        'type' => 'payout.paid',
        'livemode' => false,
        'account' => 'acct_unknown_orphan',
        'created' => time(),
        'data' => [
            'object' => [
                'id' => 'po_orphan_' . Str::lower(Str::random(10)),
                'amount' => 9000,
                'currency' => 'eur',
                'status' => 'paid',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/public/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($orphanPayload, 'whsec_connect_f5'),
    ], $orphanPayload)->assertOk();

    expect(Partner::count())->toBe($partnerCountBefore)
        ->and(FinancialReconciliationException::where('exception_type', 'orphaned_settlement_object')->exists())->toBeTrue();

    // Anti-double-disbursement guard blocks destination-charge bookings.
    expect(fn () => $reconciliation->assertDisbursementAllowed($f['snapshot']))
        ->toThrow(DuplicateSettlementBlockedException::class);

    // Governance audit logs exist with valid morph aliases and zero webhook secrets.
    $ingestedAudits = GovernanceAuditLog::where('action', FinanceAuditActions::SETTLEMENT_OBJECT_INGESTED)->get();
    $exceptionAudits = GovernanceAuditLog::where('action', FinanceAuditActions::RECONCILIATION_EXCEPTION_OPENED)->get();

    expect($ingestedAudits)->not->toBeEmpty()
        ->and($exceptionAudits)->not->toBeEmpty();

    foreach ($ingestedAudits->concat($exceptionAudits) as $audit) {
        $serialized = json_encode($audit->toArray());
        expect($serialized)->not->toContain('whsec_connect_f5')
            ->not->toContain('whsec_platform_f5');
    }

    // Raw payloads never persisted on Connect webhook inbox rows.
    expect(StripeWebhookEvent::where('event_type', 'payout.paid')->whereNotNull('raw_payload')->exists())->toBeFalse();
});

it('leaves canonical pre-Phase-F unresolved recovery rows and snapshot-less bookings untouched (OC-F-07)', function () {
    $preEventId = 'evt_legacy_gap_' . Str::lower(Str::random(10));
    StripeWebhookEvent::create([
        'stripe_event_id' => $preEventId,
        'event_type' => 'charge.succeeded',
        'processing_status' => 'received',
        'payload_hash' => hash('sha256', 'legacy-gap'),
        'created_at' => now()->subDays(10),
    ]);

    $legacy = makeF5Booking(totalPrice: 12000, currency: 'EUR', withSnapshot: false);

    $trPayload = json_encode([
        'id' => 'evt_legacy_tr_' . Str::lower(Str::random(10)),
        'type' => 'transfer.created',
        'livemode' => false,
        'created' => time(),
        'data' => [
            'object' => [
                'id' => 'tr_legacy_' . Str::lower(Str::random(10)),
                'amount' => 10200,
                'currency' => 'eur',
                'destination' => $legacy['partner']->stripe_account_id,
                'source_transaction' => $legacy['charge_id'],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/public/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => signStripeWebhook($trPayload, 'whsec_platform_f5'),
    ], $trPayload)->assertOk();

    // Unresolved recovery row untouched; no Phase F ledger entries fabricated for pre-Phase-F booking.
    $legacyRow = StripeWebhookEvent::where('stripe_event_id', $preEventId)->firstOrFail();
    expect($legacyRow->processed_at)->toBeNull()
        ->and($legacyRow->processing_status)->toBe('received')
        ->and(SupplierEarningLedgerEntry::where('booking_id', $legacy['booking']->id)->count())->toBe(0);
});
