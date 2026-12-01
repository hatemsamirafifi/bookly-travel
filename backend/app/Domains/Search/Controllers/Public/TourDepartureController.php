<?php

namespace App\Domains\Search\Controllers\Public;

use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Services\PricingTierService;
use App\Domains\Partner\Services\TourDepartureService;
use App\Models\Tour;
use App\Models\TourDeparture;
use App\Models\TourOption;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TourDepartureController extends Controller
{
    public const MAX_QUERY_WINDOW_DAYS = 60;

    public function __construct(
        private readonly PricingTierService $pricingService,
        private readonly TourDepartureService $schedule,
    ) {}

    public function index(Request $request, string $slug): JsonResponse
    {
        $validated = $request->validate([
            'option_id' => 'sometimes|nullable|integer|min:1',
            'date_from' => 'required|date_format:Y-m-d',
            'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
            'participants' => 'sometimes|nullable|integer|min:1',
            'participant_count' => 'sometimes|nullable|integer|min:1',
        ]);

        $dateFrom = Carbon::parse($validated['date_from']);
        $dateTo = Carbon::parse($validated['date_to']);

        if ($dateFrom->diffInDays($dateTo) > self::MAX_QUERY_WINDOW_DAYS) {
            throw ValidationException::withMessages([
                'date_to' => ['Date range query cannot exceed 60 days.'],
            ]);
        }

        $observed = Tour::where('slug', $slug)->first();
        if ($observed === null) {
            return response()->json(['message' => 'Tour not found.'], 404);
        }

        return DB::transaction(function () use ($observed, $validated, $dateFrom, $dateTo): JsonResponse {
            $owner = Partner::whereKey($observed->partner_id)->sharedLock()->first();
            $tour = Tour::whereKey($observed->id)->where('partner_id', $observed->partner_id)
                ->where('slug', $observed->slug)->lockForUpdate()->first();
            if ($tour === null || $owner === null) {
                return response()->json(['message' => 'Tour not found.'], 404);
            }
            $tour->setRelation('partnerRecord', $owner);

            return $this->offers($tour, $validated, $dateFrom, $dateTo);
        });
    }

    private function offers(Tour $tour, array $validated, Carbon $dateFrom, Carbon $dateTo): JsonResponse
    {
        if ($tour->status === 'archived' && $tour->published_at !== null) {
            return response()->json(['message' => 'This tour is no longer available.'], 410);
        }

        if ($tour->status !== 'published') {
            return response()->json(['message' => 'Tour not found.'], 404);
        }

        if (! $tour->hasEligiblePublicOwner()) {
            return response()->json(['message' => 'Tour not found.'], 404);
        }

        if (! $tour->acceptsNewBookings()) {
            return response()->json(['data' => [], 'availability_enabled' => false]);
        }

        $optionId = isset($validated['option_id']) ? (int) $validated['option_id'] : null;
        $tour->load(['options', 'availabilityRules', 'availabilityExceptions']);
        if ($optionId !== null && ! $tour->activeOptions()->contains('id', $optionId)) {
            return response()->json(['data' => [], 'availability_enabled' => true]);
        }

        $this->schedule->generateForTour($tour, $dateFrom, $dateTo, optionId: $optionId);
        $participantCount = (int) ($validated['participants'] ?? $validated['participant_count'] ?? 1);

        $departures = $tour->departures()
            ->active()
            ->whereBetween('local_date', [$validated['date_from'], $validated['date_to']])
            ->when($tour->hasOptionsConfigured(),
                fn ($query) => $query->whereIn('tour_option_id', $tour->activeOptions()->pluck('id')),
                fn ($query) => $query->whereNull('tour_option_id'),
            )
            ->when($optionId !== null, fn ($query) => $query->where('tour_option_id', $optionId))
            ->with(['tourOption.pricingTiers', 'recurrenceRule'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        $data = $departures
            ->filter(fn (TourDeparture $departure) => $this->schedule->matchesSchedule($tour, $departure))
            ->map(function (TourDeparture $departure) use ($tour, $participantCount): array {
                $option = $departure->tourOption;
                $min = (int) ($tour->group_size_min ?? 1);
                $max = (int) ($option->group_size_max ?? $tour->group_size_max ?? 10);
                $pricing = $option instanceof TourOption
                    ? $this->pricingService->calculatePrice($option, $participantCount, $tour)
                    : $this->pricingService->calculateTourPrice($tour, $participantCount);

                return $departure->timingSnapshot($tour) + [
                    'tour_id' => $tour->id,
                    'tour_option_id' => $departure->tour_option_id,
                    'booking_cutoff_hours' => $departure->booking_cutoff_hours,
                    'is_bookable' => $departure->isBookable() && $participantCount >= $min && $participantCount <= $max,
                    'pricing' => $pricing,
                ];
            })
            ->values();

        return response()->json(['data' => $data, 'availability_enabled' => true]);
    }
}
