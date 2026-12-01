<?php

use App\Domains\Booking\Jobs\SendBookingConfirmationEmail;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingAuditLog;
use App\Domains\Payment\Actions\ProcessRefundAction;
use App\Domains\Payment\Actions\ProcessStripeWebhookAction;
use App\Domains\Payment\Actions\ReconcileStripeFinancialEvents;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Events\PaymentSucceeded;
use App\Domains\Payment\Listeners\ConfirmBookingOnPayment;
use App\Domains\Payment\Models\FinancialEffect;
use App\Domains\Payment\Models\FinancialLedgerEntry;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentIntentRequest;
use App\Domains\Payment\Models\RefundCommand;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Services\LedgerService;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeConfirmTour(): Tour
{
    $category = Category::firstOrCreate(['slug' => 'confirm'], ['name' => 'Confirm']);
    $partner = makePartner();

    return Tour::create([
        'partner_id' => $partner->id,
        'category_id' => $category->id,
        'slug' => 'confirm-tour-' . uniqid(),
        'location' => 'Rome, Italy',
        'duration_minutes' => 120,
        'duration_label' => '2 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 5000,
        'status' => 'published',
        'cover_image_url' => null,
    ]);
}

function makeConfirmPendingBooking(Tour $tour): Booking
{
    $traveler = User::factory()->traveler()->create();

    return Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $traveler->id,
        'tour_id' => $tour->id,
        'tour_date' => now()->addDays(14)->toDateString(),
        'participant_count' => 1,
        'price_per_person' => 5000,
        'total_price' => 5000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_PENDING_PAYMENT,
        'idempotency_key' => Str::uuid()->toString(),
        'locale' => 'en',
        'pending_expires_at' => now()->addMinutes(15),
    ]);
}

function makeChargePayment(Booking $booking): Payment
{
    return Payment::create([
        'booking_id' => $booking->id,
        'stripe_payment_intent_id' => 'pi_confirm_' . uniqid(),
        'type' => 'charge',
        'amount' => 5000,
        'currency' => 'EUR',
        'status' => 'succeeded',
    ]);
}

function captureForConfirmPayment(Payment $payment): ChargeFacts
{
    return new ChargeFacts('ch_' . substr(hash('sha256', $payment->stripe_payment_intent_id), 0, 24),
        $payment->stripe_payment_intent_id, $payment->amount, $payment->currency, 'platform', false);
}

it('adopts an evidenced legacy winner and refunds a distinct capture without changing the purchase', function () {
    $booking = makeConfirmPendingBooking(makeConfirmTour());
    $winner = makeChargePayment($booking);
    app(LedgerService::class)->recordCharge($winner);
    $booking->update(['status' => Booking::STATUS_CONFIRMED, 'payment_confirmed_at' => now()]);
    $other = makeChargePayment($booking);

    $confirmation = app(ConfirmBookingOnPayment::class);
    expect($confirmation->confirmVerifiedCapture($other, captureForConfirmPayment($other)))->toBeTrue()
        ->and($booking->fresh()->confirmed_charge_effect_id)->toBeNull()
        ->and(RefundCommand::where('booking_id', $booking->id)->count())->toBe(1);
    expect($confirmation->confirmVerifiedCapture($winner, captureForConfirmPayment($winner)))->toBeTrue()
        ->and($booking->fresh()->status)->toBe(Booking::STATUS_CONFIRMED)
        ->and(FinancialEffect::findOrFail($booking->fresh()->confirmed_charge_effect_id)->payment_id)->toBe($winner->id)
        ->and(RefundCommand::where('booking_id', $booking->id)->count())->toBe(1);
});

it('does not promote a late ledger write into evidence of an unidentified legacy winner', function () {
    $booking = makeConfirmPendingBooking(makeConfirmTour());
    $booking->update(['status' => Booking::STATUS_CONFIRMED, 'payment_confirmed_at' => now()]);
    $payment = makeChargePayment($booking);
    $facts = captureForConfirmPayment($payment);

    $confirmation = app(ConfirmBookingOnPayment::class);
    expect($confirmation->confirmVerifiedCapture($payment, $facts))->toBeFalse()
        ->and($confirmation->confirmVerifiedCapture($payment, $facts))->toBeFalse()
        ->and($booking->fresh()->confirmed_charge_effect_id)->toBeNull()
        ->and($booking->fresh()->status)->toBe(Booking::STATUS_CONFIRMED)
        ->and(FinancialEffect::where('payment_id', $payment->id)->count())->toBe(1)
        ->and(RefundCommand::where('booking_id', $booking->id)->count())->toBe(0);
});

it('uses historical payment evidence and the configured provider mode when refunding a legacy cancellation', function () {
    Queue::fake();
    config(['services.stripe.secret' => 'sk_test_synthetic_legacy_refund']);
    $booking = makeConfirmPendingBooking(makeConfirmTour());
    $winner = makeChargePayment($booking);
    $ledger = app(LedgerService::class);
    $ledger->recordCharge($winner);
    $booking->update(['status' => Booking::STATUS_CANCELLED, 'payment_confirmed_at' => now()]);
    $other = makeChargePayment($booking);
    $ledger->recordVerifiedCharge($other, captureForConfirmPayment($other));

    $facts = captureForConfirmPayment($winner);
    $mock = $this->mock(PaymentRecoveryGateway::class);
    $mock->shouldReceive('retrieveCaptureForIntent')->once()->with($winner->stripe_payment_intent_id, 'platform', false)->andReturn($facts);
    $mock->shouldReceive('refundsForCharge')->once()->with($facts->id, 'platform', false)->andReturn([]);
    $mock->shouldReceive('requestRefund')->once()->andReturn(new RefundFacts(
        're_legacy_mode_test', $facts->id, $facts->paymentIntentId, $facts->amount, 'EUR', 'platform', false, 'succeeded',
    ));

    $environment = app()->environment();
    app()->instance('env', 'production');
    try {
        $refund = app(ProcessRefundAction::class);
        $refund->recordCancellationRefund($booking);
        $refund->execute($booking);
    } finally {
        app()->instance('env', $environment);
    }

    $winnerEffect = FinancialEffect::findOrFail($booking->fresh()->confirmed_charge_effect_id);
    expect($winnerEffect->payment_id)->toBe($winner->id)
        ->and(FinancialEffect::where('charge_effect_id', $winnerEffect->id)->count())->toBe(1)
        ->and($booking->fresh()->status)->toBe(Booking::STATUS_CANCELLED);
});

function signedFinancialEvent(string $eventId, string $type, array $object, array $envelope = []): array
{
    $payload = json_encode($envelope + ['id' => $eventId, 'type' => $type, 'livemode' => false, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
    $time = time();
    config(['services.stripe.webhook_secret' => 'whsec_synthetic_financial_inbox']);

    return [$payload, 't=' . $time . ',v1=' . hash_hmac('sha256', "$time.$payload", 'whsec_synthetic_financial_inbox')];
}

it('ignores a signed failed-payment event from a different Stripe account or mode', function (array $envelope) {
    $booking = makeConfirmPendingBooking(makeConfirmTour());
    $payment = makeChargePayment($booking);
    $payment->update(['status' => 'pending', 'metadata' => ['provider_account' => 'platform', 'livemode' => false]]);
    [$payload, $signature] = signedFinancialEvent('evt_failed_scope', 'payment_intent.payment_failed', [
        'id' => $payment->stripe_payment_intent_id, 'client_secret' => 'synthetic-failure-secret',
    ], $envelope);

    app(ProcessStripeWebhookAction::class)->execute($payload, $signature);

    expect($payment->fresh()->status)->toBe('pending')
        ->and($booking->fresh()->status)->toBe(Booking::STATUS_PENDING_PAYMENT);
    $inbox = StripeWebhookEvent::where('stripe_event_id', 'evt_failed_scope')->sole();
    expect($inbox->processing_status)->toBe('processed')->and($inbox->raw_payload)->toBeNull();
})->with(['other account' => [['account' => 'acct_synthetic_other']], 'other mode' => [['livemode' => true]]]);

it('confirms a pending_payment booking, writes a debit ledger entry + audit, and queues the confirmation email', function () {
    $tour = makeConfirmTour();
    $booking = makeConfirmPendingBooking($tour);
    $payment = makeChargePayment($booking);

    Queue::fake();

    app(ConfirmBookingOnPayment::class)->handle(new PaymentSucceeded($payment, $booking, captureForConfirmPayment($payment)));

    expect($booking->fresh()->status)->toBe(Booking::STATUS_CONFIRMED);
    expect($booking->fresh()->payment_confirmed_at)->not->toBeNull();

    // Idempotent debit ledger entry recorded once.
    expect(FinancialLedgerEntry::where('booking_id', $booking->id)->where('entry_type', 'debit')->count())->toBe(1);

    // Audit captures the system-initiated transition.
    $audit = BookingAuditLog::where('booking_id', $booking->id)->where('action', 'payment_confirmed')->first();
    expect($audit)->not->toBeNull();
    expect($audit->actor_type)->toBe('system');
    expect($audit->before_state)->toBe(Booking::STATUS_PENDING_PAYMENT);
    expect($audit->after_state)->toBe(Booking::STATUS_CONFIRMED);

    Queue::assertPushed(SendBookingConfirmationEmail::class);
});

it('does not resurrect an expired booking from a late payment_succeeded webhook', function () {
    $tour = makeConfirmTour();
    $booking = makeConfirmPendingBooking($tour);
    $booking->update(['status' => Booking::STATUS_EXPIRED]);
    $payment = makeChargePayment($booking);

    Queue::fake();

    app(ConfirmBookingOnPayment::class)->handle(new PaymentSucceeded($payment, $booking->fresh(), captureForConfirmPayment($payment)));

    expect($booking->fresh()->status)->toBe(Booking::STATUS_EXPIRED);
    expect(FinancialLedgerEntry::where('booking_id', $booking->id)->where('entry_type', 'debit')->count())->toBe(1);
    expect(RefundCommand::where('booking_id', $booking->id)->count())->toBe(1);
    expect(BookingAuditLog::where('booking_id', $booking->id)->where('action', 'payment_confirmed')->count())->toBe(0);
    Queue::assertNotPushed(SendBookingConfirmationEmail::class);
});

it('is idempotent across duplicate payment_succeeded dispatches', function () {
    $tour = makeConfirmTour();
    $booking = makeConfirmPendingBooking($tour);
    $payment = makeChargePayment($booking);

    Queue::fake();

    $listener = app(ConfirmBookingOnPayment::class);
    $event = new PaymentSucceeded($payment, $booking, captureForConfirmPayment($payment));
    $listener->handle($event);
    $listener->handle($event);

    // One debit, one audit, one email — the second dispatch is a no-op.
    expect(FinancialLedgerEntry::where('booking_id', $booking->id)->where('entry_type', 'debit')->count())->toBe(1);
    expect(BookingAuditLog::where('booking_id', $booking->id)->where('action', 'payment_confirmed')->count())->toBe(1);
    Queue::assertPushed(SendBookingConfirmationEmail::class, 1);
});

it('makes the first confirmation decision strictly before the stored deadline', function (int $seconds, bool $timely) {
    Queue::fake();
    $this->travelTo(now()->startOfSecond());
    $booking = makeConfirmPendingBooking(makeConfirmTour());
    $payment = makeChargePayment($booking);
    $deadline = $booking->pending_expires_at;
    $this->travelTo($deadline->copy()->addSeconds($seconds));

    $capture = captureForConfirmPayment($payment);
    $confirmation = app(ConfirmBookingOnPayment::class);
    expect($confirmation->confirmVerifiedCapture($payment, $capture))->toBeTrue();
    $this->travel(2)->minutes();
    expect($confirmation->confirmVerifiedCapture($payment, $capture))->toBeTrue();

    $booking->refresh();
    expect($booking->pending_expires_at->equalTo($deadline))->toBeTrue()
        ->and($booking->status)->toBe($timely ? Booking::STATUS_CONFIRMED : Booking::STATUS_EXPIRED)
        ->and(FinancialEffect::where('booking_id', $booking->id)->where('type', 'charge')->count())->toBe(1)
        ->and(RefundCommand::where('booking_id', $booking->id)->count())->toBe($timely ? 0 : 1);
})->with([[-1, true], [0, false], [1, false]]);

it('recovers a previously processed inbox event and an already recorded charge', function (bool $typedLedger) {
    Queue::fake();
    $booking = makeConfirmPendingBooking(makeConfirmTour());
    $payment = makeChargePayment($booking);
    $capture = captureForConfirmPayment($payment);
    if ($typedLedger) {
        app(LedgerService::class)->recordVerifiedCharge($payment, $capture);
    }
    [$payload, $signature] = signedFinancialEvent('evt_prior_processed', 'payment_intent.succeeded', [
        'id' => $capture->paymentIntentId, 'latest_charge' => $capture->id, 'status' => 'succeeded',
        'amount_received' => $capture->amount, 'currency' => 'eur', 'client_secret' => 'synthetic-value-to-redact',
    ]);
    StripeWebhookEvent::create([
        'stripe_event_id' => 'evt_prior_processed', 'event_type' => 'payment_intent.succeeded',
        'processing_status' => 'processed', 'payload_hash' => hash('sha256', $payload), 'raw_payload' => $payload,
        'processed_at' => now()->subMinute(),
    ]);

    app(ReconcileStripeFinancialEvents::class)->recoverPending();
    app(ProcessStripeWebhookAction::class)->execute($payload, $signature);

    expect($booking->fresh()->status)->toBe(Booking::STATUS_CONFIRMED)
        ->and(FinancialEffect::where('payment_id', $payment->id)->count())->toBe(1)
        ->and(StripeWebhookEvent::where('stripe_event_id', 'evt_prior_processed')->firstOrFail()->reconciled_at)->not->toBeNull();
    Queue::assertPushed(SendBookingConfirmationEmail::class, 1);
})->with([false, true]);

it('recovers refund-first delivery without confirming a booking that no longer has full funds', function () {
    Queue::fake();
    $booking = makeConfirmPendingBooking(makeConfirmTour());
    $payment = makeChargePayment($booking);
    $capture = captureForConfirmPayment($payment);
    $this->mock(PaymentRecoveryGateway::class)->shouldReceive('retrieveCharge')
        ->once()->with($capture->id, 'platform', false)->andReturn($capture);
    $refund = new RefundFacts('re_external_partial', $capture->id, $capture->paymentIntentId, 2000, 'EUR', 'platform', false, 'succeeded');
    [$payload, $signature] = signedFinancialEvent('evt_refund_first', 'refund.updated', [
        'id' => $refund->id, 'charge' => $refund->chargeId, 'payment_intent' => $refund->paymentIntentId,
        'amount' => $refund->amount, 'currency' => 'eur', 'status' => $refund->status,
    ]);

    app(ProcessStripeWebhookAction::class)->execute($payload, $signature);
    app(ProcessStripeWebhookAction::class)->execute($payload, $signature);

    expect($booking->fresh()->status)->toBe(Booking::STATUS_EXPIRED)
        ->and(FinancialEffect::where('booking_id', $booking->id)->orderBy('id')->pluck('amount')->all())->toBe([5000, 2000])
        ->and(RefundCommand::where('booking_id', $booking->id)->count())->toBe(1);
    Queue::assertNotPushed(SendBookingConfirmationEmail::class);
});

it('retains a redacted unfinished inbox event when the signed charge has no binding', function () {
    Queue::fake();
    $this->mock(PaymentRecoveryGateway::class)->shouldReceive('paymentIntentRequestId')
        ->once()->with('pi_unknown_capture', 'platform', false)->andReturnNull();
    [$payload, $signature] = signedFinancialEvent('evt_unknown_capture', 'payment_intent.succeeded', [
        'id' => 'pi_unknown_capture', 'latest_charge' => 'ch_unknown_capture', 'status' => 'succeeded',
        'amount_received' => 5000, 'currency' => 'eur', 'client_secret' => 'synthetic-value-to-redact',
        'metadata' => ['booking_reference' => 'unknown-synthetic-reference'],
    ]);

    app(ProcessStripeWebhookAction::class)->execute($payload, $signature);
    $inbox = StripeWebhookEvent::where('stripe_event_id', 'evt_unknown_capture')->firstOrFail();
    expect($inbox->reconciled_at)->toBeNull()
        ->and($inbox->raw_payload)->toBeNull()
        ->and($inbox->financial_facts)->not->toHaveKey('client_secret')
        ->and($inbox->financial_facts)->not->toHaveKey('metadata')
        ->and($inbox->unresolved_reason)->toBe('capture_payment_unresolved');
    $this->assertDatabaseHas('booking_notification_intents', ['alert_reason' => 'capture_payment_unresolved']);
});

it('recovers a signed capture after provider acceptance but before local PaymentIntent persistence', function () {
    Queue::fake();
    $booking = makeConfirmPendingBooking(makeConfirmTour());
    $claim = PaymentIntentRequest::create([
        'id' => Str::uuid()->toString(), 'booking_id' => $booking->id, 'idempotency_key' => $booking->idempotency_key,
        'amount' => $booking->total_price, 'currency' => $booking->currency, 'provider_account' => 'platform',
        'livemode' => false, 'metadata' => [],
    ]);
    $this->mock(PaymentRecoveryGateway::class)->shouldReceive('paymentIntentRequestId')
        ->once()->with('pi_lost_create_response', 'platform', false)->andReturn($claim->id);
    [$payload, $signature] = signedFinancialEvent('evt_lost_create_response', 'payment_intent.succeeded', [
        'id' => 'pi_lost_create_response', 'latest_charge' => 'ch_lost_create_response', 'status' => 'succeeded',
        'amount_received' => 5000, 'currency' => 'eur', 'metadata' => ['booking_reference' => 'wrong-synthetic-reference'],
    ]);
    app(ProcessStripeWebhookAction::class)->execute($payload, $signature);
    app(ProcessStripeWebhookAction::class)->execute($payload, $signature);

    expect($booking->fresh()->status)->toBe(Booking::STATUS_CONFIRMED)
        ->and($booking->fresh()->stripe_payment_intent_id)->toBe('pi_lost_create_response')
        ->and($claim->fresh()->resolved_at)->not->toBeNull()
        ->and($claim->fresh()->stripe_payment_intent_id)->toBe('pi_lost_create_response')
        ->and(FinancialEffect::where('booking_id', $booking->id)->count())->toBe(1)
        ->and(StripeWebhookEvent::where('stripe_event_id', 'evt_lost_create_response')->sole()->reconciled_at)->not->toBeNull();
    Queue::assertPushed(SendBookingConfirmationEmail::class, 1);
});
