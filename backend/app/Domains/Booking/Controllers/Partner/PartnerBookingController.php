<?php

namespace App\Domains\Booking\Controllers\Partner;

use App\Domains\Booking\Actions\GetPartnerBookingsAction;
use App\Domains\Booking\Actions\TransitionBookingStatusAction;
use App\Domains\Booking\Resources\PartnerBookingResource;
use App\Domains\Partner\Services\BookingService;
use App\Domains\Partner\Support\PartnerReadAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PartnerBookingController
{
    public function show(Request $request, string $reference, BookingService $service): JsonResponse
    {
        $booking = $service->getForPartner(
            $reference,
            $request->attributes->get('partner_id'),
            PartnerReadAccess::allows($request, PartnerReadAccess::CONTACT),
            PartnerReadAccess::allows($request, PartnerReadAccess::AUDIT),
        );
        abort_if($booking === null, 404);

        return (new PartnerBookingResource($booking))->response()->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request, GetPartnerBookingsAction $action): JsonResponse
    {
        $validated = $request->validate([
            'tour_slug' => 'sometimes|string|max:255',
            'status' => 'sometimes|string|in:pending_payment,confirmed,completed,cancelled,no_show,expired,cancellation_requested',
            'tour_id' => 'sometimes|integer|min:1',
            'period' => 'sometimes|string|in:all,upcoming,history',
            'search' => 'sometimes|string|max:100',
            'date_from' => 'sometimes|date_format:Y-m-d',
            'date_to' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'page' => 'sometimes|integer|min:1',
        ]);

        $result = $action->execute(
            $request->attributes->get('partner_id'),
            $validated,
            PartnerReadAccess::allows($request, PartnerReadAccess::CONTACT),
        );

        $result['can_open_details'] = PartnerReadAccess::allows($request, PartnerReadAccess::DETAIL);

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function updateStatus(Request $request, string $reference, TransitionBookingStatusAction $action): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|string|in:completed',
        ]);

        // L4: HttpExceptions thrown by the action are rendered as JSON by
        // Laravel's handler for api-grouped requests.
        $result = $action->execute(
            reference: $reference,
            partner: $request->user(),
            targetStatus: $validated['status'],
        );

        return response()->json($result);
    }
}
