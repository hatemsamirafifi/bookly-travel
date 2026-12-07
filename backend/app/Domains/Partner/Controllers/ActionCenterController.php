<?php

namespace App\Domains\Partner\Controllers;

use App\Domains\Booking\Services\BookingMessaging;
use App\Domains\Booking\Support\BookingMessageAccess;
use App\Domains\Partner\Services\ActionCenterService;
use App\Domains\Partner\Support\PartnerReadAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ActionCenterController
{
    public function __invoke(Request $request, ActionCenterService $service, BookingMessaging $messaging): JsonResponse
    {
        $locale = $request->getPreferredLanguage(['en', 'es', 'it']);

        $partner = $request->attributes->get('partner_context');
        $user = $request->user();
        $data = $service->read($partner, $locale);
        $isOwner = ! PartnerReadAccess::isRestricted($user);
        $data['messages'] = BookingMessageAccess::allows($user, BookingMessageAccess::READ)
            ? ['unread_count' => $messaging->unreadCount(BookingMessageAccess::SUPPLIER, $user->id, $partner->id)]
            : null;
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
