<?php

namespace App\Domains\Partner\Controllers;

use App\Domains\Partner\Exceptions\TeamApiException;
use App\Domains\Partner\Requests\SuspendPartnerTeamMemberRequest;
use App\Domains\Partner\Requests\UpdatePartnerTeamMemberRoleRequest;
use App\Domains\Partner\Services\PartnerTeamService;
use App\Domains\Partner\Support\PartnerTeamAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PartnerTeamMemberController
{
    public function __construct(private readonly PartnerTeamService $service) {}

    public function index(Request $request): JsonResponse
    {
        $context = PartnerTeamAccess::authorizeTeamRoute($request);

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'cursor' => ['nullable', 'string', 'max:512'],
        ]);

        $result = $this->service->listMembers(
            $context['partner'],
            $validated['cursor'] ?? null,
            (int) ($validated['limit'] ?? 20),
        );

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function updateRole(UpdatePartnerTeamMemberRoleRequest $request, string $membershipId): JsonResponse
    {
        $context = PartnerTeamAccess::authorizeTeamRoute($request);

        $updated = $this->service->updateMemberRole(
            $context['partner'],
            $request->user(),
            (int) $membershipId,
            (string) $request->validated('role'),
        );

        return response()->json([
            'data' => $this->service->serializeMember($updated),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function suspend(SuspendPartnerTeamMemberRequest $request, string $membershipId): JsonResponse
    {
        $context = PartnerTeamAccess::authorizeTeamRoute($request);

        $updated = $this->service->suspendMember(
            $context['partner'],
            $request->user(),
            (int) $membershipId,
            (string) $request->validated('reason'),
        );

        return response()->json([
            'data' => $this->service->serializeMember($updated),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function reactivate(Request $request, string $membershipId): JsonResponse
    {
        $context = PartnerTeamAccess::authorizeTeamRoute($request);

        $updated = $this->service->reactivateMember(
            $context['partner'],
            $request->user(),
            (int) $membershipId,
        );

        return response()->json([
            'data' => $this->service->serializeMember($updated),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, string $membershipId): JsonResponse
    {
        $targetId = (int) $membershipId;
        $user = $request->user();

        if ($user !== null && PartnerTeamAccess::isMembershipBoundToken($user)) {
            $staffContext = PartnerTeamAccess::resolveStaffContext($user);
            if ($staffContext !== null
                && ! $staffContext['is_owner']
                && (int) $staffContext['membership']->getKey() !== $targetId) {
                throw new TeamApiException(
                    403,
                    'TEAM_OWNER_ONLY',
                    'Team management requires an unrestricted partner owner credential.',
                );
            }
        }

        $context = PartnerTeamAccess::authorizeTeamRoute(
            $request,
            allowSelfStaff: true,
            targetMembershipId: $targetId,
        );

        $result = $this->service->removeMember(
            $context['partner'],
            $request->user(),
            $targetId,
            isSelf: ! $context['is_owner'],
        );

        return response()->json([
            'data' => $result,
        ])->header('Cache-Control', 'private, no-store');
    }
}
