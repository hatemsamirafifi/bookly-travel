<?php

namespace App\Domains\Partner\Controllers;

use App\Domains\Partner\Services\TourDepartureService;
use App\Domains\Partner\Services\TourService;
use App\Models\Tour;
use App\Models\TourDeparture;
use App\Models\TourOption;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class TourDepartureController extends Controller
{
    public function __construct(
        private readonly TourService $tourService,
        private readonly TourDepartureService $departureService,
    ) {}

    private function getOwnedTour(Request $request, string $tourId): Tour
    {
        $partnerId = (int) $request->attributes->get('partner_id');
        $tour = $this->tourService->getForPartner((int) $tourId, $partnerId);

        if (! $tour) {
            abort(404, 'Tour not found or access denied.');
        }

        return $tour;
    }

    public function index(Request $request, string $tourId): JsonResponse
    {
        $tour = $this->getOwnedTour($request, $tourId);

        $filters = $request->validate([
            'tour_option_id' => 'sometimes|nullable|integer|min:1',
            'date_from' => 'sometimes|nullable|date_format:Y-m-d',
            'date_to' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:date_from',
            'status' => 'sometimes|nullable|string|in:active,withdrawing,cancelled,completed',
        ]);

        $departures = $this->departureService->listForTour($tour, $filters);
        $options = $tour->activeOptions()
            ->values()
            ->map(fn (TourOption $option): array => [
                'id' => (int) $option->id,
                'title' => (string) $option->title,
                'start_time' => $option->startTimeString(),
                'group_size_max' => $option->group_size_max,
            ])
            ->all();

        return response()->json([
            'data' => $departures,
            'meta' => [
                'total' => count($departures),
                'max_horizon_days' => TourDepartureService::MAX_HORIZON_DAYS,
                'options' => $options,
            ],
        ]);
    }

    public function store(Request $request, string $tourId): JsonResponse
    {
        $tour = $this->getOwnedTour($request, $tourId);

        $validated = $request->validate([
            'tour_option_id' => 'nullable|integer|min:1',
            'local_date' => 'required|date_format:Y-m-d',
            'local_time' => ['required', 'string', 'regex:/^([01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/'],
            'timezone' => 'required|string|timezone:all',
            'capacity' => 'prohibited',
            'booking_cutoff_hours' => 'sometimes|nullable|integer|min:0|max:8760',
            'calendar_days' => 'sometimes|nullable|integer|between:1,365',
        ]);

        $option = isset($validated['tour_option_id'])
            ? $tour->options()->whereKey($validated['tour_option_id'])->firstOrFail()
            : null;

        $departure = $this->departureService->createDeparture($tour, $option, $validated);

        return response()->json([
            'data' => $this->departureService->serializeDeparture($departure),
            'message' => 'Departure created successfully.',
        ], 201);
    }

    public function generate(Request $request, string $tourId): JsonResponse
    {
        $tour = $this->getOwnedTour($request, $tourId);

        $validated = $request->validate([
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:start_date',
            'timezone' => 'required|string|timezone:all',
            'tour_option_id' => 'sometimes|nullable|integer|min:1',
        ]);

        $startDate = Carbon::parse($validated['start_date']);
        $endDate = ! empty($validated['end_date'])
            ? Carbon::parse($validated['end_date'])
            : $startDate->copy()->addDays(TourDepartureService::MAX_HORIZON_DAYS);

        if ($startDate->diffInDays($endDate) > TourDepartureService::MAX_HORIZON_DAYS) {
            throw ValidationException::withMessages([
                'end_date' => ['Departure generation horizon cannot exceed 180 days.'],
            ]);
        }

        $optionId = isset($validated['tour_option_id']) ? (int) $validated['tour_option_id'] : null;

        $generated = $this->departureService->generateForTour(
            $tour,
            $startDate,
            $endDate,
            $validated['timezone'],
            $optionId
        );

        $serialized = $generated->map(fn (TourDeparture $departure): array => $this->departureService->serializeDeparture($departure)
        )->values()->all();

        return response()->json([
            'data' => $serialized,
            'meta' => [
                'generated_count' => count($serialized),
            ],
            'message' => 'Departures generated successfully.',
        ]);
    }

    public function update(Request $request, string $tourId, string $departureId): JsonResponse
    {
        $tour = $this->getOwnedTour($request, $tourId);

        $departure = TourDeparture::where('tour_id', $tour->id)
            ->where('id', (int) $departureId)
            ->firstOrFail();

        $validated = $request->validate([
            'capacity' => 'prohibited',
            'booking_cutoff_hours' => 'required|integer|min:0|max:8760',
        ]);

        $updated = $this->departureService->updateDeparture($departure, $validated, $tour);

        return response()->json([
            'data' => $this->departureService->serializeDeparture($updated),
            'message' => 'Departure updated successfully.',
        ]);
    }

    public function cancel(Request $request, string $tourId, string $departureId): JsonResponse
    {
        $tour = $this->getOwnedTour($request, $tourId);

        $departure = TourDeparture::where('tour_id', $tour->id)
            ->where('id', (int) $departureId)
            ->firstOrFail();

        $validated = $request->validate([
            'confirm_booked_cancellation' => 'sometimes|boolean',
        ]);

        $cancelled = $this->departureService->cancelDeparture(
            $departure,
            (bool) ($validated['confirm_booked_cancellation'] ?? false),
            $tour,
        );

        return response()->json([
            'data' => $this->departureService->serializeDeparture($cancelled),
            'message' => 'Date withdrawn from new bookings.',
        ]);
    }
}
