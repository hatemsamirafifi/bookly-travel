<?php

namespace App\Domains\Partner\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerMembership;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Foundational E1 authorization for partner team roles (Spec 031).
 *
 * Every check that needs the live DB re-reads the token row, user, partner,
 * and membership so revoked tokens, suspended memberships, role changes, and
 * deactivated partners fail closed immediately even against stale in-memory
 * models. Owner-only surfaces (team management, Stripe Connect, legacy
 * financial summary) are never granted to delegated memberships because no
 * delegated ability set contains them.
 */
final class PartnerTeamAccess
{
    public const TOURS_READ = 'partner:tours:read';

    public const TOURS_WRITE = 'partner:tours:write';

    public const BOOKINGS_WRITE = 'partner:bookings:write';

    public const REVIEWS_READ = 'partner:reviews:read';

    public const REVIEWS_WRITE = 'partner:reviews:write';

    public const ABILITIES = [
        self::TOURS_READ,
        self::TOURS_WRITE,
        self::BOOKINGS_WRITE,
        self::REVIEWS_READ,
        self::REVIEWS_WRITE,
    ];

    public static function hasScopedAbility(User $user): bool
    {
        foreach (self::ABILITIES as $ability) {
            if ($user->tokenCan($ability)) {
                return true;
            }
        }

        return false;
    }

    public static function isMembershipBoundToken(User $user): bool
    {
        /** @var mixed $token */
        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return false;
        }

        $membershipId = $token->getAttribute('partner_membership_id');

        return is_int($membershipId)
            ? $membershipId > 0
            : (is_string($membershipId) && ctype_digit($membershipId) && (int) $membershipId > 0);
    }

    /**
     * Map a partner HTTP route to the staff ability required to traverse it.
     *
     * Read routes map to read abilities; write routes map to write abilities.
     * Owner-only surfaces (stripe/*, financial-summary, PUT profile, settings*,
     * onboarding*, notifications*, analytics*, team/*) return null and are denied
     * to all delegated memberships.
     */
    public static function requiredRouteAbility(Request $request): ?string
    {
        $routeName = $request->route()?->getName();
        $isRead = in_array($request->method(), ['GET', 'HEAD'], true);
        $path = trim($request->path(), '/');

        if ($isRead) {
            if ($routeName === 'partner.action-center') {
                return PartnerReadAccess::DASHBOARD;
            }

            if ($routeName === 'partner.bookings.index') {
                return PartnerReadAccess::LIST;
            }

            if ($routeName === 'partner.bookings.show') {
                return PartnerReadAccess::DETAIL;
            }

            if ($request->is('api/partner/tours*', 'partner/tours*')) {
                return self::TOURS_READ;
            }

            if ($request->is('api/partner/reviews', 'partner/reviews')) {
                return self::REVIEWS_READ;
            }

            if ($path === 'api/partner/profile' || $path === 'partner/profile') {
                return 'partner';
            }

            if ($request->is('api/partner/hugerte/media', 'partner/hugerte/media')) {
                return self::TOURS_WRITE;
            }

            return null;
        }

        if ($request->is('api/partner/bookings/*/status', 'partner/bookings/*/status')
            && $request->isMethod('PATCH')) {
            return self::BOOKINGS_WRITE;
        }

        if ($request->is('api/partner/bookings/*/cancellation-request', 'partner/bookings/*/cancellation-request')
            && $request->isMethod('POST')) {
            return self::BOOKINGS_WRITE;
        }

        if ($request->is('api/partner/tours*', 'partner/tours*')) {
            return self::TOURS_WRITE;
        }

        if ($request->is('api/partner/uploads/signed-url', 'partner/uploads/signed-url')
            && $request->isMethod('POST')) {
            return self::TOURS_WRITE;
        }

        if ($request->is('api/partner/reviews/*/responses', 'partner/reviews/*/responses')
            && in_array($request->method(), ['POST', 'PUT'], true)) {
            return self::REVIEWS_WRITE;
        }

        return null;
    }

    /**
     * Frozen minted ability sets for the five delegated roles (spec.md §5.10).
     *
     * @return list<string>
     */
    public static function abilitiesForRole(string $role): array
    {
        return match ($role) {
            PartnerMembership::ROLE_CATALOG => [
                'partner',
                PartnerReadAccess::DASHBOARD,
                self::TOURS_READ,
                self::TOURS_WRITE,
            ],
            PartnerMembership::ROLE_BOOKING => [
                'partner',
                PartnerReadAccess::DASHBOARD,
                PartnerReadAccess::LIST,
                PartnerReadAccess::DETAIL,
                PartnerReadAccess::AUDIT,
                self::BOOKINGS_WRITE,
                'booking-messages:read',
                'booking-messages:send',
                'booking-messages:mark-read',
                'booking-messages:report',
                PartnerFinanceSupportAccess::SUPPORT_READ,
                PartnerFinanceSupportAccess::SUPPORT_CREATE,
            ],
            PartnerMembership::ROLE_FINANCE => [
                'partner',
                PartnerFinanceSupportAccess::FINANCE_READ,
            ],
            PartnerMembership::ROLE_MARKETING => [
                'partner',
                PartnerReadAccess::DASHBOARD,
                self::REVIEWS_READ,
                self::REVIEWS_WRITE,
                self::TOURS_READ,
            ],
            PartnerMembership::ROLE_READ_ONLY => [
                'partner',
                PartnerReadAccess::DASHBOARD,
                self::TOURS_READ,
                PartnerReadAccess::LIST,
                PartnerReadAccess::DETAIL,
                self::REVIEWS_READ,
                PartnerReadAccess::AUDIT,
            ],
            default => throw new InvalidArgumentException("Partner role [{$role}] does not have a delegated ability set."),
        };
    }

    /**
     * Resolve the active membership governing the current credential.
     */
    public static function resolveActiveMembership(?User $user): ?PartnerMembership
    {
        if ($user === null) {
            return null;
        }

        /** @var mixed $token */
        $token = $user->currentAccessToken();
        $freshToken = null;
        if ($token instanceof PersonalAccessToken) {
            $freshToken = PersonalAccessToken::query()->whereKey($token->getKey())->first();
            if (! $freshToken instanceof PersonalAccessToken) {
                return null;
            }
        }

        $freshUser = User::query()->whereKey($user->getKey())->first();
        if (! $freshUser instanceof User
            || $freshUser->role !== 'partner'
            || ($freshUser->status ?? 'active') !== 'active') {
            return null;
        }

        $boundMembershipId = null;
        if ($freshToken instanceof PersonalAccessToken) {
            $raw = $freshToken->getAttribute('partner_membership_id');
            if ($raw !== null && $raw !== '') {
                $boundMembershipId = (int) $raw;
            }
        }

        if ($boundMembershipId !== null) {
            $membership = PartnerMembership::query()->whereKey($boundMembershipId)->first();
            if (! $membership instanceof PartnerMembership
                || ! $membership->isActive()
                || (int) $membership->user_id !== (int) $freshUser->getKey()) {
                return null;
            }

            $partner = Partner::query()->whereKey($membership->partner_id)->first();
            if (! self::isEligiblePartner($partner)) {
                return null;
            }

            if ($membership->isOwner()
                && (int) $partner->user_id !== (int) $freshUser->getKey()) {
                return null;
            }

            return $membership;
        }

        // Legacy/unbound owner credential: only an eligible partner owner with
        // a matching active owner membership resolves; never a delegated row.
        $partner = Partner::query()->where('user_id', $freshUser->getKey())->first();
        if (! self::isEligiblePartner($partner)) {
            return null;
        }

        $membership = PartnerMembership::query()
            ->where('partner_id', $partner->getKey())
            ->where('user_id', $freshUser->getKey())
            ->where('role', PartnerMembership::ROLE_OWNER)
            ->where('status', PartnerMembership::STATUS_ACTIVE)
            ->first();

        return $membership instanceof PartnerMembership ? $membership : null;
    }

    public static function allows(?User $user, string $ability): bool
    {
        if ($user === null) {
            return false;
        }

        $membership = self::resolveActiveMembership($user);
        if ($membership === null) {
            return false;
        }

        if ($membership->role === PartnerMembership::ROLE_OWNER) {
            // A restricted owner token keeps only its own minted abilities;
            // owner membership never elevates it to an unrestricted credential.
            return $user->tokenCan($ability);
        }

        if (! in_array($ability, self::abilitiesForRole($membership->role), true)) {
            return false;
        }

        if (! $user->tokenCan($ability)) {
            return false;
        }

        if ($ability === PartnerFinanceSupportAccess::SUPPORT_CREATE
            && $user->tokenCan(PartnerReadAccess::READ_ONLY)) {
            return false;
        }

        return true;
    }

    /**
     * Mint a non-wildcard Sanctum token bound to an active delegated membership.
     */
    public static function mintStaffToken(
        User $user,
        PartnerMembership $membership,
        string $name = 'partner-staff-token',
    ): NewAccessToken {
        if ($membership->role === PartnerMembership::ROLE_OWNER
            || $membership->status !== PartnerMembership::STATUS_ACTIVE
            || (int) $membership->user_id !== (int) $user->getKey()
            || $user->role !== 'partner'
            || ($user->status ?? 'active') !== 'active') {
            throw new InvalidArgumentException('Only an active delegated partner membership held by an active partner-role user can mint a staff token.');
        }

        $freshUser = User::query()->whereKey($user->getKey())->first();
        $freshMembership = PartnerMembership::query()->whereKey($membership->getKey())->first();
        if (! $freshUser instanceof User
            || $freshUser->role !== 'partner'
            || ($freshUser->status ?? 'active') !== 'active'
            || ! $freshMembership instanceof PartnerMembership
            || $freshMembership->role === PartnerMembership::ROLE_OWNER
            || ! $freshMembership->isActive()
            || (int) $freshMembership->user_id !== (int) $freshUser->getKey()) {
            throw new InvalidArgumentException('Only an active delegated partner membership held by an active partner-role user can mint a staff token.');
        }

        $abilities = self::abilitiesForRole($freshMembership->role);
        if ($abilities === [] || in_array('*', $abilities, true)) {
            throw new InvalidArgumentException('Delegated partner tokens must use a non-wildcard role ability set.');
        }

        return DB::transaction(function () use ($freshUser, $freshMembership, $name, $abilities): NewAccessToken {
            $newToken = $freshUser->createToken($name, $abilities);
            $newToken->accessToken->forceFill([
                'partner_membership_id' => (int) $freshMembership->getKey(),
            ])->save();

            return $newToken;
        });
    }

    public static function assertMutableMembership(PartnerMembership $membership): void
    {
        if ($membership->isOwner()) {
            throw new ConflictHttpException('The primary partner owner membership cannot be modified or removed.');
        }
    }

    public static function isEligibleInviteCandidate(User $user): bool
    {
        $freshUser = User::query()->whereKey($user->getKey())->first();
        if (! $freshUser instanceof User
            || $freshUser->role !== 'partner'
            || ($freshUser->status ?? 'active') !== 'active') {
            return false;
        }

        if (Partner::query()->where('user_id', $freshUser->getKey())->exists()) {
            return false;
        }

        if (PartnerMembership::query()->where('user_id', $freshUser->getKey())->exists()) {
            return false;
        }

        return true;
    }

    public static function assertEligibleInviteCandidate(User $user): void
    {
        if (! self::isEligibleInviteCandidate($user)) {
            throw new ConflictHttpException('The invited user is not eligible for a partner team membership.');
        }
    }

    /**
     * @return array{partner: Partner, membership: PartnerMembership, is_owner: bool}|null
     */
    public static function resolveStaffContext(?User $user): ?array
    {
        $membership = self::resolveActiveMembership($user);
        if ($membership === null) {
            return null;
        }

        $partner = Partner::query()->whereKey($membership->partner_id)->first();
        if (! $partner instanceof Partner || ! self::isEligiblePartner($partner)) {
            return null;
        }

        return [
            'partner' => $partner,
            'membership' => $membership,
            'is_owner' => $membership->isOwner(),
        ];
    }

    /**
     * @return array{partner: Partner, membership: PartnerMembership, is_owner: bool}
     */
    public static function authorizeTeamRoute(
        Request $request,
        bool $allowSelfStaff = false,
        ?int $targetMembershipId = null,
    ): array {
        $user = $request->user();
        abort_if($user === null, 401, 'Unauthenticated.');

        $freshUser = User::query()->whereKey($user->getKey())->first();
        $isPartnerPrincipal = $freshUser instanceof User
            && $freshUser->role === 'partner'
            && (
                Partner::query()->where('user_id', $freshUser->getKey())->exists()
                || PartnerMembership::query()->where('user_id', $freshUser->getKey())->exists()
            );

        abort_unless($user->tokenCan('partner') && $isPartnerPrincipal, 404);

        $context = self::resolveStaffContext($user);
        abort_if($context === null, 403, 'You are not authorized for this resource.');

        $middlewarePartnerId = $request->attributes->get('partner_id');
        if ($middlewarePartnerId !== null && (int) $middlewarePartnerId !== (int) $context['partner']->getKey()) {
            abort(403, 'You are not authorized for this resource.');
        }

        if ($context['is_owner']) {
            if (PartnerReadAccess::isRestricted($user) || ! $user->tokenCan('*')) {
                abort(403, 'Team management requires an unrestricted partner owner credential.');
            }

            return $context;
        }

        if (! $allowSelfStaff
            || $targetMembershipId === null
            || (int) $context['membership']->getKey() !== $targetMembershipId) {
            abort(403, 'You are not authorized for this resource.');
        }

        return $context;
    }

    public static function canAccessBookingForPartner(?User $user, Booking $booking, string $ability): bool
    {
        if (! self::allows($user, $ability)) {
            return false;
        }

        $context = self::resolveStaffContext($user);
        if ($context === null) {
            return false;
        }

        return PartnerFinanceSupportAccess::authorizedBookings($context['partner'])
            ->whereKey($booking->getKey())
            ->exists();
    }

    private static function isEligiblePartner(?Partner $partner): bool
    {
        return $partner instanceof Partner
            && $partner->role === 'partner'
            && $partner->is_active === true
            && in_array($partner->onboarding_status, ['approved', 'complete'], true);
    }
}
