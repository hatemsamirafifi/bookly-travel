<?php

namespace App\Domains\Partner\Controllers\Public;

use App\Domains\Partner\Requests\AcceptPublicTeamInvitationRequest;
use App\Domains\Partner\Services\PartnerTeamService;
use Illuminate\Http\JsonResponse;

class PublicTeamInvitationController
{
    public function __construct(private readonly PartnerTeamService $service) {}

    public function show(string $token): JsonResponse
    {
        $preview = $this->service->previewPublicInvitation($token);
        if ($preview === null) {
            return response()->json(['message' => 'Not found.'], 404)
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->json(['data' => $preview])
            ->header('Cache-Control', 'private, no-store');
    }

    public function accept(AcceptPublicTeamInvitationRequest $request, string $token): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->service->acceptPublicInvitation(
            $token,
            (string) $validated['name'],
            (string) $validated['password'],
            (string) ($validated['locale'] ?? 'en'),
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
