<?php

namespace App\Domains\Booking\Controllers;

use App\Domains\Booking\Models\BookingMessageReport;
use App\Domains\Booking\Services\BookingMessaging;
use App\Domains\Booking\Support\BookingMessageAccess as Access;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class BookingMessagingController
{
    public function __construct(private readonly BookingMessaging $messaging) {}

    public function inbox(Request $request): JsonResponse
    {
        [$user, $actor, $partnerId] = $this->authorizeActor($request, Access::READ);
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'before' => ['nullable', 'integer', 'min:1']]);

        return $this->privateResponse($this->messaging->inbox(
            $actor, $user->id, $partnerId, $filters['search'] ?? '', isset($filters['before']) ? (int) $filters['before'] : null,
        ));
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        [$user, $actor, $partnerId] = $this->authorizeActor($request, Access::READ);
        $filters = $request->validate(['before' => ['nullable', 'integer', 'min:1']]);

        return $this->privateResponse(['data' => $this->messaging->history(
            $user, $actor, $partnerId, $reference, isset($filters['before']) ? (int) $filters['before'] : null,
        )]);
    }

    public function send(Request $request, string $reference): JsonResponse
    {
        [$user, $actor, $partnerId] = $this->authorizeActor($request, Access::SEND);
        $input = $request->validate([
            'client_request_id' => ['required', 'uuid'],
            'body' => ['required', 'string', 'max:2000', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'],
        ]);
        $result = $this->messaging->send($user, $actor, $partnerId, $reference, strtolower($input['client_request_id']), trim($input['body']));

        return $this->privateResponse(['data' => $result['data']], $result['created'] ? 201 : 200);
    }

    public function read(Request $request, string $reference): JsonResponse
    {
        [$user, $actor, $partnerId] = $this->authorizeActor($request, Access::MARK_READ);
        $input = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);

        return $this->privateResponse(['data' => [
            'unread_count' => $this->messaging->markRead($user, $actor, $partnerId, $reference, (int) $input['message_id']),
        ]]);
    }

    public function report(Request $request, string $reference, string $messageId): JsonResponse
    {
        [$user, $actor, $partnerId] = $this->authorizeActor($request, Access::REPORT);
        $input = $request->validate(['reason' => ['required', Rule::in(BookingMessageReport::REASONS)]]);
        $id = filter_var($messageId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);
        $result = $this->messaging->report($user, $actor, $partnerId, $reference, $id, $input['reason']);

        return $this->privateResponse(['data' => $result['data']], $result['created'] ? 201 : 200);
    }

    /** @return array{User, string, ?int} */
    private function authorizeActor(Request $request, string $ability): array
    {
        /** @var User $user */
        $user = $request->user();
        $supplier = $request->routeIs('partner.booking-messages.*');
        $partnerId = $supplier ? (int) $request->attributes->get('partner_id') : null;
        abort_unless($supplier ? $user->role === 'partner' && $partnerId > 0 : $user->role === 'traveler', 404);
        abort_unless(Access::allows($user, $ability), 403);

        return [$user, $supplier ? Access::SUPPLIER : Access::TRAVELER, $partnerId];
    }

    private function privateResponse(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store');
    }
}
