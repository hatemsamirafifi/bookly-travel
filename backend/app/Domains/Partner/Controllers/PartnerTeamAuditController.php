<?php

namespace App\Domains\Partner\Controllers;

use App\Domains\Partner\Services\PartnerTeamService;
use App\Domains\Partner\Support\PartnerTeamAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PartnerTeamAuditController
{
    public function __construct(private readonly PartnerTeamService $service) {}

    public function index(Request $request): JsonResponse
    {
        $context = PartnerTeamAccess::authorizeTeamRoute($request);

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'cursor' => ['nullable', 'string', 'max:512'],
        ]);

        $result = $this->service->listAuditLogs(
            $context['partner'],
            $validated['cursor'] ?? null,
            (int) ($validated['limit'] ?? 20),
        );

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
