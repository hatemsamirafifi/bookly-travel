<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Payment\Models\FinancialEffect;
use App\Domains\Payment\Services\StripeService;
use App\Models\Category;
use App\Models\Tour;
use App\Models\TourOption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

if (! function_exists('makeBookingOptionFixture')) {
    /**
     * Create a real tour option scoped to $tour. Defaults describe a 09:00
     * departure with Arabic-capable guiding; pass overrides for price, time,
     * capacity, weekday allow-list or lifecycle status.
     */
    function makeBookingOptionFixture(Tour $tour, array $overrides = []): TourOption
    {
        return TourOption::create(array_merge([
            'tour_id' => $tour->id,
            'title' => 'Standard departure',
            'pickup_instructions' => 'Meet the guide at the fountain 15 minutes early.',
            'guide_languages' => ['en'],
            'price_amount' => 5900,
            'group_size_max' => 6,
            'start_time' => '09:00:00',
            'weekdays' => null,
            'status' => TourOption::STATUS_ACTIVE,
        ], $overrides));
    }
}

if (! function_exists('postBookingRequest')) {
    function postBookingRequest(Tour $tour, User $traveler, array $payload = [], ?string $key = null): TestResponse
    {
        return postJson('/api/public/bookings', array_merge([
            'tour_slug' => $tour->slug,
            'tour_date' => '2026-06-15',
            'participant_count' => 2,
            'locale' => 'en',
        ], $payload), [
            'Authorization' => 'Bearer ' . $traveler->createToken('test')->plainTextToken,
            'Idempotency-Key' => $key ?? Str::uuid()->toString(),
        ]);
    }
}

beforeEach(function () {
    Carbon::setTestNow('2026-06-01 00:00:00');

    $this->category = Category::firstOrCreate(['slug' => 'wine-food'], ['name' => 'Wine & Food']);
    $this->traveler = User::factory()->traveler()->create();
    $this->tour = Tour::forceCreate([
        'partner_id' => makePartner()->id,
        'category_id' => $this->category->id,
        'slug' => 'options-test-tour-' . uniqid(),
        'location' => 'Florence, Italy',
        'duration_minutes' => 300,
        'duration_label' => '5 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 8900,
        'status' => 'published',
        'availability_enabled' => true,
        'cover_image_url' => 'https://cdn.bookly.com/tours/42/cover.jpg',
    ]);
    addAvailabilityRule($this->tour); // operates every day, 09:00 start
    addTranslation($this->tour, 'en', 'Tuscany Wine Tasting');

    // Booking creation calls Stripe; fake it and hand out a unique intent per
    // call so several bookings can be created inside one test.
    $this->mock(StripeService::class)
        ->shouldReceive('createPaymentIntent')
        ->andReturnUsing(fn () => 'pi_' . Str::random(12) . '_secret_' . Str::random(12));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('books each option with its own price, start time and Arabic guide', function () {
    $morning = makeBookingOptionFixture($this->tour, [
        'title' => 'Morning small group',
        'pickup_instructions' => 'Pickup at Piazza della Signoria at 08:40.',
        'guide_languages' => ['ar', 'en'],
        'price_amount' => 5900,
        'start_time' => '09:00:00',
        'group_size_max' => 6,
    ]);

    $sunset = makeBookingOptionFixture($this->tour, [
        'title' => 'Sunset departure',
        'pickup_instructions' => 'Pickup at the Duomo steps at 13:45.',
        'guide_languages' => ['it'],
        'price_amount' => 7900,
        'start_time' => '14:00:00',
        'group_size_max' => 4,
    ]);

    postBookingRequest($this->tour, $this->traveler, [
        'tour_option_id' => $morning->id,
        'participant_count' => 2,
    ])
        ->assertStatus(201)
        ->assertJsonPath('data.pricing.price_per_person.amount', 5900)
        ->assertJsonPath('data.pricing.total.amount', 11800);

    postBookingRequest($this->tour, $this->traveler, [
        'tour_option_id' => $sunset->id,
        'participant_count' => 1,
    ])
        ->assertStatus(201)
        ->assertJsonPath('data.pricing.price_per_person.amount', 7900)
        ->assertJsonPath('data.pricing.total.amount', 7900);

    assertDatabaseHas('bookings', [
        'tour_id' => $this->tour->id,
        'tour_option_id' => $morning->id,
        'start_time' => '09:00:00',
        'price_per_person' => 5900,
        'total_price' => 11800,
        'tour_option_title' => 'Morning small group',
        'tour_option_pickup_instructions' => 'Pickup at Piazza della Signoria at 08:40.',
    ]);

    assertDatabaseHas('bookings', [
        'tour_id' => $this->tour->id,
        'tour_option_id' => $sunset->id,
        'start_time' => '14:00:00',
        'price_per_person' => 7900,
        'total_price' => 7900,
        'tour_option_title' => 'Sunset departure',
    ]);

    expect($morning->fresh()->guideLanguages())->toBe(['ar', 'en']);
});

it('keeps the booked snapshot after the option is renamed and retired', function () {
    $option = makeBookingOptionFixture($this->tour, [
        'title' => 'Original title',
        'pickup_instructions' => 'Original pickup point',
    ]);

    postBookingRequest($this->tour, $this->traveler, ['tour_option_id' => $option->id])->assertStatus(201);

    $option->update([
        'title' => 'Renamed title',
        'pickup_instructions' => 'Renamed pickup point',
        'status' => TourOption::STATUS_RETIRED,
        'retired_at' => now(),
    ]);

    $booking = Booking::where('tour_option_id', $option->id)->firstOrFail();

    expect($booking->tour_option_title)->toBe('Original title')
        ->and($booking->tour_option_pickup_instructions)->toBe('Original pickup point')
        ->and($booking->tourOption?->id)->toBe($option->id);

    // A retired option can no longer be selected for a new booking.
    postBookingRequest($this->tour, $this->traveler, ['tour_option_id' => $option->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['tour_option_id']);

    expect(Booking::count())->toBe(1);
});

it('requires an option once the tour exposes active options', function () {
    makeBookingOptionFixture($this->tour);

    postBookingRequest($this->tour, $this->traveler)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['tour_option_id']);

    expect(Booking::count())->toBe(0);
});

it('rejects forged and foreign option ids', function () {
    makeBookingOptionFixture($this->tour);

    $otherTour = Tour::forceCreate([
        'partner_id' => makePartner()->id,
        'category_id' => $this->category->id,
        'slug' => 'options-test-other-tour-' . uniqid(),
        'location' => 'Rome, Italy',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 4900,
        'status' => 'published',
        'availability_enabled' => true,
    ]);
    addAvailabilityRule($otherTour);
    $foreign = makeBookingOptionFixture($otherTour);

    // Forged: no such option.
    postBookingRequest($this->tour, $this->traveler, ['tour_option_id' => 999999])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['tour_option_id']);

    // Foreign: a real option, but it belongs to another tour.
    postBookingRequest($this->tour, $this->traveler, ['tour_option_id' => $foreign->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['tour_option_id']);

    expect(Booking::count())->toBe(0);
});

it('intersects the option weekdays with the tour operating dates', function () {
    // Tour operates every day (beforeEach rule); the option runs Mondays only.
    $mondayOnly = makeBookingOptionFixture($this->tour, ['weekdays' => [1]]);

    // 2026-06-15 is a Monday → the intersection allows it.
    postBookingRequest($this->tour, $this->traveler, [
        'tour_option_id' => $mondayOnly->id,
        'tour_date' => '2026-06-15',
    ])->assertStatus(201);

    // 2026-06-16 is a Tuesday the tour operates on, but the option does not.
    postBookingRequest($this->tour, $this->traveler, [
        'tour_option_id' => $mondayOnly->id,
        'tour_date' => '2026-06-16',
    ])
        ->assertConflict()
        ->assertJsonPath('message', 'SCHEDULE_UNAVAILABLE');

    expect(Booking::count())->toBe(1);
});

it('enforces the party size of each option across independent bookings', function () {
    $small = makeBookingOptionFixture($this->tour, ['title' => 'Small group', 'group_size_max' => 2]);
    $other = makeBookingOptionFixture($this->tour, ['title' => 'Second departure', 'group_size_max' => 2]);

    postBookingRequest($this->tour, $this->traveler, [
        'tour_option_id' => $small->id,
        'participant_count' => 2,
    ])->assertStatus(201);

    // The same option and date accept another independent private booking.
    postBookingRequest($this->tour, $this->traveler, [
        'tour_option_id' => $small->id,
        'participant_count' => 1,
    ])->assertStatus(201);

    // The other option is independently bookable.
    postBookingRequest($this->tour, $this->traveler, [
        'tour_option_id' => $other->id,
        'participant_count' => 1,
    ])->assertStatus(201);

    // The party maximum still applies to each individual booking.
    postBookingRequest($this->tour, $this->traveler, [
        'tour_option_id' => $other->id,
        'participant_count' => 3,
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['participant_count']);

    expect(Booking::count())->toBe(3);
});

it('keeps option-less booking behavior for tours without options', function () {
    postBookingRequest($this->tour, $this->traveler, ['participant_count' => 2])
        ->assertStatus(201)
        ->assertJsonPath('data.pricing.price_per_person.amount', 8900);

    assertDatabaseHas('bookings', [
        'tour_id' => $this->tour->id,
        'tour_option_id' => null,
        'tour_option_title' => null,
        'tour_option_pickup_instructions' => null,
        'start_time' => '09:00:00',
        'price_per_person' => 8900,
    ]);
});

it('replays the same booking for the same traveler and option', function () {
    $option = makeBookingOptionFixture($this->tour);
    $key = Str::uuid()->toString();

    $first = postBookingRequest($this->tour, $this->traveler, ['tour_option_id' => $option->id], $key)
        ->assertStatus(201);
    $second = postBookingRequest($this->tour, $this->traveler, ['tour_option_id' => $option->id], $key)
        ->assertStatus(200);

    $second->assertJsonPath('data.reference', $first->json('data.reference'));

    expect(Booking::count())->toBe(1);
});

it('never discloses another traveler booking on a replayed idempotency key', function () {
    $option = makeBookingOptionFixture($this->tour);
    $key = Str::uuid()->toString();

    postBookingRequest($this->tour, $this->traveler, ['tour_option_id' => $option->id], $key)
        ->assertStatus(201);

    $intruder = User::factory()->traveler()->create();
    app('auth')->forgetGuards();
    $response = postBookingRequest($this->tour, $intruder, ['tour_option_id' => $option->id], $key);

    $response->assertStatus(409);

    expect($response->json('data'))->toBeNull()
        ->and($response->json('payment'))->toBeNull()
        ->and((string) $response->json('message'))->not->toContain('BKO-');

    expect(Booking::count())->toBe(1);
});

it('captures purchased meeting details before payment and protects them across catalog changes and lifecycle writes', function () {
    $content = $this->tour->sourceTranslation();
    $content->update(['meeting_point' => 'South gate, Via Roma at 08:45', 'important_information' => ['Bring photo ID.']]);
    $option = makeBookingOptionFixture($this->tour, ['pickup_instructions' => 'Pickup at the west entrance.']);
    $payload = ['tour_option_id' => $option->id, 'locale' => 'it'];
    $key = Str::uuid()->toString();

    $first = postBookingRequest($this->tour, $this->traveler, $payload, $key)->assertCreated();
    $reference = $first->json('data.reference');
    $booking = Booking::whereReference($reference)->firstOrFail();
    $original = $booking->only(['departure_snapshot', 'pricing_snapshot', 'price_per_person', 'total_price', 'currency',
        'pending_expires_at', 'tour_departure_id', 'tour_option_id', 'participant_count', 'stripe_payment_intent_id']);
    $owner = $this->tour->partner->user->createToken('owner')->plainTextToken;
    $traveler = $this->traveler->createToken('traveler')->plainTextToken;
    $read = function (string $route, string $token) use ($reference) {
        app('auth')->forgetGuards();

        return $this->getJson($route . '/' . $reference, ['Authorization' => 'Bearer ' . $token]);
    };

    $content->update(['meeting_point' => 'Newly published east gate', 'important_information' => ['Bring a voucher-free ID card.']]);
    $option->update(['pickup_instructions' => 'New pickup location.']);

    $travelerDetail = '/api/public/traveler/bookings';
    $partnerDetail = '/api/partner/bookings';
    $read($travelerDetail, $traveler)->assertOk()
        ->assertJsonPath('data.meeting.meeting_point', 'South gate, Via Roma at 08:45')
        ->assertJsonPath('data.meeting.content_locale', 'en')
        ->assertJsonPath('data.meeting.instructions.0', 'Bring photo ID.')
        ->assertJsonPath('data.meeting.timezone', 'UTC')
        ->assertJsonMissingPath('data.departure.meeting');
    $read($partnerDetail, $owner)->assertOk()
        ->assertJsonPath('data.meeting.pickup_instructions', 'Pickup at the west entrance.')
        ->assertJsonMissingPath('data.departure.meeting');
    app('auth')->forgetGuards();
    postBookingRequest($this->tour, $this->traveler, $payload, $key)
        ->assertSuccessful()->assertJsonPath('data.reference', $reference);
    expect($booking->refresh()->status)->toBe(Booking::STATUS_PENDING_PAYMENT);

    app('auth')->forgetGuards();
    $second = postBookingRequest($this->tour, $this->traveler, $payload)->assertCreated();
    $later = Booking::whereReference($second->json('data.reference'))->firstOrFail();
    expect($later->purchasedMeeting()['meeting_point'])->toBe('Newly published east gate')
        ->and($later->purchasedMeeting()['pickup_instructions'])->toBe('New pickup location.');

    $booking->update(['status' => Booking::STATUS_CONFIRMED]);
    $read($partnerDetail, $owner)->assertOk()->assertJsonPath('data.meeting.meeting_point', 'South gate, Via Roma at 08:45');
    expect(fn () => $booking->update(['tour_option_pickup_instructions' => 'Forged pickup']))->toThrow(LogicException::class);
    $booking->refresh();
    expect(fn () => $booking->update(['departure_snapshot' => null]))->toThrow(LogicException::class);
    $booking->refresh();
    app('auth')->forgetGuards();
    $this->patchJson($partnerDetail . '/' . $reference . '/meeting', ['meeting_point' => 'Forged'], ['Authorization' => 'Bearer ' . $owner])
        ->assertNotFound();
    app('auth')->forgetGuards();
    $read($partnerDetail, makePartner()->user->createToken('neighbor')->plainTextToken)->assertNotFound();
    $read($travelerDetail, User::factory()->traveler()->create()->createToken('neighbor')->plainTextToken)->assertForbidden();
    app('auth')->forgetGuards();
    $this->getJson($travelerDetail . '/' . $reference)->assertUnauthorized();

    $effectsBefore = FinancialEffect::count();
    $notificationsBefore = BookingNotificationIntent::count();
    Carbon::setTestNow('2026-06-16 00:00:00');
    $completionToken = $this->tour->partner->user->createToken('completion witness')->plainTextToken;
    app('auth')->forgetGuards();
    $this->patchJson($partnerDetail . '/' . $reference . '/status', [
        'status' => 'completed',
        'departure_snapshot' => ['meeting' => ['meeting_point' => 'Forged through completion']],
        'tour_option_pickup_instructions' => 'Forged through completion',
    ], ['Authorization' => 'Bearer ' . $completionToken])->assertOk();

    expect(FinancialEffect::count())->toBe($effectsBefore)
        ->and(BookingNotificationIntent::count())->toBe($notificationsBefore);
    expect($booking->refresh()->only(array_keys($original)))->toEqual($original)
        ->and($this->tour->refresh()->availability_enabled)->toBeTrue();
});

it('keeps missing historical logistics null and prevents list leakage of the new snapshot', function () {
    $booking = Booking::create([
        'reference' => Booking::generateReference(), 'tour_id' => $this->tour->id,
        'traveler_id' => $this->traveler->id, 'tour_date' => '2026-06-15',
        'participant_count' => 2, 'price_per_person' => 8900, 'total_price' => 17800, 'currency' => 'EUR', 'status' => 'confirmed',
    ]);
    $this->tour->sourceTranslation()->update(['meeting_point' => 'Current tour location']);
    $token = $this->traveler->createToken('test')->plainTextToken;
    $this->getJson('/api/public/traveler/bookings/' . $booking->reference, ['Authorization' => 'Bearer ' . $token])
        ->assertOk()->assertJsonPath('data.meeting', null)->assertJsonMissing(['meeting_point' => 'Current tour location']);
    $this->getJson('/api/public/traveler/bookings', ['Authorization' => 'Bearer ' . $token])
        ->assertOk()->assertJsonMissingPath('data.0.meeting');
});
