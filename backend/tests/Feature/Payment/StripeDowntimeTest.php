<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Payment\Actions\CreatePaymentIntentAction;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentIntentRequest;
use App\Domains\Payment\Services\StripeService;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.stripe.secret' => 'sk_test_placeholder']);
    config(['services.stripe.key' => 'pk_test_placeholder']);
});

function makeDowntimeTour(string $slugSuffix, int $price = 6000): Tour
{
    $category = Category::firstOrCreate(['slug' => 'down-' . $slugSuffix], ['name' => 'Down ' . $slugSuffix]);
    $partner = makePartner();

    $tour = Tour::forceCreate([
        'partner_id' => $partner->id,
        'category_id' => $category->id,
        'slug' => 'down-' . $slugSuffix . '-' . uniqid(),
        'location' => 'Turin, Italy',
        'duration_minutes' => 120,
        'duration_label' => '2 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => $price,
        'status' => 'published',
        'availability_enabled' => true,
        'cover_image_url' => null,
    ]);
    addAvailabilityRule($tour);

    return $tour;
}

function makeBookingFor(Tour $tour): Booking
{
    $traveler = User::factory()->traveler()->create();

    return Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $traveler->id,
        'tour_id' => $tour->id,
        'tour_date' => now()->addDays(7)->toDateString(),
        'participant_count' => 1,
        'price_per_person' => $tour->price_amount,
        'total_price' => $tour->price_amount,
        'currency' => 'EUR',
        'status' => Booking::STATUS_PENDING_PAYMENT,
        'idempotency_key' => Str::uuid()->toString(),
        'locale' => 'en',
        'pending_expires_at' => now()->addMinutes(15),
    ]);
}

it('keeps the original pending deadline and retries the identical durable request after a provider failure', function () {
    $tour = makeDowntimeTour('fail');
    $traveler = User::factory()->traveler()->create();
    $key = Str::uuid()->toString();
    $attempts = [];

    $this->mock(StripeService::class)
        ->shouldReceive('createPaymentIntent')
        ->twice()
        ->andReturnUsing(function (...$parameters) use (&$attempts): string {
            $attempts[] = $parameters;
            if (count($attempts) === 1) {
                throw new RuntimeException('stripe unavailable');
            }

            return 'pi_durable_retry_secret_synthetic';
        });

    Log::spy();

    $body = ['tour_slug' => $tour->slug, 'tour_date' => now()->addDays(14)->toDateString(), 'participant_count' => 2, 'locale' => 'en'];
    $response = actingAs($traveler)->withHeader('Idempotency-Key', $key)->postJson('/api/public/bookings', $body);

    $response->assertStatus(503);

    $booking = Booking::where('tour_id', $tour->id)->first();
    expect($booking)->not->toBeNull();
    expect($booking->status)->toBe(Booking::STATUS_PENDING_PAYMENT);
    expect($booking->payments()->count())->toBe(0);
    $deadline = $booking->pending_expires_at;
    expect(PaymentIntentRequest::query()->where('booking_id', $booking->id)->firstOrFail()->resolved_at)->toBeNull();

    actingAs($traveler)->withHeader('Idempotency-Key', $key)->postJson('/api/public/bookings', $body)
        ->assertOk()->assertJsonPath('data.reference', $booking->reference);
    expect($attempts[0])->toBe($attempts[1])
        ->and($booking->fresh()->pending_expires_at->equalTo($deadline))->toBeTrue()
        ->and($booking->payments()->count())->toBe(1);
    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $ctx) {
        return $message === 'PaymentIntent initialization requires recovery' && ! array_key_exists('error', $ctx);
    })->once();
});

it('idempotency retry returns existing booking with stored client_secret, no new PaymentIntent', function () {
    $tour = makeDowntimeTour('idem', 8000);
    $traveler = User::factory()->traveler()->create();

    $idempotencyKey = Str::uuid()->toString();

    // First request: create the PaymentIntent once and store its client_secret.
    $this->mock(StripeService::class)
        ->shouldReceive('createPaymentIntent')
        ->once()
        ->with(8000, 'EUR', Mockery::any(), null, null, Mockery::any())
        ->andReturn('pi_idem_123_secret_xyz');

    $first = actingAs($traveler)
        ->withHeader('Idempotency-Key', $idempotencyKey)
        ->postJson('/api/public/bookings', [
            'tour_slug' => $tour->slug,
            'tour_date' => now()->addDays(14)->toDateString(),
            'participant_count' => 1,
            'locale' => 'en',
            'page_load_price' => 8000,
        ]);

    $first->assertStatus(201)
        ->assertJsonPath('payment.client_secret', 'pi_idem_123_secret_xyz');

    $bookingCount = Booking::where('idempotency_key', $idempotencyKey)->count();

    // Retry: same idempotency key. The stored client_secret is reused — Stripe
    // is NOT called again, and no duplicate booking or PaymentIntent is created.
    $second = actingAs($traveler)
        ->withHeader('Idempotency-Key', $idempotencyKey)
        ->postJson('/api/public/bookings', [
            'tour_slug' => $tour->slug,
            'tour_date' => now()->addDays(14)->toDateString(),
            'participant_count' => 1,
            'locale' => 'en',
            'page_load_price' => 8000,
        ]);

    $second->assertStatus(200)
        ->assertJsonPath('payment.client_secret', 'pi_idem_123_secret_xyz');
    expect($second->json('data.reference'))->toBe($first->json('data.reference'));
    expect(Booking::where('idempotency_key', $idempotencyKey)->count())->toBe($bookingCount);
    expect(Payment::where('type', 'charge')->count())->toBe(1);
});

it('preserves the concurrent winner and the durable request when the provider identity is already bound elsewhere', function () {
    $tour = makeDowntimeTour('orphan', 7000);
    $booking = makeBookingFor($tour);

    $other = makeBookingFor($tour);
    Payment::create([
        'booking_id' => $other->id,
        'stripe_payment_intent_id' => 'pi_orphan_1',
        'type' => 'charge',
        'amount' => 7000,
        'currency' => 'EUR',
        'status' => 'pending',
    ]);

    $stripe = $this->mock(StripeService::class);
    $stripe->shouldReceive('createPaymentIntent')
        ->once()
        ->andReturn('pi_orphan_1_secret_abc');
    $stripe->shouldNotReceive('cancelPaymentIntent');

    expect(fn () => app(CreatePaymentIntentAction::class)->execute($booking))
        ->toThrow(Exception::class);

    expect(Payment::where('booking_id', $booking->id)->count())->toBe(0)
        ->and(Payment::where('booking_id', $other->id)->value('stripe_payment_intent_id'))->toBe('pi_orphan_1')
        ->and(PaymentIntentRequest::where('booking_id', $booking->id)->firstOrFail()->resolved_at)->toBeNull();
});
