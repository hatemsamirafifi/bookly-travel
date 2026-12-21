<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingAuditLog;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Partner\Services\TourDepartureService;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Domains\Reviews\Models\Review;
use App\Models\TourDeparture;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-07 00:30:00 UTC'));
    $this->tour = makeSearchableTour();
    $this->otherTour = makeSearchableTour();
    $this->owner = $this->tour->partner;
    $this->otherOwner = $this->otherTour->partner;
    $this->traveler = User::factory()->traveler()->create(['name' => 'Synthetic Traveler Coast']);
    $this->ownerToken = $this->owner->user->createToken('owner')->plainTextToken;

    $this->newBooking = function (array $fields = []): Booking {
        return Booking::create($fields + [
            'reference' => Booking::generateReference(),
            'traveler_id' => $this->traveler->id,
            'tour_id' => $this->tour->id,
            'accepted_partner_id' => $this->owner->id,
            'tour_date' => '2026-12-06',
            'start_time' => '21:00:00',
            'participant_count' => 3,
            'price_per_person' => 10900,
            'total_price' => 32700,
            'currency' => 'USD',
            'status' => Booking::STATUS_CONFIRMED,
            'departure_snapshot' => [
                'starts_at' => '2026-12-07T02:00:00+00:00', 'local_date' => '2026-12-06',
                'local_time' => '21:00:00', 'timezone' => 'America/New_York',
                'experience_end_date' => '2026-12-07', 'experience_ends_at' => '2026-12-07T06:00:00+00:00',
            ],
        ]);
    };

    $this->own = ($this->newBooking)();
    $this->other = ($this->newBooking)(['tour_id' => $this->otherTour->id, 'accepted_partner_id' => $this->otherOwner->id, 'participant_count' => 82]);
    $this->conflicting = ($this->newBooking)(['accepted_partner_id' => $this->otherOwner->id, 'participant_count' => 42]);

    foreach ([$this->own, $this->other, $this->conflicting] as $booking) {
        BookingAuditLog::create([
            'booking_id' => $booking->id, 'actor_type' => 'partner', 'actor_id' => $this->owner->id,
            'action' => 'mark_completed', 'before_state' => 'confirmed', 'after_state' => 'completed',
            'metadata' => ['internal_diagnostic' => 'synthetic private metadata'],
        ]);
    }
});

function supplierRequest($test, string $method, string $path, ?string $token = null, array $data = [])
{
    app('auth')->forgetGuards();

    return $test->json($method, '/api/partner/' . $path, $data, $token === null ? [] : ['Authorization' => 'Bearer ' . $token]);
}

it('isolates search, filters, pagination, aggregates, detail and audit by purchased and current tenant', function (): void {
    $forged = '&partner_id=' . $this->otherOwner->id;
    supplierRequest($this, 'GET', 'bookings?period=upcoming&search=synthetic%20traveler' . $forged, $this->ownerToken)
        ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('aggregates.by_status.confirmed', 1)
        ->assertJsonPath('data.0.reference', $this->own->reference)
        ->assertJsonPath('data.0.total_price.amount', 32700)
        ->assertJsonMissingPath('data.0.traveler.email')->assertJsonMissingPath('data.0.traveler.phone');

    foreach ([$this->other, $this->conflicting] as $hidden) {
        supplierRequest($this, 'GET', 'bookings?period=all&search=' . $hidden->reference . $forged, $this->ownerToken)
            ->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
        supplierRequest($this, 'GET', 'bookings/' . $hidden->reference . '?partner_id=' . $this->otherOwner->id, $this->ownerToken)
            ->assertNotFound()->assertJsonMissingPath('data.audit');
    }

    supplierRequest($this, 'GET', 'bookings?period=all&tour_id=' . $this->otherTour->id . '&page=2', $this->ownerToken)
        ->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');

    supplierRequest($this, 'GET', 'bookings?period=all&search=%25', $this->ownerToken)
        ->assertOk()->assertJsonPath('meta.total', 0);

    $detail = supplierRequest($this, 'GET', 'bookings/' . $this->own->reference, $this->ownerToken)
        ->assertOk()->assertJsonPath('data.traveler.email', $this->traveler->email)
        ->assertJsonPath('data.departure.timezone', 'America/New_York')
        ->assertJsonPath('data.departure.experience_end_date', '2026-12-07')
        ->assertJsonPath('data.payment_status', null)
        ->assertJsonCount(1, 'data.audit.events')->assertJsonMissingPath('data.audit.events.0.actor_id')
        ->assertJsonMissingPath('data.audit.events.0.metadata')->assertJsonMissingPath('data.payment.stripe_payment_intent_id');
    expect($detail->headers->get('Cache-Control'))->toContain('private', 'no-store');
});

it('isolates the operational dashboard and computes today in the purchased timezone', function (): void {
    ($this->newBooking)([
        'currency' => 'EUR', 'tour_date' => '2026-12-07', 'departure_snapshot' => null,
    ]);
    supplierRequest($this, 'GET', 'action-center?partner_id=' . $this->otherOwner->id, $this->ownerToken)
        ->assertOk()->assertJsonPath('data.bookings.today', 1)
        ->assertJsonPath('data.bookings.upcoming_confirmed', 1)->assertJsonPath('data.bookings.participants', 3)
        ->assertJsonPath('data.bookings.timing_unknown', 1)
        ->assertJsonCount(1, 'data.bookings.departures')
        ->assertJsonPath('data.bookings.departures.0.reference', $this->own->reference)
        ->assertJsonMissingPath('data.bookings.total_revenue')->assertJsonMissingPath('data.account.stripe_account_id');
});

it('warns when owned dates are authored but sales cutoffs make them ineligible', function (): void {
    $this->tour->forceFill(['availability_enabled' => true])->save();
    addTranslation($this->tour);
    TourDeparture::create([
        'tour_id' => $this->tour->id,
        'starts_at' => '2026-12-07T02:00:00+00:00',
        'local_date' => '2026-12-07',
        'local_time' => '03:00:00',
        'timezone' => 'Europe/Rome',
        'booking_cutoff_hours' => 2,
        'status' => TourDeparture::STATUS_ACTIVE,
        'authored_manually' => true,
    ]);

    supplierRequest($this, 'GET', 'action-center', $this->ownerToken)
        ->assertOk()
        ->assertJsonPath('data.products.counts.no_eligible_dates', 1)
        ->assertJsonPath('data.products.counts.missing_schedule', 0)
        ->assertJsonPath('data.products.warnings.0.id', $this->tour->id)
        ->assertJsonMissing(['id' => $this->otherTour->id]);
});

it('limits scoped readers and suppresses contact, name search and audit unless granted', function (): void {
    $token = $this->owner->user->createToken('reader', [
        'partner', PartnerReadAccess::READ_ONLY, PartnerReadAccess::LIST, PartnerReadAccess::DETAIL,
    ])->plainTextToken;

    supplierRequest($this, 'GET', 'bookings?period=all&search=synthetic%20traveler', $token)->assertOk()->assertJsonPath('meta.total', 0);
    supplierRequest($this, 'GET', 'bookings?period=all&search=' . $this->own->reference, $token)->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonMissingPath('data.0.traveler_name');
    supplierRequest($this, 'GET', 'bookings/' . $this->own->reference, $token)
        ->assertOk()->assertJsonPath('data.can_manage', false)->assertJsonPath('data.can_complete', false)
        ->assertJsonMissingPath('data.traveler')->assertJsonMissingPath('data.audit');
    supplierRequest($this, 'GET', 'action-center', $token)->assertForbidden();
    supplierRequest($this, 'GET', 'financial-summary', $token)->assertForbidden();
    supplierRequest($this, 'PATCH', 'bookings/' . $this->own->reference . '/status', $token, ['status' => 'completed'])->assertForbidden();
    supplierRequest($this, 'POST', 'bookings/' . $this->own->reference . '/cancellation-request', $token, ['reason' => 'fixture'])->assertForbidden();
    expect($this->own->refresh()->status)->toBe(Booking::STATUS_CONFIRMED);

    $auditToken = $this->owner->user->createToken('audit-reader', [
        'partner', PartnerReadAccess::READ_ONLY, PartnerReadAccess::DETAIL, PartnerReadAccess::AUDIT,
    ])->plainTextToken;
    supplierRequest($this, 'GET', 'bookings/' . $this->own->reference, $auditToken)
        ->assertOk()->assertJsonCount(1, 'data.audit.events')->assertJsonMissingPath('data.traveler');

    $missingMarker = $this->owner->user->createToken('invalid reader', ['partner', PartnerReadAccess::LIST])->plainTextToken;
    supplierRequest($this, 'GET', 'bookings', $missingMarker)->assertForbidden();

    $dashboardReader = $this->owner->user->createToken('dashboard reader', [
        'partner', PartnerReadAccess::READ_ONLY, PartnerReadAccess::DASHBOARD,
    ])->plainTextToken;
    supplierRequest($this, 'GET', 'action-center', $dashboardReader)
        ->assertOk()->assertJsonPath('data.account.stripe', null)
        ->assertJsonPath('data.navigation.bookings', false)->assertJsonPath('data.navigation.details', false);
});

it('rejects anonymous, travelers, suspended suppliers and revoked credentials on direct API calls', function (): void {
    $traveler = $this->traveler->createToken('traveler', ['partner'])->plainTextToken;
    $revoked = $this->owner->user->createToken('revoked');
    $revoked->accessToken->delete();

    foreach (['action-center', 'bookings', 'bookings/' . $this->own->reference] as $path) {
        supplierRequest($this, 'GET', $path)->assertUnauthorized();
        supplierRequest($this, 'GET', $path, $traveler)->assertNotFound();
        supplierRequest($this, 'GET', $path, $revoked->plainTextToken)->assertUnauthorized();
    }
    $this->owner->update(['is_active' => false, 'onboarding_status' => 'suspended']);
    foreach (['action-center', 'bookings', 'bookings/' . $this->own->reference] as $path) {
        supplierRequest($this, 'GET', $path, $this->ownerToken)->assertForbidden();
    }
});

it('paginates stable historical ties and preserves dates without inferring missing snapshots', function (): void {
    $last = null;
    for ($index = 0; $index < 27; $index++) {
        $last = ($this->newBooking)([
            'tour_date' => '2026-12-02', 'departure_snapshot' => null,
            'start_time' => null, 'status' => Booking::STATUS_NO_SHOW,
        ]);
    }

    $path = 'bookings?period=history&date_from=2026-12-01&date_to=2026-12-03&status=no_show';
    supplierRequest($this, 'GET', $path, $this->ownerToken)
        ->assertOk()->assertJsonCount(25, 'data')->assertJsonPath('meta.total', 27)
        ->assertJsonPath('data.0.reference', $last->reference)->assertJsonPath('data.0.departure', null)
        ->assertJsonPath('data.0.option', null)->assertJsonPath('data.0.tour_time', null);
    supplierRequest($this, 'GET', $path . '&page=2', $this->ownerToken)
        ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 27);
});

it('exposes authoritative confirmation intent and runs within bounded query budgets', function (): void {
    $intent = BookingNotificationIntent::create([
        'deduplication_key' => 'synthetic-confirmation-probe',
        'booking_id' => $this->own->id,
        'purpose' => BookingNotificationIntent::CONFIRMATION,
        'recipient_kind' => BookingNotificationIntent::TRAVELER,
        'recipient_user_id' => $this->traveler->id,
    ]);
    $intent->forceFill(['sent_at' => now()])->save();

    foreach (['bookings?period=all' => 12, 'bookings/' . $this->own->reference => 12, 'action-center' => 18] as $path => $budget) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $started = hrtime(true);
        $response = supplierRequest($this, 'GET', $path, $this->ownerToken)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        expect($count)->toBeLessThanOrEqual($budget);
        if (str_starts_with($path, 'bookings/')) {
            $response->assertJsonPath('data.confirmation.status', 'sent')
                ->assertJsonMissingPath('data.confirmation.recipient_user_id');
        }
        if (getenv('BOOKLY_QUERY_PROBE')) {
            fwrite(STDERR, sprintf("%s %d queries %d bytes %.1f ms\n", $path, $count, strlen($response->getContent()), (hrtime(true) - $started) / 1e6));
        }
    }
});

it('keeps manual dashboard availability in parity with public scheduling cutoffs and local dates', function (): void {
    $tour = $this->tour;
    $tour->forceFill(['availability_enabled' => true])->save();
    $zone = 'America/New_York';
    $date = TourDeparture::create([
        'tour_id' => $tour->id,
        'starts_at' => '2026-12-07T01:30:00+00:00',
        'local_date' => '2026-12-06',
        'local_time' => '20:30:00',
        'timezone' => $zone,
        'booking_cutoff_hours' => 0,
        'status' => TourDeparture::STATUS_ACTIVE,
        'authored_manually' => true,
    ]);

    $schedules = app(TourDepartureService::class);
    $withSchedule = fn () => $tour->fresh(['options', 'availabilityRules', 'availabilityExceptions', 'scheduleDepartureProjection']);

    expect($schedules->hasProjectedDate($withSchedule(), 90))->toBeTrue()
        ->and($schedules->projectedDates($withSchedule(), 90, 1))->toBe(['2026-12-06']);

    $date->update(['booking_cutoff_hours' => 1]);
    expect($schedules->hasProjectedDate($withSchedule(), 90))->toBeFalse()
        ->and($schedules->projectedDates($withSchedule(), 90, 1))->toBe([]);
});

it('reports ended schedules and missing required content as tenant-scoped advisory issues', function (): void {
    $this->tour->forceFill(['availability_enabled' => true])->save();
    TourDeparture::create([
        'tour_id' => $this->tour->id,
        'starts_at' => '2026-12-05T13:00:00+00:00',
        'local_date' => '2026-12-05',
        'local_time' => '14:00:00',
        'timezone' => 'Europe/Rome',
        'status' => TourDeparture::STATUS_ACTIVE,
        'authored_manually' => true,
    ]);
    supplierRequest($this, 'GET', 'action-center', $this->ownerToken)->assertOk()
        ->assertJsonPath('data.products.counts.ended_schedule', 1)
        ->assertJsonPath('data.products.counts.content_incomplete', 1)
        ->assertJsonPath('data.products.warnings.0.id', $this->tour->id)
        ->assertJsonMissing(['id' => $this->otherTour->id]);
    expect($this->tour->fresh()->status)->toBe('published')
        ->and($this->tour->fresh()->acceptsNewBookings())->toBeTrue();
});

it('counts unanswered visible reviews for authorized responders without exposing review records', function (): void {
    foreach ([[$this->own, 'visible'], [$this->other, 'visible'], [$this->conflicting, 'hidden']] as [$booking, $status]) {
        Review::create([
            'booking_id' => $booking->id,
            'tour_id' => $booking->tour_id,
            'traveler_id' => $booking->traveler_id,
            'rating' => 3,
            'comment' => 'Synthetic review text',
            'status' => $status,
            'locale' => 'en',
        ]);
    }
    supplierRequest($this, 'GET', 'action-center', $this->ownerToken)->assertOk()
        ->assertJsonPath('data.reviews.unanswered_visible_count', 1)
        ->assertDontSee('Synthetic review text');

    $reader = $this->owner->user->createToken('dashboard reader', [
        'partner', PartnerReadAccess::READ_ONLY, PartnerReadAccess::DASHBOARD,
    ])->plainTextToken;
    supplierRequest($this, 'GET', 'action-center', $reader)->assertOk()->assertJsonPath('data.reviews', null);
    $this->owner->user->update(['status' => 'suspended']);
    supplierRequest($this, 'GET', 'action-center', $this->ownerToken)->assertForbidden();
});
