<?php

namespace App\Domains\Partner\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\AvailabilityException;
use App\Domains\Partner\Models\AvailabilityRule;
use App\Models\Tour;
use App\Models\TourDeparture;
use App\Models\TourOption;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeZone;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TourDepartureService
{
    public const MAX_HORIZON_DAYS = 180;

    public const DEFAULT_CUTOFF_HOURS = 2;

    // The largest difference between IANA offsets spans parts of three local dates.
    public const COLLISION_WINDOW_DAYS = 2;

    /**
     * @return array{starts_at: Carbon, local_date: string, local_time: string, timezone: string}
     */
    public function resolveStartsAtInTimezone(string $localDate, string $time, string $timezone): array
    {
        $this->validateTimezone($timezone);
        if (preg_match('/^([01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $time) !== 1) {
            $this->invalidLocalTime();
        }
        $parts = array_pad(explode(':', $time), 3, '0');
        $local = sprintf('%s %02d:%02d:%02d', $localDate, ...$parts);
        try {
            $wall = Carbon::createFromFormat('!Y-m-d H:i:s', $local, 'UTC');
        } catch (InvalidFormatException) {
            $this->invalidLocalTime();
        }

        if (! $wall instanceof Carbon || $wall->format('Y-m-d H:i:s') !== $local) {
            $this->invalidLocalTime();
        }

        // Interpret the wall clock using every nearby UTC offset. A gap has
        // no match, and a fold has two. Choose the earlier instant for folds.
        $zone = new DateTimeZone($timezone);
        $offsets = $zone->getTransitions($wall->timestamp - 86400, $wall->timestamp + 86400) ?: [];
        $candidates = [];
        foreach (array_unique(array_column($offsets, 'offset')) as $offset) {
            $instant = Carbon::createFromTimestampUTC($wall->timestamp - $offset);
            if ($instant->copy()->setTimezone($zone)->format('Y-m-d H:i:s') === $local) {
                $candidates[$instant->timestamp] = $instant;
            }
        }

        if ($candidates === []) {
            $this->invalidLocalTime();
        }

        return [
            'starts_at' => $candidates[min(array_keys($candidates))],
            'local_date' => $localDate,
            'local_time' => substr($local, 11),
            'timezone' => $timezone,
        ];
    }

    private function validateTimezone(string $timezone): void
    {
        static $validZones;
        $validZones ??= array_fill_keys(DateTimeZone::listIdentifiers(), true);

        if (! isset($validZones[$timezone])) {
            throw ValidationException::withMessages(['timezone' => ['Use a valid IANA timezone.']]);
        }
    }

    private function invalidLocalTime(): never
    {
        throw ValidationException::withMessages([
            'local_time' => ['This local departure time does not exist in the selected timezone.'],
        ]);
    }

    public function serializeDeparture(TourDeparture $departure): array
    {
        $departure->loadMissing('tourOption');
        $localStart = $departure->starts_at->copy()->setTimezone($departure->timezone);

        return [
            'id' => $departure->id,
            'tour_id' => $departure->tour_id,
            'tour_option_id' => $departure->tour_option_id,
            'option_title' => $departure->tourOption?->title,
            'starts_at' => $departure->starts_at->copy()->utc()->toIso8601String(),
            'utc_offset' => $localStart->format('P'),
            'timezone' => $departure->timezone,
            'local_date' => $departure->local_date,
            'local_time' => $departure->local_time,
            'booking_cutoff_hours' => $departure->booking_cutoff_hours,
            'calendar_days' => $departure->calendar_days,
            'status' => $departure->status,
        ];
    }

    public function listForTour(Tour $tour, array $filters = []): array
    {
        return TourDeparture::query()
            ->where('tour_id', $tour->id)
            ->with('tourOption')
            ->when(isset($filters['tour_option_id']), fn ($q) => $q->where('tour_option_id', $filters['tour_option_id']))
            ->when(isset($filters['date_from']), fn ($q) => $q->where('local_date', '>=', $filters['date_from']))
            ->when(isset($filters['date_to']), fn ($q) => $q->where('local_date', '<=', $filters['date_to']))
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->map(fn (TourDeparture $departure) => $this->serializeDeparture($departure))
            ->all();
    }

    public function lockOwnedTour(Tour $tour): Tour
    {
        return Tour::whereKey($tour->id)
            ->where('partner_id', $tour->partner_id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function createDeparture(Tour $tour, ?TourOption $option, array $attributes): TourDeparture
    {
        return DB::transaction(function () use ($tour, $option, $attributes): TourDeparture {
            $lockedTour = $this->lockOwnedTour($tour);
            $option = $this->resolveOption($lockedTour, $option?->id);
            $timing = $this->resolveStartsAtInTimezone(
                $attributes['local_date'],
                $attributes['local_time'],
                $attributes['timezone'] ?? config('app.timezone', 'UTC'),
            );
            $preview = $this->previewManualTiming($lockedTour, $option, $timing, $attributes);
            if ($preview['meta']['conflicts'] !== []) {
                throw ValidationException::withMessages([
                    'starts_at' => ['A departure already exists or has conflicting timing at the selected start.'],
                ]);
            }

            try {
                $departure = $this->insertDeparture(
                    $lockedTour,
                    $option,
                    $timing + ['calendar_days' => $attributes['calendar_days'] ?? null, 'authored_manually' => true],
                    $attributes['booking_cutoff_hours'] ?? self::DEFAULT_CUTOFF_HOURS,
                );
                $lockedTour->touch();

                return $departure;
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages([
                    'starts_at' => ['A departure already exists at the selected date and time.'],
                ]);
            }
        });
    }

    public function previewManualDate(Tour $tour, array $attributes): array
    {
        $option = $this->resolveOption($tour, isset($attributes['tour_option_id']) ? (int) $attributes['tour_option_id'] : null);
        $timing = $this->resolveStartsAtInTimezone($attributes['local_date'], $attributes['local_time'], $attributes['timezone']);

        return $this->previewManualTiming($tour, $option, $timing, $attributes);
    }

    public function previewRule(Tour $tour, AvailabilityRule $rule, ?int $days = null): array
    {
        $today = Carbon::parse(Carbon::today($rule->timezone)->toDateString(), 'UTC');
        $from = Carbon::parse($rule->start_date?->toDateString() ?? $today->toDateString(), 'UTC');
        $from = $from->max($today);
        $days ??= $rule->end_date === null ? 30 : self::MAX_HORIZON_DAYS;
        $to = $from->copy()->addDays($days - 1);
        if ($rule->end_date !== null) {
            $to = $to->min(Carbon::parse($rule->end_date->toDateString(), 'UTC'));
        }

        $tour->loadMissing(['options', 'availabilityRules', 'availabilityExceptions']);
        $proposal = clone $tour;
        $proposal->setRelation('availabilityRules', new EloquentCollection([$rule]));
        $options = $tour->hasOptionsConfigured() ? $tour->activeOptions() : [null];

        return $this->previewTimings($tour, $this->ruleTimings($proposal, $options, $from, $to), $options, $from, $to, $rule);
    }

    public function previewDraft(Tour $tour, array $attributes): array
    {
        if ($tour->exists) {
            $tour->loadMissing(['options', 'availabilityRules', 'availabilityExceptions']);
        } else {
            $tour->setRelation('options', new EloquentCollection);
            $tour->setRelation('availabilityRules', new EloquentCollection);
            $tour->setRelation('availabilityExceptions', new EloquentCollection);
        }

        $draft = clone $tour;
        $rules = new EloquentCollection(array_map(fn (array $rule): AvailabilityRule => new AvailabilityRule($rule), $attributes['availability_rules']));
        $exceptions = collect($attributes['availability_exceptions'] ?? [])
            ->whereIn('exception_type', ['block', 'closed', 'blackout'])
            ->map(fn (array $exception): AvailabilityException => (new AvailabilityException(array_replace($exception, ['exception_type' => 'block'])))->syncOriginal());
        $draft->setRelation('availabilityRules', $rules);
        $draft->setRelation('availabilityExceptions', new EloquentCollection($exceptions));

        $options = $tour->activeOptions();
        if (array_key_exists('options', $attributes)) {
            $options = new EloquentCollection;
            foreach (array_values($attributes['options'] ?? []) as $index => $attributesForOption) {
                $storedId = isset($attributesForOption['id']) ? (int) $attributesForOption['id'] : null;
                if ($storedId !== null && ! $tour->options->contains('id', $storedId)) {
                    throw ValidationException::withMessages(['options.' . $index . '.id' => ['The option does not belong to the selected tour.']]);
                }

                $options->push((new TourOption([
                    'title' => $attributesForOption['title'],
                    'start_time' => $attributesForOption['start_time'] ?? null,
                    'weekdays' => $attributesForOption['weekdays'] ?? $attributesForOption['days_of_week'] ?? null,
                    'status' => TourOption::STATUS_ACTIVE,
                ]))->forceFill(['id' => $storedId ?? -($index + 1)]));
            }
        }
        $selectedOptions = $options->isEmpty() && ! $tour->hasOptionsConfigured() ? [null] : $options;
        $today = Carbon::today('UTC');
        $first = $rules->map(function (AvailabilityRule $rule): ?string {
            $localToday = Carbon::today($rule->timezone)->toDateString();
            $start = $rule->start_date?->toDateString() ?? $localToday;
            $end = $rule->rule_type === 'specific_date' ? $start : $rule->end_date?->toDateString();

            return $end !== null && $end < $localToday ? null : max($start, $localToday);
        })->filter()->min();
        $from = Carbon::parse($attributes['start_date'] ?? $first ?? $today->toDateString(), 'UTC');
        $to = $from->copy()->addDays(29);

        return $this->previewTimings(
            $tour,
            $this->ruleTimings($draft, $selectedOptions, $from, $to),
            $selectedOptions,
            $from,
            $to,
            draft: $draft,
        );
    }

    private function ruleTimings(Tour $tour, iterable $options, Carbon $from, Carbon $to): array
    {
        $timings = [];
        for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
            foreach ($options as $option) {
                foreach ($this->scheduledTimings($tour, $option, $date, ignoreBlocks: true) as [$rule, $timing]) {
                    $timings[] = $timing + [
                        'tour_option_id' => $option?->id,
                        'option_title' => $option?->title,
                        'calendar_days' => $rule->calendar_days,
                        'booking_cutoff_hours' => self::DEFAULT_CUTOFF_HOURS,
                    ];
                }
            }
        }

        return $timings;
    }

    public function assertRuleHasNoConflicts(Tour $tour, AvailabilityRule $rule): void
    {
        foreach ($this->previewRule($tour, $rule, self::MAX_HORIZON_DAYS)['meta']['conflicts'] as $conflict) {
            if ($conflict['blocks_save']) {
                throw ValidationException::withMessages([
                    'start_time' => ['This schedule conflicts with another occurrence at the same UTC start.'],
                ]);
            }
        }
    }

    private function previewManualTiming(Tour $tour, ?TourOption $option, array $timing, array $attributes): array
    {
        $date = Carbon::parse($timing['local_date'], 'UTC');

        return $this->previewTimings($tour, [$timing + [
            'tour_option_id' => $option?->id,
            'option_title' => $option?->title,
            'calendar_days' => isset($attributes['calendar_days']) ? (int) $attributes['calendar_days'] : null,
            'booking_cutoff_hours' => isset($attributes['booking_cutoff_hours']) ? (int) $attributes['booking_cutoff_hours'] : self::DEFAULT_CUTOFF_HOURS,
        ]], [$option], $date, $date, manual: true);
    }

    private function previewTimings(
        Tour $tour,
        array $timings,
        iterable $options,
        Carbon $from,
        Carbon $to,
        ?AvailabilityRule $rule = null,
        bool $manual = false,
        ?Tour $draft = null,
    ): array {
        $preview = ['data' => [], 'meta' => ['conflicts' => []]];
        if ($timings === []) {
            return $preview;
        }

        $tour->loadMissing(['availabilityRules', 'availabilityExceptions']);
        $from = $from->copy()->subDays(self::COLLISION_WINDOW_DAYS);
        $to = $to->copy()->addDays(self::COLLISION_WINDOW_DAYS);
        $starts = array_column($timings, 'starts_at');
        $departures = $tour->exists ? $tour->departures()->whereBetween('starts_at', [min($starts), max($starts)])->get() : new EloquentCollection;
        $stored = $departures
            ->keyBy(fn (TourDeparture $departure): string => $this->occurrenceKey($departure->starts_at, $departure->tour_option_id));
        $proposals = [];
        $authored = clone ($draft ?? $tour);
        if ($rule !== null && $rule->exists) {
            $authored->setRelation('availabilityRules', $tour->availabilityRules->reject(fn (AvailabilityRule $stored): bool => $stored->id === $rule->id));
        }
        foreach ($options as $option) {
            for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
                foreach ($this->scheduledTimings($authored, $option, $date, ignoreBlocks: true) as [$existingRule, $timing]) {
                    $key = $this->occurrenceKey($timing['starts_at'], $option?->id);
                    $proposals[$key][] = $timing + ['calendar_days' => $existingRule->calendar_days];
                }
            }
        }

        $seen = [];
        foreach ($timings as $timing) {
            $key = $this->occurrenceKey($timing['starts_at'], $timing['tour_option_id']);
            $departure = $stored->get($key);
            $reason = $this->previewConflict($tour, $timing, $departure, $proposals[$key] ?? [], $rule, $manual);
            if ($departure !== null && ! $manual) {
                $timing['booking_cutoff_hours'] = $departure->booking_cutoff_hours;
            }
            $startsAt = $timing['starts_at'];
            $timing['starts_at'] = $startsAt->toIso8601String();
            if ($reason !== null) {
                // An edit may retain its original unavailable key without reopening it.
                $preserved = $reason === 'existing_unavailable_departure' && $rule?->exists && $departure !== null
                    && $departure->recurrence_rule_id === $rule->id
                    && $departure->local_date === $timing['local_date'] && $departure->local_time === $timing['local_time']
                    && $departure->timezone === $timing['timezone'];
                $preview['meta']['conflicts'][] = $timing + ['reason' => $reason, 'blocks_save' => ! $preserved];
            } elseif (! isset($seen[$key]) && ! ($draft ?? $tour)->blocksDeparture($timing['local_date'], $timing['local_time'])
                && now()->lt($startsAt->copy()->subHours($timing['booking_cutoff_hours']))) {
                $preview['data'][] = $timing;
                $seen[$key] = true;
            }
        }

        return $preview;
    }

    private function previewConflict(Tour $tour, array $timing, ?TourDeparture $departure, array $authored, ?AvailabilityRule $rule, bool $manual): ?string
    {
        if ($departure !== null) {
            $sourceRule = $tour->availabilityRules->firstWhere('id', $departure->recurrence_rule_id);
            if ($departure->status !== TourDeparture::STATUS_ACTIVE || ! $departure->starts_at->isFuture()
                || ($sourceRule === null && $departure->authored_manually !== true)) {
                return 'existing_unavailable_departure';
            }

            $sameRule = $rule !== null && $rule->exists && $rule->id === $sourceRule?->id;
            $calendarDays = $sameRule ? $rule->calendar_days : ($sourceRule === null ? $departure->calendar_days : $sourceRule->calendar_days);
            if ($manual || ! $this->sameScheduleFacts($timing, [
                'local_date' => $departure->local_date,
                'local_time' => $departure->local_time,
                'timezone' => $departure->timezone,
                'calendar_days' => $calendarDays,
            ])) {
                return 'schedule_collision';
            }
        }

        foreach ($authored as $other) {
            if (! $this->sameScheduleFacts($timing, $other)
                || ($manual && $timing['booking_cutoff_hours'] !== self::DEFAULT_CUTOFF_HOURS)) {
                return 'schedule_collision';
            }
        }

        return null;
    }

    private function occurrenceKey(Carbon $start, ?int $optionId): string
    {
        return $optionId . ':' . $start->timestamp;
    }

    private function sameScheduleFacts(array $a, array $b): bool
    {
        return $a['local_date'] === $b['local_date'] && $a['local_time'] === $b['local_time']
            && $a['timezone'] === $b['timezone'] && $a['calendar_days'] === $b['calendar_days'];
    }

    private function resolveOption(Tour $tour, ?int $optionId): ?TourOption
    {
        if ($optionId === null) {
            if ($tour->hasOptionsConfigured()) {
                throw ValidationException::withMessages(['tour_option_id' => ['Select an active tour option.']]);
            }

            return null;
        }

        $option = $tour->options()->whereKey($optionId)->first();
        if (! $option) {
            throw new NotFoundHttpException('Tour option does not belong to this tour.');
        }
        if (! $option->isActive()) {
            throw ValidationException::withMessages(['tour_option_id' => ['Select an active tour option.']]);
        }

        return $option;
    }

    /**
     * @return Collection<int, TourDeparture>
     */
    public function generateForTour(
        Tour $tour,
        CarbonInterface $startDate,
        ?CarbonInterface $endDate = null,
        ?string $timezone = null,
        ?int $optionId = null
    ): Collection {
        if ($timezone !== null) {
            $this->validateTimezone($timezone);
        }
        $start = Carbon::parse($startDate->toDateString(), 'UTC')->startOfDay();
        $end = $start->copy()->addDays(self::MAX_HORIZON_DAYS);
        if ($endDate !== null) {
            $end = $end->min(Carbon::parse($endDate->toDateString(), 'UTC')->startOfDay());
        }

        return DB::transaction(function () use ($tour, $start, $end, $optionId): Collection {
            $lockedTour = $this->lockOwnedTour($tour);
            $lockedTour->load(['options', 'availabilityRules', 'availabilityExceptions']);
            $options = match (true) {
                $optionId !== null => [$this->resolveOption($lockedTour, $optionId)],
                $lockedTour->hasOptionsConfigured() => $lockedTour->activeOptions(),
                default => [null],
            };

            $generated = new Collection;
            foreach ($options as $option) {
                for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                    foreach ($this->generateDate($lockedTour, $option, $date) as $departure) {
                        $generated->push($departure);
                    }
                }
            }

            return $generated;
        });
    }

    public function generateForOption(
        TourOption $option,
        CarbonInterface $startDate,
        ?CarbonInterface $endDate = null,
        ?string $timezone = null,
    ): EloquentCollection {
        return new EloquentCollection($this->generateForTour(
            $option->tour, $startDate, $endDate, $timezone, $option->id,
        )->all());
    }

    /**
     * Resolve one day under an existing tour lock. Existing timing and withdrawn
     * identities win over recurrence regeneration.
     *
     * @return EloquentCollection<int, TourDeparture>
     */
    public function generateDate(Tour $tour, ?TourOption $option, Carbon $date): EloquentCollection
    {
        $generated = new EloquentCollection;
        $collisionWindow = $this->ruleCollisionWindow($tour);
        $ambiguous = $this->ambiguousRuleStarts($tour, $option, $date, $collisionWindow);
        foreach ($this->scheduledTimings($tour, $option, $date) as [$rule, $timing]) {
            $key = TourDeparture::query()
                ->where('tour_id', $tour->id)
                ->where('tour_option_id', $option?->id)
                ->where('starts_at', $timing['starts_at']);

            $departure = $key->first();
            if ($departure === null) {
                if (isset($ambiguous[$timing['starts_at']->timestamp])) {
                    continue;
                }
                try {
                    $departure = $this->insertDeparture($tour, $option, $timing + ['calendar_days' => $rule->calendar_days], self::DEFAULT_CUTOFF_HOURS, $rule);
                } catch (UniqueConstraintViolationException) {
                    $departure = $key->firstOrFail();
                }
            }

            if ($departure->local_date === $timing['local_date'] && $departure->local_time === $timing['local_time']
                && $departure->timezone === $timing['timezone'] && $departure->status === TourDeparture::STATUS_ACTIVE
                && $this->matchesSchedule($tour, $departure)) {
                $generated->push($departure);
            }
        }

        return $generated->unique();
    }

    /**
     * @return iterable<array{AvailabilityRule, array{starts_at: Carbon, local_date: string, local_time: string, timezone: string}}>
     */
    private function scheduledTimings(Tour $tour, ?TourOption $option, Carbon $date, bool $ignoreBlocks = false): iterable
    {
        if ($option !== null && ! $option->coversWeekday($date)) {
            return;
        }

        foreach ($tour->scheduleRulesForDate($date) as $rule) {
            $time = $option?->startTimeString() ?? $rule->getAttributes()['start_time'] ?? null;
            if ($rule->timezone === null || ! is_string($time) || (! $ignoreBlocks && $tour->blocksDeparture($date->toDateString(), $time))) {
                continue;
            }

            try {
                $timing = $this->resolveStartsAtInTimezone($date->toDateString(), $time, $rule->timezone);
            } catch (ValidationException) {
                // A nonexistent wall time has no recurrence at that instant.
                continue;
            }
            yield [$rule, $timing];
        }
    }

    private function ruleCollisionWindow(Tour $tour): ?int
    {
        $rules = $tour->availabilityRules->whereNotNull('timezone');
        if ($rules->pluck('timezone')->uniqueStrict()->count() > 1) {
            return self::COLLISION_WINDOW_DAYS;
        }

        return $rules->pluck('calendar_days')->uniqueStrict()->count() > 1 ? 0 : null;
    }

    /** @return array<int, true> */
    private function ambiguousRuleStarts(Tour $tour, ?TourOption $option, Carbon $date, ?int $window): array
    {
        if ($window === null) {
            return [];
        }

        $previous = [];
        $ambiguous = [];
        $end = $date->copy()->addDays($window);
        for ($near = $date->copy()->subDays($window); $near->lte($end); $near->addDay()) {
            foreach ($this->scheduledTimings($tour, $option, $near) as [$rule, $timing]) {
                $key = $timing['starts_at']->timestamp;
                $facts = $timing + ['calendar_days' => $rule->calendar_days];
                if (isset($previous[$key]) && ! $this->sameScheduleFacts($previous[$key], $facts)) {
                    $ambiguous[$key] = true;
                }
                $previous[$key] = $facts;
            }
        }

        return $ambiguous;
    }

    public function hasProjectedDate(Tour $tour, int $horizonDays): bool
    {
        if (! $tour->acceptsNewBookings() || $horizonDays <= 0) {
            return false;
        }

        if ($tour->availabilityRules->isNotEmpty()) {
            return $this->projectedDates($tour, $horizonDays, 1) !== [];
        }

        // Manual-only catalogs already have the complete candidate set in the
        // projection relation. Check each record instead of walking empty days.
        $optionIds = $tour->hasOptionsConfigured() ? $tour->activeOptions()->pluck('id')->all() : [null];
        $from = Carbon::yesterday('UTC')->toDateString();
        $until = Carbon::today('UTC')->addDays($horizonDays - 1)->toDateString();

        return $tour->scheduleDepartureProjection->contains(fn (TourDeparture $departure): bool => (
            $departure->local_date >= $from
            && $departure->local_date <= $until
            && in_array($departure->tour_option_id, $optionIds, true)
            && $departure->recurrence_rule_id === null
            && $departure->isBookable()
            && $this->matchesSchedule($tour, $departure)
        ));
    }

    public function projectedDates(Tour $tour, int $horizonDays, int $limit, ?TourOption $selectedOption = null): array
    {
        if (! $tour->acceptsNewBookings() || $limit <= 0) {
            return [];
        }

        $options = match (true) {
            $selectedOption !== null => [$selectedOption],
            $tour->hasOptionsConfigured() => $tour->activeOptions()->all(),
            default => [null],
        };
        if ($options === []) {
            return [];
        }

        $end = Carbon::today('UTC')->addDays($horizonDays - 1);
        $from = Carbon::yesterday('UTC');
        $stored = $tour->scheduleDepartureProjection->groupBy('local_date');
        $knownStarts = $tour->scheduleDepartureProjection->keyBy(
            fn (TourDeparture $departure): string => $this->occurrenceKey($departure->starts_at, $departure->tour_option_id),
        );
        $collisionWindow = $this->ruleCollisionWindow($tour);
        $dates = [];
        for ($date = $from; $date->lte($end); $date->addDay()) {
            $day = $date->toDateString();
            foreach ($options as $option) {
                $identities = ($stored[$day] ?? collect())
                    ->whereStrict('tour_option_id', $option?->id);

                if ($identities->contains(function (TourDeparture $departure) use ($tour, $option): bool {
                    $departure->setRelation('tourOption', $option);

                    return $departure->isBookable() && $this->matchesSchedule($tour, $departure);
                })) {
                    $dates[] = $day;
                    break;
                }

                $ambiguous = $this->ambiguousRuleStarts($tour, $option, $date, $collisionWindow);
                foreach ($this->scheduledTimings($tour, $option, $date) as [, $timing]) {
                    $start = $timing['starts_at'];
                    if (! $knownStarts->has($this->occurrenceKey($start, $option?->id))
                        && ! isset($ambiguous[$start->timestamp])
                        && now()->lt($start->copy()->subHours(self::DEFAULT_CUTOFF_HOURS))) {
                        $dates[] = $day;
                        break 2;
                    }
                }
            }

            if (count($dates) >= $limit) {
                break;
            }
        }

        return $dates;
    }

    private function insertDeparture(Tour $tour, ?TourOption $option, array $timing, int $cutoff, ?AvailabilityRule $rule = null): TourDeparture
    {
        return DB::transaction(fn (): TourDeparture => TourDeparture::create($timing + [
            'tour_id' => $tour->id,
            'tour_option_id' => $option?->id,
            'booking_cutoff_hours' => $cutoff,
            'status' => TourDeparture::STATUS_ACTIVE,
            'recurrence_rule_id' => $rule?->id,
        ]));
    }

    public function matchesSchedule(Tour $tour, TourDeparture $departure): bool
    {
        if ($tour->blocksDeparture($departure->local_date, $departure->local_time)) {
            return false;
        }

        if ($departure->recurrence_rule_id === null) {
            return $departure->authored_manually === true;
        }

        return $this->matchingRecurrenceRule($tour, $departure, $departure->recurrence_rule_id) !== null;
    }

    public function matchingRecurrenceRule(Tour $tour, TourDeparture $departure, ?int $requiredRuleId = null): ?AvailabilityRule
    {
        $date = Carbon::parse($departure->local_date, 'UTC');
        $option = $departure->tourOption;
        if ($option !== null && ! $option->coversWeekday($date)) {
            return null;
        }

        return $tour->scheduleRulesForDate($date)->first(function (AvailabilityRule $rule) use ($requiredRuleId, $option, $departure): bool {
            $time = $option?->startTimeString() ?? $rule->getRawOriginal('start_time');

            return ($requiredRuleId === null || $rule->id === $requiredRuleId)
                && is_string($time)
                && $rule->timezone === $departure->timezone
                && $departure->local_time === (strlen($time) === 5 ? "$time:00" : $time);
        });
    }

    public function updateDeparture(TourDeparture $departure, array $attributes, ?Tour $ownedTour = null): TourDeparture
    {
        return DB::transaction(function () use ($departure, $attributes, $ownedTour): TourDeparture {
            $tour = $this->lockOwnedTour($ownedTour ?? $departure->tour);
            $locked = TourDeparture::whereKey($departure->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== TourDeparture::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['status' => ['Only active departures can be updated.']]);
            }

            $locked->update(['booking_cutoff_hours' => $attributes['booking_cutoff_hours']]);
            if ($locked->wasChanged('booking_cutoff_hours')) {
                $tour->touch();
            }

            return $locked;
        });
    }

    public function cancelDeparture(
        TourDeparture $departure,
        bool $confirmBookedWithdrawal = false,
        ?Tour $ownedTour = null,
        bool $refreshProjection = true,
    ): TourDeparture {
        return DB::transaction(function () use ($departure, $confirmBookedWithdrawal, $ownedTour, $refreshProjection): TourDeparture {
            $tour = $this->lockOwnedTour($ownedTour ?? $departure->tour);
            $locked = TourDeparture::whereKey($departure->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === TourDeparture::STATUS_COMPLETED) {
                throw ValidationException::withMessages(['status' => ['Completed departures cannot be withdrawn.']]);
            }

            if ($locked->status === TourDeparture::STATUS_ACTIVE && ! $confirmBookedWithdrawal
                && $locked->bookings()->whereIn('status', [
                    Booking::STATUS_CONFIRMED, Booking::STATUS_COMPLETED, Booking::STATUS_PENDING_PAYMENT,
                ])->exists()) {
                throw ValidationException::withMessages(['status' => ['Confirm withdrawal of this date with existing bookings.']]);
            }

            if ($locked->status !== TourDeparture::STATUS_CANCELLED) {
                $status = $locked->hasPendingPayments() ? TourDeparture::STATUS_WITHDRAWING : TourDeparture::STATUS_CANCELLED;
                if ($status !== $locked->status) {
                    $wasOffered = $locked->status === TourDeparture::STATUS_ACTIVE;
                    $locked->update(['status' => $status]);
                    if ($wasOffered && $refreshProjection) {
                        $tour->touch();
                    }
                }
            }

            return $locked;
        });
    }

    public function finalizeWithdrawals(): void
    {
        TourDeparture::where('status', TourDeparture::STATUS_WITHDRAWING)
            ->with('tour')
            ->eachById(fn (TourDeparture $departure) => $this->cancelDeparture($departure, true));
    }
}
