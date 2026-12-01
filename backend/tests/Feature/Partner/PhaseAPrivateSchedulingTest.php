<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Services\TourDepartureService;
use App\Domains\Payment\Models\Payment;
use App\Models\Tour;
use App\Models\TourDeparture;
use App\Models\TourOption;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-01 08:00:00', 'UTC'));
    config(['services.payment.gateway' => 'deterministic']);
    Mail::fake();
    $this->tour = makeSearchableTour(slug: 'phase-a-private-date', available: null);
    $this->partner = $this->tour->partnerRecord;
    addTranslation($this->tour, 'en', 'Private Date');
    $this->schedule = app(TourDepartureService::class);
});

function phaseAEnableSales($test): void
{
    Sanctum::actingAs($test->partner->user, ['partner']);
    $test->putJson("/api/partner/tours/{$test->tour->id}/availability", ['availability_enabled' => true])
        ->assertOk()->assertJsonPath('data.availability_enabled', true);
}

function phaseABooking($test, User $traveler, ?string $key = null, ?int $departureId = null)
{
    Sanctum::actingAs($traveler, ['traveler']);

    return $test->postJson('/api/public/bookings', [
        'tour_slug' => $test->tour->slug,
        'tour_date' => '2026-12-08',
        'tour_departure_id' => $departureId,
        'participant_count' => 2,
        'locale' => 'en',
    ], ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
}

it('keeps an unset tour closed and creates no booking until the owner explicitly enables it', function () {
    $traveler = User::factory()->traveler()->create();
    $this->schedule->createDeparture($this->tour, null, [
        'local_date' => '2026-12-08', 'local_time' => '09:00', 'timezone' => 'Europe/Rome',
    ]);

    phaseABooking($this, $traveler)->assertConflict()->assertJsonPath('message', 'TOUR_SALES_DISABLED');
    expect($this->tour->fresh()->getAttribute('availability_enabled'))->toBeNull()
        ->and(Booking::where('tour_id', $this->tour->id)->exists())->toBeFalse();

    phaseAEnableSales($this);
    phaseABooking($this, $traveler)->assertCreated()
        ->assertJsonPath('data.departure.local_date', '2026-12-08')
        ->assertJsonPath('data.departure.timezone', 'Europe/Rome');
});

it('requires authentication and a verified traveler before accepting a date', function () {
    $this->tour->forceFill(['availability_enabled' => true])->save();
    $this->schedule->createDeparture($this->tour, null, [
        'local_date' => '2026-12-08', 'local_time' => '09:00', 'timezone' => 'Europe/Rome',
    ]);

    $this->postJson('/api/public/bookings', [
        'tour_slug' => $this->tour->slug, 'tour_date' => '2026-12-08', 'participant_count' => 2, 'locale' => 'en',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertUnauthorized();
    phaseABooking($this, User::factory()->traveler()->unverified()->create())->assertForbidden();
    phaseABooking($this, $this->partner->user)->assertForbidden();

    expect(Booking::where('tour_id', $this->tour->id)->exists())->toBeFalse()
        ->and(Payment::query()->exists())->toBeFalse();
});

it('creates capacity-free optionless or optioned identities and reuses generated dates', function (bool $usesOption) {
    $option = $usesOption ? TourOption::create([
        'tour_id' => $this->tour->id,
        'title' => 'Private morning',
        'price_amount' => 9000,
        'status' => TourOption::STATUS_ACTIVE,
    ]) : null;
    Sanctum::actingAs($this->partner->user, ['partner']);
    $path = "/api/partner/tours/{$this->tour->id}";
    $this->postJson("$path/availability/rules", [
        'schedule_mode' => 'date_range',
        'start_date' => '2026-12-08',
        'end_date' => '2026-12-13',
        'start_time' => '09:30',
        'timezone' => 'Europe/Rome',
        'days_of_week' => [2],
    ])->assertCreated();

    $from = Carbon::parse('2026-12-08', 'UTC');
    $to = Carbon::parse('2026-12-13', 'UTC');
    $first = $this->schedule->generateForTour($this->tour, $from, $to, 'UTC');
    $again = $this->schedule->generateForTour($this->tour, $from, $to, 'UTC');
    expect($again)->toHaveCount(1)
        ->and($first->pluck('id')->all())->toBe($again->pluck('id')->all())
        ->and($again->first()->tour_option_id)->toBe($option?->id)
        ->and($again->first()->capacity)->toBeNull()
        ->and($again->first()->timezone)->toBe('Europe/Rome')
        ->and($this->tour->availabilityRules()->firstOrFail()->capacity)->toBeNull();

    $this->postJson("$path/departures", [
        'tour_option_id' => $option?->id,
        'local_date' => '2026-12-08',
        'local_time' => '09:30',
        'timezone' => 'Europe/Rome',
    ])->assertUnprocessable()->assertJsonValidationErrors('starts_at');
})->with([false, true]);

it('keeps entire month and ongoing schedules within their local boundaries', function () {
    Sanctum::actingAs($this->partner->user, ['partner']);
    $path = "/api/partner/tours/{$this->tour->id}/availability/rules";
    $this->postJson($path, [
        'schedule_mode' => 'entire_month', 'month' => '2027-02', 'start_time' => '09:00', 'timezone' => 'UTC',
    ])->assertCreated();
    $dates = $this->schedule->generateForTour($this->tour, Carbon::parse('2027-01-31'), Carbon::parse('2027-03-01'));
    expect($dates)->toHaveCount(28)
        ->and($dates->first()->local_date)->toBe('2027-02-01')
        ->and($dates->last()->local_date)->toBe('2027-02-28');

    $this->postJson($path, [
        'schedule_mode' => 'ongoing', 'start_date' => '2027-03-01', 'start_time' => '09:00', 'timezone' => 'UTC',
    ])->assertCreated();

    $dates = $this->schedule->generateForTour($this->tour, Carbon::parse('2027-03-01'), Carbon::parse('2027-10-01'));
    expect($dates)->toHaveCount(TourDepartureService::MAX_HORIZON_DAYS + 1);
});

it('previews proposed schedule modes without writing and agrees with saved occurrence dates', function (array $proposal, int $count, string $first, string $last) {
    Sanctum::actingAs($this->partner->user, ['partner']);
    $path = "/api/partner/tours/{$this->tour->id}";
    $preview = $this->postJson("$path/availability/schedule-preview", $proposal)->assertOk()
        ->assertJsonCount($count, 'data')->assertJsonCount(0, 'meta.conflicts')
        ->assertJsonPath('data.0.local_date', $first)->assertJsonPath('data.' . ($count - 1) . '.local_date', $last)
        ->assertJsonPath('data.0.timezone', 'Europe/Rome')
        ->json('data');
    expect($this->tour->departures()->count())->toBe(0)
        ->and($this->tour->availabilityRules()->count())->toBe(0);

    if ($proposal['schedule_mode'] === 'specific') {
        unset($proposal['schedule_mode']);
        $saved = [$this->postJson("$path/departures", $proposal)->assertCreated()->json('data')];
    } else {
        $this->postJson("$path/availability/rules", $proposal)->assertCreated();
        $saved = $this->postJson("$path/departures/generate", [
            'start_date' => $first, 'end_date' => $last, 'timezone' => 'Europe/Rome',
        ])->assertOk()->json('data');
    }

    expect(array_column($saved, 'starts_at'))->toBe(array_column($preview, 'starts_at'));
})->with([
    'specific' => [['schedule_mode' => 'specific', 'local_date' => '2026-12-08', 'local_time' => '09:00', 'timezone' => 'Europe/Rome'], 1, '2026-12-08', '2026-12-08'],
    'selected weekdays' => [['schedule_mode' => 'date_range', 'start_date' => '2026-12-08', 'end_date' => '2026-12-18', 'start_time' => '09:00', 'days_of_week' => [3], 'timezone' => 'Europe/Rome'], 2, '2026-12-09', '2026-12-16'],
    'entire month' => [['schedule_mode' => 'entire_month', 'month' => '2027-02', 'start_time' => '09:00', 'timezone' => 'Europe/Rome'], 28, '2027-02-01', '2027-02-28'],
    'ongoing' => [['schedule_mode' => 'ongoing', 'start_date' => '2027-02-01', 'start_time' => '09:00', 'timezone' => 'Europe/Rome'], 30, '2027-02-01', '2027-03-02'],
]);

it('reports and refuses divergent authored UTC keys on adjacent local dates', function (bool $withOption) {
    phaseAEnableSales($this);
    $option = $withOption ? TourOption::create([
        'tour_id' => $this->tour->id, 'title' => 'Private morning', 'price_amount' => 9000, 'status' => TourOption::STATUS_ACTIVE,
    ]) : null;
    $path = "/api/partner/tours/{$this->tour->id}/availability";
    $existing = [
        'schedule_mode' => 'date_range', 'start_date' => '2027-01-02', 'end_date' => '2027-01-02',
        'start_time' => '02:00', 'timezone' => 'Europe/Rome',
    ];
    $collision = [
        'schedule_mode' => 'date_range', 'start_date' => '2027-01-01', 'end_date' => '2027-01-01',
        'start_time' => '20:00', 'timezone' => 'America/New_York',
    ];
    $this->postJson("$path/rules", $existing)->assertCreated();
    $this->postJson("$path/schedule-preview", $collision)->assertOk()->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.conflicts.0.reason', 'schedule_collision')
        ->assertJsonPath('meta.conflicts.0.starts_at', '2027-01-02T01:00:00+00:00')
        ->assertJsonPath('meta.conflicts.0.tour_option_id', $option?->id);
    $this->postJson("$path/rules", $collision)->assertUnprocessable()->assertJsonValidationErrors('start_time');
    expect($this->tour->availabilityRules()->count())->toBe(1)
        ->and($this->tour->departures()->count())->toBe(0);

    // Simulate an already-saved conflict to exercise both advisory and materialized reads.
    unset($collision['schedule_mode']);
    $this->tour->availabilityRules()->create($collision + ['rule_type' => 'recurring']);
    expect($this->tour->fresh()->upcomingAvailableDates(90, 2))->toBe([])
        ->and($this->schedule->generateForTour($this->tour, Carbon::parse('2027-01-01'), Carbon::parse('2027-01-02')))->toBeEmpty()
        ->and($this->tour->departures()->count())->toBe(0);
})->with([false, true]);

it('warns when a proposal would reuse a withdrawn occurrence identity', function () {
    Sanctum::actingAs($this->partner->user, ['partner']);
    $path = "/api/partner/tours/{$this->tour->id}";
    $proposal = ['local_date' => '2026-12-08', 'local_time' => '09:00', 'timezone' => 'Europe/Rome'];
    $id = $this->postJson("$path/departures", $proposal)->assertCreated()->json('data.id');
    $this->postJson("$path/departures/$id/cancel")->assertOk();

    $this->postJson("$path/availability/schedule-preview", $proposal + ['schedule_mode' => 'specific'])
        ->assertOk()->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.conflicts.0.reason', 'existing_unavailable_departure');
    $this->postJson("$path/departures", $proposal)->assertUnprocessable()->assertJsonValidationErrors('starts_at');
    expect($this->tour->departures()->sole()->status)->toBe(TourDeparture::STATUS_CANCELLED);
});

it('previews unsaved wizard options and time-specific blocks without materializing a tour', function () {
    Sanctum::actingAs($this->partner->user, ['partner']);
    $tourCount = Tour::query()->count();
    $this->postJson('/api/partner/tours/schedule-preview', [
        'availability_rules' => [[
            'rule_type' => 'recurring', 'start_date' => '2026-12-07', 'end_date' => '2026-12-09',
            'start_time' => '09:00', 'timezone' => 'Europe/Rome', 'calendar_days' => 3,
        ]],
        'options' => [
            ['title' => 'Early', 'weekdays' => [1, 2], 'start_time' => '10:00'],
            ['title' => 'Later', 'weekdays' => [2], 'start_time' => '14:00'],
        ],
        'availability_exceptions' => [[
            'exception_type' => 'blackout', 'date' => '2026-12-08', 'start_time' => '10:00',
        ]],
    ])->assertOk()->assertJsonCount(2, 'data')->assertJsonCount(0, 'meta.conflicts')
        ->assertJsonPath('data.0.local_date', '2026-12-07')->assertJsonPath('data.0.tour_option_id', -1)
        ->assertJsonPath('data.0.option_title', 'Early')->assertJsonPath('data.0.starts_at', '2026-12-07T09:00:00+00:00')
        ->assertJsonPath('data.0.calendar_days', 3)
        ->assertJsonPath('data.1.local_date', '2026-12-08')->assertJsonPath('data.1.tour_option_id', -2)
        ->assertJsonPath('data.1.option_title', 'Later')->assertJsonPath('data.1.starts_at', '2026-12-08T13:00:00+00:00');

    expect(Tour::query()->count())->toBe($tourCount);
});

it('scopes recovered wizard previews to the owned tour and does not reopen its withdrawn key', function () {
    $departure = $this->schedule->createDeparture($this->tour, null, [
        'local_date' => '2026-12-08', 'local_time' => '09:00', 'timezone' => 'Europe/Rome',
    ]);
    $this->schedule->cancelDeparture($departure);
    $payload = [
        'tour_id' => $this->tour->id,
        'availability_rules' => [[
            'rule_type' => 'specific_date', 'start_date' => '2026-12-08', 'start_time' => '09:00', 'timezone' => 'Europe/Rome',
        ]],
    ];
    $otherTour = makeSearchableTour(slug: 'other-preview-tour');
    Sanctum::actingAs($otherTour->partnerRecord->user, ['partner']);
    $this->postJson('/api/partner/tours/schedule-preview', $payload)->assertNotFound();

    Sanctum::actingAs($this->partner->user, ['partner']);
    $this->postJson('/api/partner/tours/schedule-preview', $payload)->assertOk()
        ->assertJsonCount(0, 'data')->assertJsonPath('meta.conflicts.0.reason', 'existing_unavailable_departure');
    expect($departure->fresh()->status)->toBe(TourDeparture::STATUS_CANCELLED)
        ->and($this->tour->availabilityRules()->count())->toBe(0);
});

it('preserves portal dates while saving unrelated draft changes with the same schedule', function (bool $withRule, ?int $calendarDays) {
    $tour = makeSearchableTour(status: 'draft', slug: 'phase-a-resumed-draft');
    Sanctum::actingAs($tour->partnerRecord->user, ['partner']);
    $path = "/api/partner/tours/{$tour->id}";
    $departureId = $this->postJson("$path/departures", [
        'local_date' => '2026-12-08', 'local_time' => '11:00', 'timezone' => 'Europe/Rome',
    ])->assertCreated()->json('data.id');
    $originalDate = $tour->departures()->findOrFail($departureId)->getRawOriginal();
    $proposal = [
        'rule_type' => 'weekly', 'start_date' => '2026-12-05', 'end_date' => '2026-12-12',
        'start_time' => '09:00', 'timezone' => 'Europe/Rome', 'days_of_week' => [1, 2],
    ];
    if ($withRule) {
        $this->postJson("$path/availability/rules", array_replace($proposal, [
            'rule_type' => 'recurring', 'days_of_week' => [2, 1], 'calendar_days' => $calendarDays,
        ]))->assertCreated()->assertJsonPath('data.calendar_days', $calendarDays);
    }
    $originalRules = $tour->availabilityRules()->get()->map->getRawOriginal()->all();

    $this->putJson($path, ['destination' => 'Florence, Italy', 'availability_rules' => $withRule ? [$proposal] : []])->assertOk();
    if ($withRule) {
        $this->putJson($path, ['availability_rules' => [$proposal + ['calendar_days' => $calendarDays]]])->assertOk();
        $changedDuration = $calendarDays === null ? 3 : null;
        $this->putJson($path, ['availability_rules' => [$proposal + ['calendar_days' => $changedDuration]]])
            ->assertUnprocessable()->assertJsonValidationErrors('availability_rules');
    }
    expect($tour->fresh()->location)->toBe('Florence, Italy')
        ->and($tour->departures()->findOrFail($departureId)->getRawOriginal())->toBe($originalDate)
        ->and($tour->availabilityRules()->get()->map->getRawOriginal()->all())->toBe($originalRules);

    $this->putJson($path, ['destination' => 'Milan, Italy', 'availability_rules' => [array_replace($proposal, ['start_time' => '10:00'])]])
        ->assertUnprocessable()->assertJsonValidationErrors('availability_rules');
    $this->putJson($path, ['availability_rules' => [['timezone' => 'Europe/Rome']]])
        ->assertUnprocessable()->assertJsonValidationErrors('availability_rules.0.rule_type');
    expect($tour->fresh()->location)->toBe('Florence, Italy')
        ->and($tour->departures()->findOrFail($departureId)->getRawOriginal())->toBe($originalDate)
        ->and($tour->availabilityRules()->get()->map->getRawOriginal()->all())->toBe($originalRules);
})->with([
    'no portal rule' => [false, null],
    'portal rule with inherited duration' => [true, null],
    'portal rule with explicit duration' => [true, 3],
]);

it('materializes the wizard schedule fields and preserves their identity on first-save replay', function () {
    Sanctum::actingAs($this->partner->user, ['partner']);
    $payload = [
        'creation_id' => (string) Str::uuid(), 'category' => $this->tour->category->slug, 'destination' => 'Rome, Italy',
        'duration_value' => 3, 'duration_unit' => 'hour', 'difficulty_level' => 'easy', 'source_locale' => 'en',
        'title' => 'Rome Private Walking Tour', 'description' => str_repeat('A guided private walk around Rome. ', 5),
        'availability_rules' => [[
            'rule_type' => 'weekly', 'days_of_week' => [1, 3], 'start_time' => '09:00', 'start_date' => '2026-12-07',
            'end_date' => '2026-12-14', 'timezone' => 'Europe/Rome', 'calendar_days' => 3,
        ]],
    ];
    $tourId = $this->postJson('/api/partner/tours', $payload)->assertCreated()->json('data.id');
    $tour = Tour::findOrFail($tourId);
    $rule = $tour->availabilityRules()->sole();
    expect($rule->rule_type)->toBe('recurring')
        ->and($rule->days_of_week)->toBe([1, 3])
        ->and($rule->getRawOriginal('start_time'))->toBe('09:00:00')
        ->and($rule->start_date->toDateString())->toBe('2026-12-07')
        ->and($rule->end_date->toDateString())->toBe('2026-12-14')
        ->and($rule->timezone)->toBe('Europe/Rome')
        ->and($rule->calendar_days)->toBe(3);

    $this->postJson('/api/partner/tours', $payload)->assertOk()->assertJsonPath('data.id', $tourId);
    expect($tour->availabilityRules()->sole()->id)->toBe($rule->id);
});

it('chooses the earlier UTC instant at a fall fold and rejects a spring gap', function () {
    $timing = $this->schedule->resolveStartsAtInTimezone('2027-10-31', '02:30', 'Europe/Rome');
    expect($timing['starts_at']->format('H:i'))->toBe('00:30');

    Sanctum::actingAs($this->partner->user, ['partner']);
    $this->postJson("/api/partner/tours/{$this->tour->id}/departures", [
        'local_date' => '2027-03-28', 'local_time' => '02:30', 'timezone' => 'Europe/Rome',
    ])->assertUnprocessable()->assertJsonValidationErrors('local_time');
});

it('keeps unclassified legacy rows closed even on an explicitly enabled tour', function () {
    phaseAEnableSales($this);
    $legacy = addAvailabilityRule($this->tour, ['timezone' => null, 'start_date' => '2026-12-08']);
    $known = $this->schedule->createDeparture($this->tour, null, [
        'local_date' => '2026-12-09', 'local_time' => '09:00', 'timezone' => 'America/New_York',
    ]);
    $unknown = $this->schedule->createDeparture($this->tour, null, [
        'local_date' => '2026-12-08', 'local_time' => '09:00', 'timezone' => 'Europe/Rome',
    ]);
    DB::table('tour_departures')->where('id', $unknown->id)->update(['authored_manually' => null, 'capacity' => 8]);

    $range = fn () => $this->schedule->generateForTour(
        $this->tour, Carbon::parse('2026-12-08'), Carbon::parse('2026-12-09'), 'America/New_York',
    );
    expect($range())->toBeEmpty()
        ->and($this->tour->fresh()->upcomingAvailableDates())->toBe(['2026-12-09']);
    $this->getJson("/api/public/tours/{$this->tour->slug}/departures?date_from=2026-12-08&date_to=2026-12-09")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $known->id);
    phaseABooking($this, User::factory()->traveler()->create(), departureId: $unknown->id)->assertConflict();

    expect($unknown->fresh()->capacity)->toBe(8)
        ->and($unknown->fresh()->status)->toBe(TourDeparture::STATUS_ACTIVE)
        ->and($legacy->fresh()->timezone)->toBeNull();
});

it('offers a duration edit on the same identity while preserving the purchased timing', function () {
    phaseAEnableSales($this);
    $path = "/api/partner/tours/{$this->tour->id}/availability/rules";
    $rule = $this->postJson($path, [
        'schedule_mode' => 'date_range', 'start_date' => '2026-12-08', 'end_date' => '2026-12-08',
        'start_time' => '09:00', 'timezone' => 'Europe/Rome', 'calendar_days' => 2,
    ])->assertCreated()->json('data.id');
    $first = phaseABooking($this, User::factory()->traveler()->create())->assertCreated()
        ->assertJsonPath('data.departure.experience_end_date', '2026-12-09');
    $oldBooking = Booking::where('reference', $first->json('data.reference'))->firstOrFail();
    Sanctum::actingAs($this->partner->user, ['partner']);
    $this->putJson("$path/$rule", ['calendar_days' => 3])->assertOk();
    $second = phaseABooking($this, User::factory()->traveler()->create())->assertCreated()
        ->assertJsonPath('data.departure.experience_end_date', '2026-12-10');
    expect($second->json('data.departure.id'))->toBe($oldBooking->tour_departure_id)
        ->and($oldBooking->fresh()->departure_snapshot)->toBe($oldBooking->departure_snapshot);
});

it('edits an open occurrence without changing a withdrawn occurrence from the same rule', function () {
    phaseAEnableSales($this);
    $path = "/api/partner/tours/{$this->tour->id}";
    $proposal = [
        'schedule_mode' => 'date_range', 'start_date' => '2026-12-08', 'end_date' => '2026-12-09',
        'start_time' => '09:00', 'timezone' => 'Europe/Rome', 'calendar_days' => 2,
    ];
    $ruleId = $this->postJson("$path/availability/rules", $proposal)->assertCreated()->json('data.id');
    [$withdrawn, $open] = $this->schedule->generateForTour($this->tour, Carbon::parse('2026-12-08'), Carbon::parse('2026-12-09'))->all();
    $this->postJson("$path/departures/{$withdrawn->id}/cancel")->assertOk();
    $unchanged = $withdrawn->fresh()->getRawOriginal();

    $bookOpenDate = function () use ($open) {
        Sanctum::actingAs(User::factory()->traveler()->create(), ['traveler']);

        return $this->postJson('/api/public/bookings', [
            'tour_slug' => $this->tour->slug, 'tour_date' => $open->local_date, 'tour_departure_id' => $open->id,
            'participant_count' => 2, 'locale' => 'en',
        ], ['Idempotency-Key' => (string) Str::uuid()]);
    };
    $purchase = $bookOpenDate()->assertCreated()->assertJsonPath('data.departure.experience_end_date', '2026-12-10');
    $originalBooking = Booking::where('reference', $purchase->json('data.reference'))->firstOrFail();

    Sanctum::actingAs($this->partner->user, ['partner']);
    $this->postJson("$path/availability/schedule-preview", $proposal)->assertOk()
        ->assertJsonPath('meta.conflicts.0.reason', 'existing_unavailable_departure')
        ->assertJsonPath('meta.conflicts.0.blocks_save', true);
    $this->postJson("$path/availability/rules", $proposal)->assertUnprocessable()->assertJsonValidationErrors('start_time');
    $editPreview = $this->schedule->previewRule($this->tour, $this->tour->availabilityRules()->findOrFail($ruleId)->fill(['calendar_days' => 3]));
    expect($editPreview['meta']['conflicts'][0])->toMatchArray([
        'local_date' => '2026-12-08', 'reason' => 'existing_unavailable_departure', 'blocks_save' => false,
    ]);
    $this->putJson("$path/availability/rules/$ruleId", ['calendar_days' => 3])->assertOk();

    $bookOpenDate()->assertCreated()->assertJsonPath('data.departure.experience_end_date', '2026-12-11')
        ->assertJsonPath('data.departure.id', $open->id);
    expect($withdrawn->fresh()->getRawOriginal())->toBe($unchanged)
        ->and($originalBooking->fresh()->departure_snapshot)->toBe($originalBooking->departure_snapshot)
        ->and($this->tour->fresh()->upcomingAvailableDates())->toBe(['2026-12-09']);
});

it('accepts a weekday rule starting on an excluded DST gap date', function () {
    Sanctum::actingAs($this->partner->user, ['partner']);
    $this->postJson("/api/partner/tours/{$this->tour->id}/availability/rules", [
        'schedule_mode' => 'date_range', 'start_date' => '2027-03-28', 'end_date' => '2027-03-29',
        'start_time' => '02:30', 'timezone' => 'Europe/Rome', 'days_of_week' => [1],
    ])->assertCreated();
    $dates = $this->schedule->generateForTour($this->tour, Carbon::parse('2027-03-28'), Carbon::parse('2027-03-29'));

    expect($dates->pluck('local_date')->all())->toBe(['2027-03-29'])
        ->and($dates->first()->starts_at->copy()->utc()->format('H:i'))->toBe('00:30');
});

it('keeps an overlapping authored rule on the same departure when the first rule is retired', function () {
    phaseAEnableSales($this);
    $path = "/api/partner/tours/{$this->tour->id}/availability/rules";
    $payload = [
        'schedule_mode' => 'date_range', 'start_date' => '2026-12-08', 'end_date' => '2026-12-08',
        'start_time' => '09:00', 'timezone' => 'Europe/Rome',
    ];
    $firstRule = $this->postJson($path, $payload)->assertCreated()->json('data.id');
    $secondRule = $this->postJson($path, $payload)->assertCreated()->json('data.id');
    $date = Carbon::parse('2026-12-08');
    $firstDeparture = $this->schedule->generateForTour($this->tour, $date, $date)->sole();

    $this->deleteJson("$path/$firstRule")->assertOk();
    $replacement = $this->schedule->generateForTour($this->tour, $date, $date)->sole();

    expect($firstDeparture->recurrence_rule_id)->toBe($firstRule)
        ->and($replacement->id)->toBe($firstDeparture->id)
        ->and($replacement->recurrence_rule_id)->toBe($secondRule);
    phaseABooking($this, User::factory()->traveler()->create(), departureId: $replacement->id)->assertCreated();
});

it('preserves recurrence identity while a temporary exception blocks the date', function () {
    phaseAEnableSales($this);
    $path = "/api/partner/tours/{$this->tour->id}/availability";
    $rule = $this->postJson("$path/rules", [
        'schedule_mode' => 'date_range', 'start_date' => '2026-12-08', 'end_date' => '2026-12-08',
        'start_time' => '09:00', 'timezone' => 'Europe/Rome',
    ])->assertCreated()->json('data.id');
    $date = Carbon::parse('2026-12-08');
    $departure = $this->schedule->generateForTour($this->tour, $date, $date)->sole();
    $block = $this->postJson("$path/exceptions", ['exception_type' => 'block', 'date' => '2026-12-08'])
        ->assertCreated()->json('data.id');

    $this->putJson("$path/rules/$rule", ['calendar_days' => 3])->assertOk();
    expect($this->tour->fresh()->upcomingAvailableDates())->toBeEmpty();
    $this->deleteJson("$path/exceptions/$block")->assertOk();

    expect($this->schedule->generateForTour($this->tour, $date, $date)->sole()->id)->toBe($departure->id)
        ->and($departure->fresh()->status)->toBe(TourDeparture::STATUS_ACTIVE);
});

it('includes a still-bookable local yesterday after the UTC date rolls over', function () {
    $this->travelTo(Carbon::parse('2026-12-09 00:30:00', 'UTC'));
    phaseAEnableSales($this);
    $departure = $this->schedule->createDeparture($this->tour, null, [
        'local_date' => '2026-12-08', 'local_time' => '22:00', 'timezone' => 'America/Los_Angeles',
    ]);

    expect($this->tour->fresh()->upcomingAvailableDates())->toBe(['2026-12-08']);
    phaseABooking($this, User::factory()->traveler()->create(), departureId: $departure->id)->assertCreated();
});

it('refreshes cached tour detail after a supplier withdraws an offered date', function () {
    phaseAEnableSales($this);
    $departure = $this->schedule->createDeparture($this->tour, null, [
        'local_date' => '2026-12-08', 'local_time' => '09:00', 'timezone' => 'Europe/Rome',
    ]);
    $public = "/api/public/tours/{$this->tour->slug}?locale=en";
    $this->getJson($public)->assertOk()->assertJsonPath('data.availability.available_dates.0', '2026-12-08');
    $this->getJson($public)->assertOk()->assertJsonPath('data.availability.available_dates.0', '2026-12-08');

    $this->postJson("/api/partner/tours/{$this->tour->id}/departures/{$departure->id}/cancel", [
        'confirm_booked_cancellation' => true,
    ])->assertOk();

    $this->getJson($public)->assertOk()->assertJsonPath('data.availability.available_dates', [])
        ->assertJsonPath('data.availability.is_unavailable', true);
});

it('accepts independent same-date bookings and honors a pending payment after immediate withdrawal', function () {
    $departure = $this->schedule->createDeparture($this->tour, null, [
        'local_date' => '2026-12-08', 'local_time' => '09:00', 'timezone' => 'Europe/Rome',
    ]);
    phaseAEnableSales($this);
    $traveler = User::factory()->traveler()->create();
    $key = (string) Str::uuid();
    $first = phaseABooking($this, $traveler, $key)->assertCreated();
    $second = phaseABooking($this, User::factory()->traveler()->create())->assertCreated();
    expect($first->json('data.reference'))->not->toBe($second->json('data.reference'));

    $booking = Booking::where('reference', $first->json('data.reference'))->firstOrFail();
    $deadline = $booking->pending_expires_at?->toIso8601String();
    Sanctum::actingAs($this->partner->user, ['partner']);
    $this->postJson("/api/partner/tours/{$this->tour->id}/departures/{$departure->id}/cancel", [
        'confirm_booked_cancellation' => true,
    ])->assertOk()->assertJsonPath('data.status', TourDeparture::STATUS_WITHDRAWING);
    $this->schedule->finalizeWithdrawals();
    expect($departure->fresh()->status)->toBe(TourDeparture::STATUS_WITHDRAWING);

    phaseABooking($this, User::factory()->traveler()->create())->assertConflict()->assertJsonPath('message', 'SCHEDULE_UNAVAILABLE');
    phaseABooking($this, $traveler, $key)->assertOk()->assertJsonPath('data.reference', $booking->reference);
    $clientSecret = $first->json('payment.client_secret');
    $this->postJson("/api/public/bookings/{$booking->reference}/deterministic-payment/confirm", [
        'client_secret' => $clientSecret,
    ])->assertOk()->assertJsonPath('data.status', Booking::STATUS_CONFIRMED);

    expect($booking->fresh()->pending_expires_at?->toIso8601String())->toBe($deadline)
        ->and($booking->fresh()->departure_snapshot)->toBe($booking->departure_snapshot)
        ->and($this->tour->fresh()->acceptsNewBookings())->toBeTrue();

    $this->travel(16)->minutes();
    $this->schedule->finalizeWithdrawals();
    expect($departure->fresh()->status)->toBe(TourDeparture::STATUS_CANCELLED)
        ->and($booking->fresh()->status)->toBe(Booking::STATUS_CONFIRMED);
});
