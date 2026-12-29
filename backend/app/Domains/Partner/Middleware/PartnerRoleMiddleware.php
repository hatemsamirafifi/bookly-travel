<?php

namespace App\Domains\Partner\Middleware;

use App\Domains\Booking\Support\BookingMessageAccess;
use App\Domains\Partner\Models\PartnerMembership;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Domains\Partner\Support\PartnerTeamAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PartnerRoleMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->tokenCan('partner')) {
            abort(404);
        }

        // Delegated membership-bound tokens resolve partner context through the
        // staff membership (no shadow `partners` row required). Legacy owner
        // credentials keep the byte-identical owner path below.
        if (PartnerTeamAccess::isMembershipBoundToken($user)) {
            $context = PartnerTeamAccess::resolveStaffContext($user);

            if ($context === null) {
                if (PartnerMembership::query()->where('user_id', $user->getKey())->exists()) {
                    return response()->json([
                        'message' => 'Your team membership is inactive or not authorized.',
                        'error_code' => 'TEAM_MEMBERSHIP_INACTIVE',
                    ], 403)->header('Cache-Control', 'private, no-store');
                }

                abort(404);
            }

            $partner = $context['partner'];
            $request->attributes->set('partner_membership', $context['membership']);
        } else {
            // Legacy/owner path — byte-identical.
            $partner = $user->partner()->first();

            if (! $partner) {
                if (PartnerMembership::query()->where('user_id', $user->getKey())->exists()) {
                    return response()->json([
                        'message' => 'Your team membership is inactive or not authorized.',
                        'error_code' => 'TEAM_MEMBERSHIP_INACTIVE',
                    ], 403)->header('Cache-Control', 'private, no-store');
                }

                abort(404);
            }
        }

        PartnerReadAccess::authorizeRoute($request, $user);
        $request->attributes->set('partner_context', $partner);

        // Inject partner_id into request attributes for convenience
        $request->attributes->set('partner_id', $partner->id);

        $status = $partner->onboarding_status;
        if ($status === 'incomplete') {
            $status = 'pending';
        }

        // Legacy 'complete' status is normalized to 'approved' (older rows used
        // 'complete' before the enum was finalized; kept for backward compat).
        if (($status === 'approved' || $status === 'complete') && $partner->is_active) {
            return $next($request);
        }

        // Gating for non-approved or inactive partners: only allow profile, settings, onboarding, notifications, stripe, and read-only tours
        $isAllowedEndpoint = $request->is(
            'api/partner/profile*',
            'api/partner/settings*',
            'api/partner/stripe*',
            'api/partner/onboarding*',
            'api/partner/onboarding-status*',
            'api/partner/notifications*',
            'api/partner/hugerte*',
            'partner/profile*',
            'partner/settings*',
            'partner/stripe*',
            'partner/onboarding*',
            'partner/onboarding-status*',
            'partner/notifications*',
            'partner/hugerte*'
        ) || (($request->is('api/partner/tours*') || $request->is('partner/tours*')) && $request->isMethod('GET'));

        if ($isAllowedEndpoint) {
            return $next($request);
        }

        $response = response()->json([
            'message' => match ($status) {
                'pending' => 'Your account is pending approval. Tour creation is only available for approved partners.',
                'rejected' => 'Your application was rejected. Please review feedback and resubmit.',
                'suspended' => 'Your account is suspended. Access to partner operations is restricted.',
                default => 'Your account is not approved for this action.',
            },
            'error_code' => 'ONBOARDING_STATUS_BLOCKED',
            'onboarding_status' => $status,
        ], 403);

        if (BookingMessageAccess::supplierRouteAbility($request->route()?->getName()) !== null
            || PartnerFinanceSupportAccess::supplierRouteAbility($request->route()?->getName()) !== null
            || $request->is('api/partner/team', 'api/partner/team/*', 'partner/team', 'partner/team/*')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
