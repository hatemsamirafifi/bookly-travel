<?php

use App\Domains\Admin\Requests\TransitionBookingStatusRequest;
use App\Domains\Booking\Actions\TransitionBookingStatusAction;
use App\Domains\Booking\Models\Booking;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->category = Category::firstOrCreate(['slug' => 'wine-food'], ['name' => 'Wine & Food']);
    $this->partner = makePartner();
    $this->otherPartner = makePartner();
    $this->traveler = User::factory()->traveler()->create();

    $this->tour = Tour::create([
        'partner_id' => $this->partner->id,
        'category_id' => $this->category->id,
        'slug' => 'partner-test-tour-' . uniqid(),
        'location' => 'Florence, Italy',
        'duration_minutes' => 300,
        'duration_label' => '5 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 8900,
        'status' => 'published',
        'cover_image_url' => 'https://cdn.bookly.com/tours/42/cover.jpg',
    ]);

    $this->token = $this->partner->user->createToken('test')->plainTextToken;

    $this->booking = Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $this->traveler->id,
        'tour_id' => $this->tour->id,
        'tour_date' => now()->toDateString(),
        'participant_count' => 2,
        'price_per_person' => 8900,
        'total_price' => 17800,
        'currency' => 'EUR',
        'status' => 'confirmed',
        'idempotency_key' => Str::uuid()->toString(),
        'locale' => 'en',
    ]);
});

it('partner sees only own tour bookings', function () {
    $otherTour = Tour::create([
        'partner_id' => $this->otherPartner->id,
        'category_id' => $this->category->id,
        'slug' => 'partner-other-tour-' . uniqid(),
        'location' => 'Rome, Italy',
        'duration_minutes' => 120,
        'duration_label' => '2 hours',
        'group_size_min' => 1,
        'group_size_max' => 5,
        'price_amount' => 5000,
        'status' => 'published',
        'cover_image_url' => null,
    ]);

    Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $this->traveler->id,
        'tour_id' => $otherTour->id,
        'tour_date' => '2026-08-01',
        'participant_count' => 1,
        'price_per_person' => 5000,
        'total_price' => 5000,
        'currency' => 'EUR',
        'status' => 'confirmed',
        'idempotency_key' => Str::uuid()->toString(),
        'locale' => 'en',
    ]);

    $response = getJson('/api/partner/bookings', [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(200)
        ->assertJsonCount(1, 'data');

    expect($response->json('data')[0]['tour']['slug'])->toBe($this->tour->slug);
});

it('includes aggregates in response', function () {
    $response = getJson('/api/partner/bookings', [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data',
            'aggregates' => ['total_bookings', 'by_status', 'by_tour'],
            'meta',
        ]);
});

it('transitions booking to completed on past date', function () {
    $booking = $this->booking;
    $booking->update(['tour_date' => now()->subDay()->toDateString()]);

    $response = patchJson('/api/partner/bookings/' . $booking->reference . '/status', [
        'status' => 'completed',
    ], [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.previous_status', 'confirmed');
});

it('returns 409 for future date transition', function () {
    $this->booking->update(['tour_date' => now()->addDays(10)->toDateString()]);

    $response = patchJson('/api/partner/bookings/' . $this->booking->reference . '/status', [
        'status' => 'completed',
    ], [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(409);
});

it('returns 403 for another partner tour', function () {
    $this->tour->update(['partner_id' => $this->otherPartner->id]);

    $response = patchJson('/api/partner/bookings/' . $this->booking->reference . '/status', [
        'status' => 'completed',
    ], [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(403);
});

it('creates audit entry on status transition', function () {
    $this->booking->update(['tour_date' => now()->subDay()->toDateString()]);

    patchJson('/api/partner/bookings/' . $this->booking->reference . '/status', [
        'status' => 'completed',
    ], [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $this->assertDatabaseHas('booking_audit_logs', [
        'booking_id' => $this->booking->id,
        'actor_type' => 'partner',
        'action' => 'completed',
        'before_state' => 'confirmed',
        'after_state' => 'completed',
    ]);
});

// A6 (D05): new no_show attendance marks are retired — every partner write
// path answers 422 and the booking stays confirmed. On the day-of the tour
// the date-passed guard would also have rejected the mark (previously 409);
// the retirement validation now short-circuits both cases identically.
it('returns 422 for no_show on the day of the tour', function () {
    // beforeEach sets tour_date to today — the tour date has not fully passed.
    $response = patchJson('/api/partner/bookings/' . $this->booking->reference . '/status', [
        'status' => 'no_show',
    ], [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(422);

    expect($this->booking->fresh()->status)->toBe('confirmed');
});

// A6 (D05): no_show can no longer be recorded once the tour date has passed
// either — the partner status vocabulary is narrowed to 'completed'.
it('returns 422 for no_show after the tour date has passed', function () {
    $this->booking->update(['tour_date' => now()->subDay()->toDateString()]);

    $response = patchJson('/api/partner/bookings/' . $this->booking->reference . '/status', [
        'status' => 'no_show',
    ], [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(422);

    expect($this->booking->fresh()->status)->toBe('confirmed');
});

// A6: retirement fences — the central transition guard, the partner action
// allow-list and the Filament table are wired so no new no_show mark can be
// written anywhere, while historical reads stay fully intact.
it('rejects no_show through the partner action allow-list and keeps historical filter reads', function () {
    $this->booking->update(['tour_date' => now()->subDay()->toDateString()]);

    // Direct partner-domain action call: no_show is out of the allow-list.
    expect(fn () => app(TransitionBookingStatusAction::class)
        ->execute($this->booking->reference, $this->partner->user, Booking::STATUS_NO_SHOW))
        ->toThrow(UnprocessableEntityHttpException::class);

    expect($this->booking->fresh()->status)->toBe('confirmed');

    // No audit row was written for the denied transition.
    $this->assertDatabaseMissing('booking_audit_logs', [
        'booking_id' => $this->booking->id,
        'action' => 'no_show',
    ]);

    // Historical no_show rows keep rendering/counts (read surfaces preserved).
    $tourDate = now()->subWeek()->toDateString();

    $historical = Booking::create([
        'reference' => 'BKO-NOHIST',
        'traveler_id' => $this->traveler->id,
        'tour_id' => $this->tour->id,
        'tour_date' => $tourDate,
        'participant_count' => 1,
        'price_per_person' => 8900,
        'total_price' => 8900,
        'currency' => 'EUR',
        'status' => 'no_show',
        'idempotency_key' => (string) Str::uuid(),
        'locale' => 'en',
    ]);

    // The default list window is tour_date >= today, so the historical filter
    // needs an explicit date_from equal to the historical tour_date.
    getJson('/api/partner/bookings?status=no_show&date_from=' . $tourDate, [
        'Authorization' => 'Bearer ' . $this->token,
    ])
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.reference', 'BKO-NOHIST');

    expect($historical->fresh()->status)->toBe('no_show');
});

it('denies no_show through the row-locked central guard while admin request vocabulary is intact', function () {
    // The admin write path stays fenced by Booking::canTransitionTo.
    expect($this->booking->canTransitionTo(Booking::STATUS_NO_SHOW))->toBeFalse()
        ->and($this->booking->canTransitionTo(Booking::STATUS_COMPLETED))->toBeTrue()
        ->and($this->booking->canTransitionTo(Booking::STATUS_CANCELLED))->toBeTrue()
        ->and($this->booking->canTransitionTo(Booking::STATUS_CANCELLATION_REQUESTED))->toBeTrue();

    // The admin action re-reads under a row lock and aborts 422.
    try {
        app(App\Domains\Admin\Actions\TransitionBookingStatusAction::class)
            ->execute($this->partner->user, $this->booking, Booking::STATUS_NO_SHOW);
        $this->fail('Expected the central transition guard to abort with 422.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(422);
    }

    expect($this->booking->fresh()->status)->toBe('confirmed');

    // The admin request vocabulary is deliberately unchanged — the guard,
    // not the validation, denies the write (no false-positive on vocabulary).
    $rules = (new TransitionBookingStatusRequest)->rules();
    $vocabulary = implode(',', $rules['target_status']);
    expect($vocabulary)->toContain('no_show');
});

it('keeps no_show visible for reads while the dead Filament mark_no_show action is gone (A6)', function () {
    $resource = file_get_contents(base_path('app/Filament/Resources/BookingResource.php'));

    // The Filament table no longer carries the mark_no_show action.
    expect($resource)->not->toContain("'mark_no_show'");

    // Historical reads preserved: badge color, filter option, infolist entry.
    expect($resource)->toContain("'secondary' => 'no_show'")
        ->and($resource)->toContain("'no_show' => 'No Show'")
        ->and($resource)->toContain("'no_show' => 'gray'");

    // The model constant stays (single source of truth for historical data).
    expect(Booking::STATUS_NO_SHOW)->toBe('no_show');
});

// F10: the partner booking list resolves the tour title by the booking locale.
it('resolves the tour title in the partner booking list', function () {
    addTranslation($this->tour, 'en', 'Tuscany Wine Tasting');
    addTranslation($this->tour, 'it', 'Degustazione Vino Toscano');

    $this->booking->update(['locale' => 'it']);

    $response = getJson('/api/partner/bookings', [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('data.0.tour.title', 'Degustazione Vino Toscano');
});
