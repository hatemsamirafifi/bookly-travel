<?php

namespace App\Domains\Booking\Services;

use App\Domains\Admin\Policies\BookingSupportRequestPolicy;
use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Partner\Models\Partner;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingSupportRequestService
{
    public function __construct(
        private readonly GovernanceAuditService $governanceAuditService,
        private readonly BookingSupportNotificationService $supportNotifications,
    ) {}

    public function listForBooking(Partner $partner, Booking $booking, ?string $cursor, int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));

        $query = BookingSupportRequest::query()
            ->where('booking_id', $booking->id)
            ->where('accepted_partner_id', $partner->id)
            ->with('followUpOf:id,reference')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');

        if ($cursor !== null && $cursor !== '') {
            [$cursorCreatedAt, $cursorId, $cursorBookingId, $cursorPartnerId] = $this->decodeCursor($cursor);
            if ((int) $cursorBookingId !== (int) $booking->id || (int) $cursorPartnerId !== (int) $partner->id) {
                throw ValidationException::withMessages(['cursor' => ['Invalid cursor.']]);
            }
            $query->where(function ($q) use ($cursorCreatedAt, $cursorId) {
                $q->where('created_at', '<', $cursorCreatedAt)
                    ->orWhere(function ($q2) use ($cursorCreatedAt, $cursorId) {
                        $q2->where('created_at', '=', $cursorCreatedAt)->where('id', '<', $cursorId);
                    });
            });
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $data = $rows->take($limit)->values();

        $nextCursor = null;
        if ($hasMore) {
            $last = $data->last();
            $nextCursor = $this->encodeCursor(
                CarbonImmutable::parse($last->created_at)->utc()->toIso8601ZuluString('microsecond'),
                (int) $last->id,
                (int) $booking->id,
                (int) $partner->id,
            );
        }

        return [
            'data' => $data->map(fn (BookingSupportRequest $r) => $this->serializeForSupplier($r, $booking))->all(),
            'meta' => ['next_cursor' => $nextCursor],
        ];
    }

    public function findForBooking(Partner $partner, Booking $booking, string $caseReference): ?BookingSupportRequest
    {
        return BookingSupportRequest::query()
            ->where('reference', $caseReference)
            ->where('booking_id', $booking->id)
            ->where('accepted_partner_id', $partner->id)
            ->with('followUpOf:id,reference')
            ->first();
    }

    public function createForBooking(Partner $partner, User $actor, Booking $booking, string $idempotencyKey, string $category, string $requestBody, ?string $followUpReference = null): array
    {
        $idempotencyKey = trim($idempotencyKey);
        $requestBody = trim(str_replace(["\r\n", "\r"], "\n", $requestBody));

        if (! in_array($category, BookingSupportRequest::CATEGORIES, true)) {
            throw ValidationException::withMessages(['category' => ['Invalid category.']]);
        }
        if (strlen($idempotencyKey) < 1 || strlen($idempotencyKey) > 128 || preg_match('/[\x00-\x1F\x7F]/', $idempotencyKey)) {
            throw ValidationException::withMessages(['idempotency_key' => ['Invalid idempotency key.']]);
        }
        if (mb_strlen($requestBody, 'UTF-8') < 1 || mb_strlen($requestBody, 'UTF-8') > 2000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $requestBody)) {
            throw ValidationException::withMessages(['request_body' => ['Invalid request body.']]);
        }

        $followUp = null;
        if ($followUpReference !== null) {
            $followUpReference = trim($followUpReference);
            if ($followUpReference === '') {
                throw ValidationException::withMessages(['follow_up_of_reference' => ['Follow-up reference invalid.']]);
            }
            $followUp = BookingSupportRequest::query()
                ->where('reference', $followUpReference)
                ->where('booking_id', $booking->id)
                ->where('accepted_partner_id', $partner->id)
                ->first();
            if (! $followUp) {
                throw ValidationException::withMessages(['follow_up_of_reference' => ['Follow-up reference invalid.']]);
            }
            if ($followUp->status !== BookingSupportRequest::STATUS_RESOLVED) {
                throw ValidationException::withMessages(['follow_up_of_reference' => ['Follow-up may only reference a resolved case.']]);
            }
        }

        $fingerprint = hash('sha256', json_encode([
            'booking_id' => (int) $booking->getKey(),
            'category' => $category,
            'request_body' => $requestBody,
            'follow_up_of_request_id' => $followUp?->getKey(),
        ], JSON_THROW_ON_ERROR));

        $existing = BookingSupportRequest::query()
            ->where('accepted_partner_id', $partner->id)
            ->where('created_by_user_id', $actor->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            if (hash_equals($existing->payload_fingerprint, $fingerprint) && (int) $existing->booking_id === (int) $booking->getKey()) {
                return ['request' => $existing->load('followUpOf:id,reference'), 'created' => false];
            }
            abort(409, 'Idempotency key was already used with a different request payload.');
        }

        try {
            // Wrap insert in a savepoint-aware transaction so PostgreSQL unique
            // violations (23505) do not leave an enclosing transaction aborted (25P02).
            $case = DB::transaction(static fn (): BookingSupportRequest => BookingSupportRequest::create([
                'reference' => BookingSupportRequest::generateReference(),
                'booking_id' => $booking->id,
                'accepted_partner_id' => $partner->id,
                'created_by_user_id' => $actor->id,
                'category' => $category,
                'status' => BookingSupportRequest::STATUS_OPEN,
                'follow_up_of_request_id' => $followUp?->getKey(),
                'request_body' => $requestBody,
                'version' => 1,
                'idempotency_key' => $idempotencyKey,
                'payload_fingerprint' => $fingerprint,
            ]));
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            if ($sqlState === '23505' || str_contains($e->getMessage(), 'booking_support_requests_idempotency_unique')) {
                $winner = BookingSupportRequest::query()
                    ->where('accepted_partner_id', $partner->id)
                    ->where('created_by_user_id', $actor->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($winner) {
                    if (hash_equals($winner->payload_fingerprint, $fingerprint) && (int) $winner->booking_id === (int) $booking->getKey()) {
                        return ['request' => $winner->load('followUpOf:id,reference'), 'created' => false];
                    }
                    abort(409, 'Idempotency key was already used with a different request payload.');
                }
            }
            throw $e;
        }

        return ['request' => $case->load('followUpOf:id,reference'), 'created' => true];
    }

    public function assign(User $actor, int $requestId, int $assigneeUserId, int $expectedVersion): BookingSupportRequest
    {
        return $this->transition($actor, $requestId, $assigneeUserId, $expectedVersion, 'assign', null);
    }

    public function reassign(User $actor, int $requestId, int $assigneeUserId, int $expectedVersion): BookingSupportRequest
    {
        return $this->transition($actor, $requestId, $assigneeUserId, $expectedVersion, 'reassign', null);
    }

    public function resolve(User $actor, int $requestId, string $resolutionBody, int $expectedVersion): BookingSupportRequest
    {
        $normalized = trim(str_replace(["\r\n", "\r"], "\n", $resolutionBody));
        if (mb_strlen($normalized, 'UTF-8') < 1 || mb_strlen($normalized, 'UTF-8') > 2000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $normalized)) {
            throw ValidationException::withMessages(['resolution_body' => ['Invalid resolution body.']]);
        }

        return $this->transition($actor, $requestId, null, $expectedVersion, 'resolve', $normalized);
    }

    private function transition(User $actor, int $requestId, ?int $assigneeUserId, int $expectedVersion, string $type, ?string $resolutionBody): BookingSupportRequest
    {
        $policy = app(BookingSupportRequestPolicy::class);
        if (! $policy->isEligibleHandler($actor)) {
            abort(403);
        }

        $assignee = null;
        if (in_array($type, ['assign', 'reassign'], true)) {
            $assignee = User::query()->find($assigneeUserId);
            if (! $assignee || ! $policy->isEligibleHandler($assignee)) {
                throw ValidationException::withMessages(['assigned_to_user_id' => ['Assignee ineligible.']]);
            }
        }

        return DB::transaction(function () use ($actor, $requestId, $assigneeUserId, $expectedVersion, $type, $resolutionBody) {
            /** @var BookingSupportRequest $case */
            $case = BookingSupportRequest::query()->lockForUpdate()->findOrFail($requestId);

            abort_unless($case->status === BookingSupportRequest::STATUS_OPEN, 409, 'This support request has already been resolved.');
            abort_unless((int) $case->version === $expectedVersion, 409, 'This support request was modified by another handler. Reload and try again.');

            if ($type === 'assign') {
                abort_unless($case->assigned_to_user_id === null, 409, 'This support request is already assigned.');
            }
            if ($type === 'reassign') {
                abort_unless($case->assigned_to_user_id !== null, 409, 'This support request is not assigned yet.');
                if ((int) $case->assigned_to_user_id === (int) $assigneeUserId) {
                    throw ValidationException::withMessages(['assigned_to_user_id' => ['Cannot reassign to the same assignee.']]);
                }
            }

            $before = [
                'status' => $case->status,
                'assigned_to_user_id' => $case->assigned_to_user_id,
                'version' => (int) $case->version,
            ];

            if ($type === 'assign') {
                $case->assigned_to_user_id = $assigneeUserId;
                $case->assigned_at = now();
            } elseif ($type === 'reassign') {
                $case->assigned_to_user_id = $assigneeUserId;
                $case->assigned_at = now();
            } elseif ($type === 'resolve') {
                $case->status = BookingSupportRequest::STATUS_RESOLVED;
                $case->resolution_body = $resolutionBody;
                $case->resolved_by_user_id = $actor->id;
                $case->resolved_at = now();
            }

            $case->version = $expectedVersion + 1;
            $case->save();

            $after = [
                'status' => $case->status,
                'assigned_to_user_id' => $case->assigned_to_user_id,
                'resolved_by_user_id' => $case->resolved_by_user_id,
                'version' => (int) $case->version,
            ];

            $action = match ($type) {
                'assign' => 'booking_support_request.assign',
                'reassign' => 'booking_support_request.reassign',
                'resolve' => 'booking_support_request.resolve',
                default => throw new \RuntimeException('Unknown transition type.'),
            };

            $metadata = [
                'reference' => $case->reference,
                'booking_id' => (int) $case->booking_id,
                'accepted_partner_id' => (int) $case->accepted_partner_id,
                'category' => $case->category,
            ];
            if (in_array($type, ['assign', 'reassign'], true)) {
                $metadata['previous_assignee_id'] = $before['assigned_to_user_id'];
                $metadata['new_assignee_id'] = $after['assigned_to_user_id'];
            }

            $audit = $this->governanceAuditService->log($actor, $action, $case, before: $before, after: $after, metadata: $metadata);
            if (! $audit->exists) {
                abort(503, 'The support request audit entry could not be recorded.');
            }
            if ($type === 'resolve') {
                $this->supportNotifications->notifyResolved($case);
            }

            return $case->fresh('followUpOf:id,reference');
        });
    }

    public function serializeForSupplier(BookingSupportRequest $case, Booking $booking): array
    {
        return [
            'reference' => $case->reference,
            'booking_reference' => $booking->reference,
            'category' => $case->category,
            'status' => $case->status,
            'request_body' => $case->request_body,
            'resolution_body' => $case->resolution_body,
            'follow_up_of_reference' => $case->followUpOf?->getAttribute('reference'),
            'created_at' => CarbonImmutable::parse($case->created_at)->utc()->toIso8601ZuluString(),
            'resolved_at' => $case->resolved_at !== null ? CarbonImmutable::parse($case->resolved_at)->utc()->toIso8601ZuluString() : null,
        ];
    }

    private function encodeCursor(string $createdAt, int $id, int $bookingId, int $partnerId): string
    {
        $payload = json_encode(['created_at' => $createdAt, 'id' => $id, 'booking_id' => $bookingId, 'accepted_partner_id' => $partnerId], JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $payload, (string) config('app.key'));

        return base64_encode($payload . '|' . $sig);
    }

    private function decodeCursor(string $cursor): array
    {
        $decoded = base64_decode($cursor, true);
        if ($decoded === false || ! str_contains($decoded, '|')) {
            throw ValidationException::withMessages(['cursor' => ['Invalid cursor.']]);
        }
        [$payload, $sig] = explode('|', $decoded, 2);
        $expected = hash_hmac('sha256', $payload, (string) config('app.key'));
        if (! hash_equals($expected, $sig)) {
            throw ValidationException::withMessages(['cursor' => ['Invalid cursor.']]);
        }
        $data = json_decode($payload, true);
        if (! is_array($data) || ! isset($data['created_at'], $data['id'], $data['booking_id'], $data['accepted_partner_id'])) {
            throw ValidationException::withMessages(['cursor' => ['Invalid cursor.']]);
        }

        return [$data['created_at'], (int) $data['id'], (int) $data['booking_id'], (int) $data['accepted_partner_id']];
    }
}
