<?php

namespace App\Domains\Partner\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Queries\SupplierBookingSchedule;
use App\Domains\Partner\Models\AvailabilityRule;
use App\Domains\Partner\Models\Partner;
use App\Domains\Reviews\Models\Review;
use App\Models\Tour;
use App\Models\TourRevisionRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ActionCenterService
{
    public function __construct(
        private readonly TourDepartureService $schedule,
        private readonly TourRevisionPayloadService $payloads,
    ) {}

    public function read(Partner $partner, string $locale): array
    {
        $now = Carbon::now('UTC')->toIso8601String();
        $start = SupplierBookingSchedule::START;
        $zone = SupplierBookingSchedule::ZONE;
        $bookings = Booking::forSupplier($partner->id)->whereIn('bookings.status', [
            Booking::STATUS_CONFIRMED,
            Booking::STATUS_CANCELLATION_REQUESTED,
        ]);

        SupplierBookingSchedule::joinLegacyDeparture($bookings);
        $today = "((?::timestamptz AT TIME ZONE {$zone})::date = bookings.tour_date)";
        $pickupMissing = "bookings.tour_option_id IS NOT NULL AND btrim(coalesce(bookings.tour_option_pickup_instructions, '')) = ''";
        $counts = (clone $bookings)->toBase()->selectRaw(
            "count(*) FILTER (WHERE {$today}) AS today,
             count(*) FILTER (WHERE bookings.status = 'confirmed' AND {$start} >= ?) AS upcoming_confirmed,
             coalesce(sum(bookings.participant_count) FILTER (WHERE bookings.status = 'confirmed' AND {$start} >= ?), 0) AS participants,
             count(*) FILTER (WHERE bookings.status = 'confirmed' AND {$start} >= ? AND {$pickupMissing}) AS missing_pickup,
             count(*) FILTER (WHERE bookings.status = 'confirmed' AND ({$start}) IS NULL) AS timing_unknown,
             count(*) FILTER (WHERE bookings.status = 'cancellation_requested') AS cancellation_requests",
            [$now, $now, $now, $now],
        )->first();

        $attention = $bookings->with(['tour.translations', 'departure'])
            ->where(fn (Builder $query) => $query->whereRaw($today, [$now])
                ->orWhere(fn (Builder $future) => $future->where('bookings.status', Booking::STATUS_CONFIRMED)
                    ->whereRaw("{$start} >= ?", [$now])))
            ->orderByRaw("CASE WHEN {$today} THEN 0 ELSE 1 END", [$now])
            ->orderByRaw("{$start} ASC NULLS LAST")
            ->orderBy('bookings.id')
            ->limit(8)->get(['bookings.*'])->map(function (Booking $booking): array {
                $departure = $booking->purchasedDeparture();

                return [
                    'reference' => $booking->reference,
                    'title' => $booking->supplierTourTitle(),
                    'status' => $booking->status,
                    'participants' => $booking->participant_count,
                    'date' => $booking->tour_date->toDateString(),
                    'time' => isset($departure['local_time']) ? substr($departure['local_time'], 0, 5) : null,
                    'timezone' => $departure['timezone'] ?? null,
                    'missing_pickup' => $booking->tour_option_id !== null
                        && trim((string) $booking->tour_option_pickup_instructions) === '',
                ];
            });

        return [
            'bookings' => [
                'today' => (int) $counts->today,
                'upcoming_confirmed' => (int) $counts->upcoming_confirmed,
                'participants' => (int) $counts->participants,
                'missing_pickup' => (int) $counts->missing_pickup,
                'timing_unknown' => (int) $counts->timing_unknown,
                'cancellation_requests' => (int) $counts->cancellation_requests,
                'departures' => $attention,
            ],
            'products' => $this->productWarnings($partner, $locale),
            'account' => [
                'approval' => $partner->onboarding_status === 'complete' ? 'approved' : $partner->onboarding_status,
                'stripe' => match (true) {
                    $partner->isPayoutReady() => 'ready',
                    $partner->stripe_account_id !== null => 'incomplete',
                    default => 'not_connected',
                },
            ],
        ];
    }

    private function productWarnings(Partner $partner, string $locale): array
    {
        $counts = array_fill_keys([
            'review_requested', 'content_incomplete', 'closed_sales', 'sales_suspended',
            'missing_schedule', 'ended_schedule', 'no_eligible_dates',
        ], 0);
        $warnings = [];

        $partner->tours()
            ->where(fn (Builder $query) => $query->where('status', 'published')
                ->orWhereHas('revisionRequests', fn (Builder $requests) => $requests->where('state', TourRevisionRequest::STATE_OPEN)))
            ->withExists([
                'revisionRequests as has_open_review' => fn (Builder $query) => $query->where('state', TourRevisionRequest::STATE_OPEN),
                'departures as has_authored_departures' => fn (Builder $query) => $query->where('authored_manually', true),
            ])
            ->withMax(
                ['departures as latest_authored_departure_at' => fn (Builder $query) => $query->where('authored_manually', true)],
                'starts_at',
            )
            ->with(['translations', 'options', 'availabilityRules', 'availabilityExceptions', 'scheduleDepartureProjection'])
            ->chunkById(25, function ($tours) use ($locale, &$counts, &$warnings): void {
                foreach ($tours as $tour) {
                    $issues = $this->tourIssues($tour);
                    foreach ($issues as $issue) {
                        $counts[$issue]++;
                    }

                    if ($issues !== [] && count($warnings) < 6) {
                        $warnings[] = [
                            'id' => $tour->id,
                            'title' => $tour->translations->firstWhere('locale', $locale)->title
                                ?? $tour->sourceTranslation()?->title,
                            'issues' => $issues,
                        ];
                    }
                }
            });

        return ['counts' => $counts, 'warnings' => $warnings, 'horizon_days' => 90];
    }

    /**
     * Count visible reviews without any supplier response across the partner's
     * tours. Hidden/flagged reviews and restricted readers are never counted
     * (the controller omits the whole block unless ReviewResponderAccess allows).
     */
    public function unansweredVisibleReviewCount(Partner $partner): int
    {
        return Review::query()
            ->where('status', 'visible')
            ->whereHas('tour', fn (Builder $query) => $query->where('partner_id', $partner->id))
            ->whereDoesntHave('reviewResponse')
            ->count();
    }

    /** @return list<string> */
    private function tourIssues(Tour $tour): array
    {
        $issues = $tour->getAttribute('has_open_review') ? ['review_requested'] : [];
        if ($tour->status !== 'published') {
            return $issues;
        }

        $hasValidContent = $this->hasValidContent($tour);
        if (! $hasValidContent) {
            $issues[] = 'content_incomplete';
        }
        if ($tour->availability_enabled !== true) {
            $issues[] = 'closed_sales';
        }
        if ($tour->isSalesSuspended()) {
            $issues[] = 'sales_suspended';
        }

        $hasSchedule = $this->hasSchedule($tour);
        if (! $hasSchedule) {
            $issues[] = 'missing_schedule';
        } elseif ($tour->availability_enabled === true && $this->hasEndedSchedule($tour)) {
            $issues[] = 'ended_schedule';
        } elseif ($tour->acceptsNewBookings() && $hasValidContent && ! $this->schedule->hasProjectedDate($tour, 90)) {
            $issues[] = 'no_eligible_dates';
        }

        return $issues;
    }

    /**
     * Required source fields intentionally reuse TourRevisionPayloadService's
     * full-snapshot validation semantics (required title/description bounds)
     * instead of inventing a second content rule set.
     */
    private function hasValidContent(Tour $tour): bool
    {
        if (! $tour->hasValidPricing()) {
            return false;
        }

        $source = $tour->sourceTranslation();
        if ($source === null) {
            return false;
        }

        $errors = $this->payloads->validateFullSnapshot([
            'source' => [
                'title' => $source->title,
                'description' => $source->description,
            ],
            'options' => [],
        ]);

        return $errors === [];
    }

    private function hasSchedule(Tour $tour): bool
    {
        return $this->scheduleRules($tour)->isNotEmpty()
            || (bool) $tour->getAttribute('has_authored_departures');
    }

    /**
     * A schedule is ended when every persisted definition has finished:
     * authored manual departures all started in the past and every enabled
     * recurring/specific-date rule range ended before today in its timezone.
     */
    private function hasEndedSchedule(Tour $tour): bool
    {
        $hasOpenDefinition = false;

        foreach ($this->scheduleRules($tour) as $rule) {
            if (! $this->ruleHasEnded($rule)) {
                $hasOpenDefinition = true;
                break;
            }
        }

        if (! $hasOpenDefinition && $tour->getAttribute('has_authored_departures')) {
            $latest = $tour->getAttribute('latest_authored_departure_at');
            $hasOpenDefinition = $latest !== null
                && Carbon::parse($latest, 'UTC')->greaterThan(Carbon::now('UTC'));
        }

        return ! $hasOpenDefinition;
    }

    /** @return Collection<int, AvailabilityRule> */
    private function scheduleRules(Tour $tour)
    {
        return $tour->availabilityRules
            ->filter(fn (AvailabilityRule $rule): bool => filled($rule->timezone))
            ->values();
    }

    private function ruleHasEnded(AvailabilityRule $rule): bool
    {
        $timezone = filled($rule->timezone) ? (string) $rule->timezone : 'UTC';
        $localToday = Carbon::today($timezone)->toDateString();

        if ($rule->rule_type === 'specific_date') {
            $date = $rule->start_date?->toDateString();

            return $date !== null && $date < $localToday;
        }

        $end = $rule->end_date?->toDateString();

        return $end !== null && $end < $localToday;
    }
}
