<?php

namespace App\Domains\Partner\Support;

use App\Domains\Partner\Models\Partner;
use App\Models\User;

/**
 * Live authorization for supplier review-response surfaces (B5).
 *
 * Never trusts the in-memory partner relation or user status: every call
 * re-reads the user and tenant rows so revoked accounts, deactivated partners
 * and restricted read-only tokens lose responder access immediately.
 */
final class ReviewResponderAccess
{
    public static function allows(?User $user, ?Partner $partner): bool
    {
        if (! $user || ! $partner) {
            return false;
        }

        if (PartnerTeamAccess::isMembershipBoundToken($user)) {
            $context = PartnerTeamAccess::resolveStaffContext($user);

            return $context !== null
                && (int) $context['partner']->getKey() === (int) $partner->getKey()
                && PartnerTeamAccess::allows($user, PartnerTeamAccess::REVIEWS_WRITE);
        }

        if (! $user->tokenCan('partner') || PartnerReadAccess::isRestricted($user)) {
            return false;
        }

        // Single fresh read of the tenant + owning user so inactive users,
        // revoked ownership and deactivated/unapproved partners fail closed.
        return Partner::query()
            ->join('users', 'users.id', '=', 'partners.user_id')
            ->where('partners.id', $partner->getKey())
            ->where('partners.user_id', $user->getKey())
            ->where('partners.is_active', true)
            ->whereIn('partners.onboarding_status', ['approved', 'complete'])
            ->where(fn ($query) => $query
                ->whereNull('users.status')
                ->orWhere('users.status', 'active'))
            ->exists();
    }

    public static function allowsRead(?User $user, ?Partner $partner): bool
    {
        if (! $user || ! $partner) {
            return false;
        }

        if (PartnerTeamAccess::isMembershipBoundToken($user)) {
            $context = PartnerTeamAccess::resolveStaffContext($user);

            return $context !== null
                && (int) $context['partner']->getKey() === (int) $partner->getKey()
                && PartnerTeamAccess::allows($user, PartnerTeamAccess::REVIEWS_READ);
        }

        return self::allows($user, $partner);
    }
}
