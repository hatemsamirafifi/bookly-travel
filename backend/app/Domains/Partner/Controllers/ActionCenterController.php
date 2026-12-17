<?php

namespace App\Domains\Partner\Controllers;

use App\Domains\Partner\Services\ActionCenterService;
use App\Domains\Partner\Support\PartnerReadAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ActionCenterController
{
    public function __invoke(Request $request, ActionCenterService $service): JsonResponse
    {
        $locale = $request->getPreferredLanguage(['en', 'es', 'it']);

        $data = $service->read($request->attributes->get('partner_context'), $locale);
        $isOwner = ! PartnerReadAccess::isRestricted($request->user());
        if (! $isOwner) {
            $data['account']['stripe'] = null;
        }
        $data['navigation'] = [
            'bookings' => PartnerReadAccess::allows($request, PartnerReadAccess::LIST),
            'details' => PartnerReadAccess::allows($request, PartnerReadAccess::DETAIL),
            'products' => $isOwner,
        ];

        return response()->json(['data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }
}
