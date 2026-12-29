<?php

namespace App\Domains\Partner\Support;

use App\Domains\Booking\Support\BookingMessageAccess;
use App\Domains\Partner\Exceptions\TeamApiException;
use App\Models\User;
use Illuminate\Http\Request;

final class PartnerReadAccess
{
    public const READ_ONLY = 'partner:read-only';

    public const DASHBOARD = 'partner:dashboard:read';

    public const LIST = 'partner:bookings:list';

    public const DETAIL = 'partner:bookings:read';

    public const CONTACT = 'partner:bookings:contact';

    public const AUDIT = 'partner:bookings:audit';

    public static function isRestricted(User $user): bool
    {
        return ! $user->tokenCan('*') && (
            $user->tokenCan(self::READ_ONLY)
            || $user->tokenCan(self::DASHBOARD)
            || $user->tokenCan(self::LIST)
            || $user->tokenCan(self::DETAIL)
            || $user->tokenCan(self::CONTACT)
            || $user->tokenCan(self::AUDIT)
            || BookingMessageAccess::hasScopedAbility($user)
            || PartnerFinanceSupportAccess::hasScopedAbility($user)
            || PartnerTeamAccess::hasScopedAbility($user)
        );
    }

    public static function allows(Request $request, string $ability): bool
    {
        $user = $request->user();

        return ! self::isRestricted($user)
            || ($user->tokenCan(self::READ_ONLY) && $user->tokenCan($ability))
            || (PartnerTeamAccess::isMembershipBoundToken($user)
                && PartnerTeamAccess::allows($user, $ability));
    }

    public static function authorizeRoute(Request $request, User $user): void
    {
        $messageAbility = BookingMessageAccess::supplierRouteAbility($request->route()?->getName());
        if ($messageAbility !== null) {
            abort_unless(BookingMessageAccess::allows($user, $messageAbility), 403);

            return;
        }

        $b6Ability = PartnerFinanceSupportAccess::supplierRouteAbility($request->route()?->getName());
        if ($b6Ability !== null) {
            abort_unless(PartnerFinanceSupportAccess::allows($user, $b6Ability), 403);

            return;
        }

        if (! self::isRestricted($user)) {
            return;
        }

        $routeName = (string) ($request->route()?->getName() ?? '');
        if (str_starts_with($routeName, 'partner.team.')) {
            if ($routeName === 'partner.team.members.destroy' && PartnerTeamAccess::isMembershipBoundToken($user)) {
                return;
            }

            throw new TeamApiException(
                403,
                'TEAM_OWNER_ONLY',
                'Team management requires an unrestricted partner owner credential.',
            );
        }

        if (PartnerTeamAccess::isMembershipBoundToken($user)) {
            $teamAbility = PartnerTeamAccess::requiredRouteAbility($request);
            abort_unless($teamAbility !== null && PartnerTeamAccess::allows($user, $teamAbility), 403);

            return;
        }

        $ability = match ($request->route()?->getName()) {
            'partner.action-center' => self::DASHBOARD,
            'partner.bookings.index' => self::LIST,
            'partner.bookings.show' => self::DETAIL,
            default => null,
        };

        abort_unless(
            $ability !== null
                && in_array($request->method(), ['GET', 'HEAD'], true)
                && self::allows($request, $ability),
            403,
        );
    }
}
