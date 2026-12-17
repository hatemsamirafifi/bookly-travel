<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Models\FinancialLedgerEntry;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Services\LedgerService;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.stripe.secret' => 'sk_test_placeholder']);
    config(['services.stripe.key' => 'pk_test_placeholder']);
});

function createPaidBooking(User $traveler, Tour $tour): Booking
{
    $booking = Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $traveler->id,
        'tour_id' => $tour->id,
        'tour_date' => now()->addDays(14)->toDateString(),
        'participant_count' => 2,
        'price_per_person' => 5000,
        'total_price' => 10000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_CONFIRMED,
        'idempotency_key' => Str::uuid()->toString(),
        'cancellation_policy' => 'Free cancellation up to 24 hours before the tour start time.',
        'cancellation_window_hours' => 24,
        'locale' => 'en',
        'payment_confirmed_at' => now(),
    ]);

    $payment = Payment::create([
        'booking_id' => $booking->id,
        'stripe_payment_intent_id' => 'pi_test_' . uniqid(),
        'type' => 'charge',
        'amount' => 10000,
        'currency' => 'EUR',
        'status' => 'succeeded',
        'card_last_four' => '4242',
        'card_brand' => 'visa',
    ]);

    $capture = app(LedgerService::class)->recordVerifiedCharge($payment, new ChargeFacts(
        'ch_' . substr(hash('sha256', $payment->stripe_payment_intent_id), 0, 24),
        $payment->stripe_payment_intent_id, $payment->amount, $payment->currency, 'platform', false,
    ));
    $booking->update(['stripe_payment_intent_id' => $payment->stripe_payment_intent_id, 'confirmed_charge_effect_id' => $capture->id]);

    return $booking->fresh();
}

it('can cancel a booking within cancellation window and trigger refund', function () {
    $category = Category::firstOrCreate(['slug' => 'refund'], ['name' => 'Refund Test']);
    $partner = makePartner();
    $traveler = User::factory()->traveler()->create();

    $tour = Tour::create([
        'partner_id' => $partner->id,
        'category_id' => $category->id,
        'slug' => 'refund-tour-' . uniqid(),
        'location' => 'Rome, Italy',
        'duration_minutes' => 120,
        'duration_label' => '2 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 5000,
        'status' => 'published',
        'cover_image_url' => null,
    ]);

    $booking = createPaidBooking($traveler, $tour);

    $mock = $this->mock(PaymentRecoveryGateway::class);
    $mock->shouldReceive('refundsForCharge')->andReturn([]);
    $mock->shouldReceive('requestRefund')
        ->once()
        ->withArgs(fn (ChargeFacts $capture, string $key, int $amount, bool $reverse, bool $fee, bool $legacy) => $capture->paymentIntentId === $booking->payment->stripe_payment_intent_id && $amount === 10000 && ! $reverse && ! $fee && ! $legacy)
        ->andReturnUsing(fn (ChargeFacts $capture) => new RefundFacts('re_test_123', $capture->id, $capture->paymentIntentId, 10000, 'EUR', 'platform', false, 'succeeded'));

    $response = actingAs($traveler)
        ->postJson("/api/public/traveler/bookings/{$booking->reference}/cancel");

    $response->assertStatus(200);

    $booking->refresh();
    expect($booking->status)->toBe(Booking::STATUS_CANCELLED);

    $refundPayment = Payment::where('booking_id', $booking->id)
        ->where('type', 'refund')
        ->first();
    expect($refundPayment)->not->toBeNull();
    expect($refundPayment->amount)->toBe(10000);

    $creditEntry = FinancialLedgerEntry::where('booking_id', $booking->id)
        ->where('entry_type', 'credit')
        ->first();
    expect($creditEntry)->not->toBeNull();
    expect($creditEntry->amount)->toBe(10000);
});

it('double cancellation is idempotent', function () {
    $category = Category::firstOrCreate(['slug' => 'dbl-cancel'], ['name' => 'Double Cancel']);
    $partner = makePartner();
    $traveler = User::factory()->traveler()->create();

    $tour = Tour::create([
        'partner_id' => $partner->id,
        'category_id' => $category->id,
        'slug' => 'dbl-cancel-tour-' . uniqid(),
        'location' => 'Florence, Italy',
        'duration_minutes' => 90,
        'duration_label' => '1.5 hours',
        'group_size_min' => 1,
        'group_size_max' => 8,
        'price_amount' => 4000,
        'status' => 'published',
        'cover_image_url' => null,
    ]);

    $booking = createPaidBooking($traveler, $tour);

    $mock = $this->mock(PaymentRecoveryGateway::class);
    $mock->shouldReceive('refundsForCharge')->andReturn([]);
    $mock->shouldReceive('requestRefund')
        ->once()
        ->andReturnUsing(fn (ChargeFacts $capture) => new RefundFacts('re_dbl_123', $capture->id, $capture->paymentIntentId, 10000, 'EUR', 'platform', false, 'succeeded'));

    // First cancellation
    actingAs($traveler)
        ->postJson("/api/public/traveler/bookings/{$booking->reference}/cancel")
        ->assertStatus(200);

    $refundCountBefore = Payment::where('booking_id', $booking->id)->where('type', 'refund')->count();
    $creditCountBefore = FinancialLedgerEntry::where('booking_id', $booking->id)->where('entry_type', 'credit')->count();

    // Second cancellation — per traveler-booking-api.md the endpoint returns
    // 422 "Only confirmed bookings can be cancelled." for an already-cancelled
    // booking. The 422 is thrown BEFORE ProcessRefundAction runs, so no second
    // Stripe call and no duplicate refund/ledger entry — the idempotency that
    // matters (no double refund, no double credit) is preserved.
    actingAs($traveler)
        ->postJson("/api/public/traveler/bookings/{$booking->reference}/cancel")
        ->assertStatus(422);

    expect($booking->fresh()->status)->toBe(Booking::STATUS_CANCELLED);
    expect(Payment::where('booking_id', $booking->id)->where('type', 'refund')->count())->toBe($refundCountBefore);
    expect(FinancialLedgerEntry::where('booking_id', $booking->id)->where('entry_type', 'credit')->count())->toBe($creditCountBefore);
});

it('does not auto-refund when cancelling outside cancellation window', function () {
    $category = Category::firstOrCreate(['slug' => 'no-refund'], ['name' => 'No Refund']);
    $partner = makePartner();
    $traveler = User::factory()->traveler()->create();

    $tour = Tour::create([
        'partner_id' => $partner->id,
        'category_id' => $category->id,
        'slug' => 'no-refund-tour-' . uniqid(),
        'location' => 'Pisa, Italy',
        'duration_minutes' => 120,
        'duration_label' => '2 hours',
        'group_size_min' => 1,
        'group_size_max' => 8,
        'price_amount' => 6000,
        'status' => 'published',
        'cover_image_url' => null,
    ]);

    $booking = Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $traveler->id,
        'tour_id' => $tour->id,
        'tour_date' => now()->addHours(12)->toDateString(),
        'participant_count' => 1,
        'price_per_person' => 6000,
        'total_price' => 6000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_CONFIRMED,
        'idempotency_key' => Str::uuid()->toString(),
        'cancellation_policy' => 'Free cancellation up to 24 hours before the tour start time.',
        'cancellation_window_hours' => 24,
        'locale' => 'en',
        'payment_confirmed_at' => now(),
    ]);

    Payment::create([
        'booking_id' => $booking->id,
        'stripe_payment_intent_id' => 'pi_test_' . uniqid(),
        'type' => 'charge',
        'amount' => 6000,
        'currency' => 'EUR',
        'status' => 'succeeded',
    ]);

    // StripeService mock should NEVER be called since cancellation should be blocked
    $response = actingAs($traveler)
        ->postJson("/api/public/traveler/bookings/{$booking->reference}/cancel");

    $response->assertStatus(409);

    $refund = Payment::where('booking_id', $booking->id)->where('type', 'refund')->first();
    expect($refund)->toBeNull();
});
