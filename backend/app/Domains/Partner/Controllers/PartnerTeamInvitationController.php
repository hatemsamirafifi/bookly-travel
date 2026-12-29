<?php

namespace App\Domains\Partner\Controllers;

use App\Domains\Partner\Models\PartnerMemberInvitation;
use App\Domains\Partner\Requests\AcceptAuthenticatedTeamInvitationRequest;
use App\Domains\Partner\Requests\StorePartnerTeamInvitationRequest;
use App\Domains\Partner\Services\PartnerTeamService;
use App\Domains\Partner\Support\PartnerTeamAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PartnerTeamInvitationController
{
    public function __construct(private readonly PartnerTeamService $service) {}

    public function index(Request $request): JsonResponse
    {
        $context = PartnerTeamAccess::authorizeTeamRoute($request);

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'cursor' => ['nullable', 'string', 'max:512'],
        ]);

        $result = $this->service->listInvitations(
            $context['partner'],
            $validated['cursor'] ?? null,
            (int) ($validated['limit'] ?? 20),
        );

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function store(StorePartnerTeamInvitationRequest $request): JsonResponse
    {
        $context = PartnerTeamAccess::authorizeTeamRoute($request);

        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128 || preg_match('/[\x00-\x1F\x7F]/', $idempotencyKey)) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['A valid Idempotency-Key header (1-128 printable characters) is required.'],
            ]);
        }

        $validated = $request->validated();
        $result = $this->service->createInvitation(
            $context['partner'],
            $request->user(),
            $idempotencyKey,
            (string) $validated['email'],
            (string) $validated['role'],
            (int) ($validated['expires_in_days'] ?? PartnerMemberInvitation::DEFAULT_EXPIRY_DAYS),
            $validated['locale'] ?? null,
        );

        $status = $result['created'] ? 201 : 200;
        $meta = ['delivery' => 'email (queued)'];
        if ($result['created'] && $result['accept_url'] !== null) {
            $meta = ['accept_url' => $result['accept_url']] + $meta;
        }

        return response()->json([
            'data' => $this->service->serializeInvitation($result['invitation']),
            'meta' => $meta,
        ], $status)->header('Cache-Control', 'private, no-store');
    }

    public function resend(Request $request, string $invitationId): JsonResponse
    {
        $context = PartnerTeamAccess::authorizeTeamRoute($request);

        $validated = $request->validate([
            'locale' => ['sometimes', 'filled', 'in:en,es,it'],
        ]);

        $invitation = $this->service->resendInvitation(
            $context['partner'],
            $request->user(),
            (int) $invitationId,
            $validated['locale'] ?? null,
        );

        return response()->json([
            'data' => $this->service->serializeInvitation($invitation),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, string $invitationId): JsonResponse
    {
        $context = PartnerTeamAccess::authorizeTeamRoute($request);

        $this->service->cancelInvitation(
            $context['partner'],
            $request->user(),
            (int) $invitationId,
        );

        return response()->json([
            'data' => ['cancelled' => true],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function acceptAuthenticated(AcceptAuthenticatedTeamInvitationRequest $request): JsonResponse
    {
        $result = $this->service->acceptAuthenticatedInvitation(
            $request->user(),
            (string) $request->validated('token'),
        );

        return response()->json([
            'data' => [
                'user' => [
                    'id' => (int) $result['user']->getKey(),
                    'name' => (string) $result['user']->name,
                    'email' => (string) $result['user']->email,
                    'role' => (string) $result['user']->role,
                ],
                'membership' => $this->service->serializeMember($result['membership']),
                'token' => $result['token'],
            ],
        ], 201)->header('Cache-Control', 'private, no-store');
    }
}
