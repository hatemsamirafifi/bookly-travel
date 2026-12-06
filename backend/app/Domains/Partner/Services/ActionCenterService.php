<?php

namespace App\Domains\Partner\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Queries\SupplierBookingSchedule;
use App\Domains\Partner\Models\Partner;
use App\Models\Tour;
use App\Models\TourRevisionRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class ActionCenterService
{
    public function __construct(private readonly TourDepartureService $schedule) {}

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
            'review_requested', 'content_incomplete', 'closed_sales', 'missing_schedule', 'no_eligible_dates',
        ], 0);
        $warnings = [];

        $partner->tours()
            ->where(fn (Builder $query) => $query->where('status', 'published')
                ->orWhereHas('revisionRequests', fn (Builder $requests) => $requests->where('state', TourRevisionRequest::STATE_OPEN)))
            ->withExists([
                'revisionRequests as has_open_review' => fn (Builder $query) => $query->where('state', TourRevisionRequest::STATE_OPEN),
                'departures as has_authored_departures' => fn (Builder $query) => $query->where('authored_manually', true),
            ])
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

    /** @return list<string> */
    private function tourIssues(Tour $tour): array
    {
        $issues = $tour->getAttribute('has_open_review') ? ['review_requested'] : [];
        if ($tour->status !== 'published') {
            return $issues;
        }

        $hasSchedule = $tour->availabilityRules->contains(fn ($rule) => filled($rule->timezone))
            || $tour->getAttribute('has_authored_departures');
        $hasValidContent = filled($tour->sourceTranslation()?->title) && $tour->hasValidPricing();
        if (! $hasValidContent) {
            $issues[] = 'content_incomplete';
        }
        if (! $tour->acceptsNewBookings()) {
            $issues[] = 'closed_sales';
        }
        if (! $hasSchedule) {
            $issues[] = 'missing_schedule';
        } elseif ($tour->acceptsNewBookings() && $hasValidContent && $this->schedule->projectedDates($tour, 90, 1) === []) {
            $issues[] = 'no_eligible_dates';
        }

        return $issues;
    }
}
