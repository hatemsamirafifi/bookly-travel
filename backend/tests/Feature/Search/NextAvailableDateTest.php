<?php

use App\Domains\Partner\Models\AvailabilityRule;
use App\Domains\Search\Actions\GetTourDetailAction;
use App\Models\Tour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

// makeSearchableTour() and addTranslation() are shared from tests/Pest.php.

it('exposes the first occurrence still outside its booking cutoff', function () {
    $this->travelTo(Carbon::today('UTC')->setTime(5, 0));
    $tour = makeSearchableTour('published', 'next-date-fixture-tour');
    addTranslation($tour, 'en', 'Next Date Fixture Tour');

    AvailabilityRule::create([
        'tour_id' => $tour->id,
        'rule_type' => 'recurring',
        'days_of_week' => [0, 1, 2, 3, 4, 5, 6],
        'start_time' => '09:00:00',
        'timezone' => 'UTC',
    ]);

    $tour = Tour::with(['translations', 'category', 'availabilityRules', 'availabilityExceptions'])
        ->where('slug', 'next-date-fixture-tour')->firstOrFail();

    $dates = $tour->upcomingAvailableDates();
    expect($dates)->not->toBeEmpty();

    $result = app(GetTourDetailAction::class)->execute('next-date-fixture-tour', 'en');
    $next = $result['data']['availability']['next_available_date'];

    expect($next)->toBe($dates[0])->toBe(Carbon::today('UTC')->toDateString());
});

it('returns a null next_available_date after the only occurrence crosses its cutoff', function () {
    $this->travelTo(Carbon::today('UTC')->setTime(7, 0));
    $tour = makeSearchableTour('published', 'today-only-tour');
    addTranslation($tour, 'en', 'Today Only Tour');

    AvailabilityRule::create([
        'tour_id' => $tour->id,
        'rule_type' => 'specific_date',
        'start_date' => Carbon::today()->toDateString(),
        'start_time' => '09:00:00',
        'timezone' => 'UTC',
    ]);

    $result = app(GetTourDetailAction::class)->execute('today-only-tour', 'en');

    expect($result['data']['availability']['next_available_date'])->toBeNull()
        ->and($result['data']['availability']['available_dates'])->toBe([]);
});
