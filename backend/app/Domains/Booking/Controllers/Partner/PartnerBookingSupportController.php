<?php

namespace App\Domains\Booking\Controllers\Partner;

use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Booking\Services\BookingSupportRequestService;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PartnerBookingSupportController
{
    public function __construct(private readonly BookingSupportRequestService $service) {}

    public function index(Request $request, string $reference): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::SUPPORT_READ);
        $booking = PartnerFinanceSupportAccess::findAuthorizedBooking($partner, $reference);
        abort_if($booking === null, 404);

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'cursor' => ['nullable', 'string', 'max:512'],
        ]);

        $result = $this->service->listForBooking($partner, $booking, $validated['cursor'] ?? null, (int) ($validated['limit'] ?? 20));

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $reference): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::SUPPORT_CREATE);
        $booking = PartnerFinanceSupportAccess::findAuthorizedBooking($partner, $reference);
        abort_if($booking === null, 404);

        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128 || preg_match('/[\x00-\x1F\x7F]/', $idempotencyKey)) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['A valid Idempotency-Key header (1-128 printable characters) is required.'],
            ]);
        }

        $validated = $request->validate([
            'category' => ['required', Rule::in(BookingSupportRequest::CATEGORIES)],
            'request_body' => ['required', 'string', 'max:2000'],
            'follow_up_of_reference' => ['nullable', 'string', 'max:32'],
            'status' => ['prohibited'],
            'assigned_to_user_id' => ['prohibited'],
            'assigned_at' => ['prohibited'],
            'resolved_by_user_id' => ['prohibited'],
            'resolved_at' => ['prohibited'],
            'resolution_body' => ['prohibited'],
            'accepted_partner_id' => ['prohibited'],
            'booking_id' => ['prohibited'],
            'created_by_user_id' => ['prohibited'],
            'version' => ['prohibited'],
            'reference' => ['prohibited'],
            'follow_up_of_request_id' => ['prohibited'],
            'idempotency_key' => ['prohibited'],
            'payload_fingerprint' => ['prohibited'],
        ]);

        $body = trim(str_replace(["\r\n", "\r"], "\n", (string) $validated['request_body']));
        if ($body === '' || mb_strlen($body, 'UTF-8') > 2000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body)) {
            throw ValidationException::withMessages(['request_body' => ['Invalid request body.']]);
        }

        $result = $this->service->createForBooking(
            $partner,
            $request->user(),
            $booking,
            $idempotencyKey,
            (string) $validated['category'],
            $body,
            $validated['follow_up_of_reference'] ?? null,
        );

        $status = $result['created'] ? 201 : 200;

        return response()->json([
            'data' => $this->service->serializeForSupplier($result['request'], $booking),
        ], $status)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $reference, string $caseReference): JsonResponse
    {
        $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::SUPPORT_READ);
        $booking = PartnerFinanceSupportAccess::findAuthorizedBooking($partner, $reference);
        abort_if($booking === null, 404);

        $case = $this->service->findForBooking($partner, $booking, $caseReference);
        abort_if($case === null, 404);

        return response()->json([
            'data' => $this->service->serializeForSupplier($case, $booking),
        ])->header('Cache-Control', 'private, no-store');
    }
}
