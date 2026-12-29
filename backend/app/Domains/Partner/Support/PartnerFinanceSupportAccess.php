<?php

namespace App\Domains\Partner\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Foundational B6 authorization for supplier finance and booking-support surfaces.
 *
 * Every entry point re-validates the current credential and account from the
 * database so revoked tokens, deactivated partners and restricted read-only
 * tokens fail closed immediately, even against an in-memory `User`.
 */
final class PartnerFinanceSupportAccess
{
    public const FINANCE_READ = 'partner:finance:read';

    public const SUPPORT_READ = 'partner:booking-support:read';

    public const SUPPORT_CREATE = 'partner:booking-support:create';

    public const ABILITIES = [
        self::FINANCE_READ,
        self::SUPPORT_READ,
        self::SUPPORT_CREATE,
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

    public static function supplierRouteAbility(?string $routeName): ?string
    {
        return match ($routeName) {
            'partner.finance.summary',
            'partner.bookings.finance',
            'partner.finance.connect-readiness',
            'partner.finance.bookings.index',
            'partner.finance.earnings.index',
            'partner.finance.commission-terms.show',
            'partner.finance.settlements.transfers',
            'partner.finance.settlements.payouts',
            'partner.finance.settlements.disputes',
            'partner.finance.statements.index',
            'partner.finance.statements.show',
            'partner.finance.statements.download' => self::FINANCE_READ,
            'partner.bookings.support-requests.index',
            'partner.bookings.support-requests.show' => self::SUPPORT_READ,
            'partner.bookings.support-requests.store' => self::SUPPORT_CREATE,
            default => null,
        };
    }

    public static function eligibleOwnerPartner(?User $user): ?Partner
    {
        if ($user === null) {
            return null;
        }

        // Revoked Sanctum credentials fail closed immediately, even when the
        // in-memory User still holds the token attributes. Widen the type
        // because Sanctum's PHPDoc omits TransientToken/null at runtime.
        /** @var mixed $token */
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken
            && ! PersonalAccessToken::query()->whereKey($token->getKey())->exists()) {
            return null;
        }

        // Re-read the fresh users row so suspended/inactive users fail closed.
        $freshUser = User::query()->whereKey($user->getKey())->first();
        if (! $freshUser instanceof User
            || $freshUser->role !== 'partner'
            || ($freshUser->status ?? 'active') !== 'active') {
            return null;
        }

        // Re-read the fresh partners row so staff/manager/delegated roles,
        // inactive partners and unapproved onboarding fail closed.
        $partner = Partner::query()->where('user_id', $freshUser->id)->first();
        if (! $partner instanceof Partner
            || $partner->role !== 'partner'
            || $partner->is_active !== true
            || ! in_array($partner->onboarding_status, ['approved', 'complete'], true)) {
            return null;
        }

        return $partner;
    }

    public static function allows(?User $user, string $ability): bool
    {
        return self::authorizedPartner($user, $ability) !== null;
    }

    /**
     * Authorize a supplier HTTP request for a B6 route ability.
     *
     * Preserves 401 for unauthenticated requests, 404 for non-partner
     * principals (existence concealment), and 403 for ineligible, revoked,
     * suspended, staff/manager, or insufficiently scoped partner tokens.
     */
    public static function authorizeRequest(Request $request, string $ability): Partner
    {
        $user = $request->user();
        abort_if($user === null, 401, 'Unauthenticated.');

        abort_unless($user->tokenCan('partner') && (Partner::query()->where('user_id', $user->getKey())->exists() || PartnerMembership::query()->where('user_id', $user->getKey())->exists()), 404);

        $partner = self::authorizedPartner($user, $ability);
        abort_if($partner === null, 403, 'You are not authorized for this resource.');

        $middlewarePartnerId = $request->attributes->get('partner_id');
        if ($middlewarePartnerId !== null && (int) $middlewarePartnerId !== (int) $partner->getKey()) {
            abort(403, 'You are not authorized for this resource.');
        }

        return $partner;
    }

    public static function findAuthorizedBooking(Partner $partner, string $reference): ?Booking
    {
        return self::authorizedBookings($partner)
            ->where('bookings.reference', $reference)
            ->first();
    }

    private static function authorizedPartner(?User $user, string $ability): ?Partner
    {
        if (! in_array($ability, self::ABILITIES, true)) {
            return null;
        }

        $partner = self::eligibleOwnerPartner($user);
        if ($partner !== null) {
            if (! $user->tokenCan('partner') || ! $user->tokenCan($ability)) {
                return null;
            }

            if ($ability === self::SUPPORT_CREATE
                && ! ($user->tokenCan('*') || ! $user->tokenCan(PartnerReadAccess::READ_ONLY))) {
                return null;
            }

            return $partner;
        }

        // Delegated staff path: membership-bound staff users resolve their
        // partner context through the active membership (no owners row required).
        if ($user !== null
            && PartnerTeamAccess::isMembershipBoundToken($user)
            && PartnerTeamAccess::allows($user, $ability)) {
            $context = PartnerTeamAccess::resolveStaffContext($user);

            return $context['partner'] ?? null;
        }

        return null;
    }

    /**
     * Historical accepted-supplier ownership, with legacy corroboration where
     * `accepted_partner_id` is null.
     *
     * Bare `tours.partner_id` alone is insufficient. Any conflicting partner ID
     * across any corroboration source excludes the booking for every partner.
     *
     * @return Builder<Booking>
     */
    public static function authorizedBookings(Partner $partner): Builder
    {
        $partnerKey = $partner->getKey();
        $partnerId = (string) $partnerKey;

        return Booking::query()
            ->where(function (Builder $query) use ($partnerKey, $partnerId): void {
                $query->where('bookings.accepted_partner_id', $partnerKey)
                    ->orWhere(function (Builder $legacy) use ($partnerKey, $partnerId): void {
                        $legacy->whereNull('bookings.accepted_partner_id')
                            ->where(function (Builder $corroborates) use ($partnerKey, $partnerId): void {
                                $corroborates
                                    ->whereExists(function (QueryBuilder $sub) use ($partnerKey): void {
                                        $sub->selectRaw('1')
                                            ->from('payment_intent_requests')
                                            ->whereColumn('payment_intent_requests.booking_id', 'bookings.id')
                                            ->whereNotNull('payment_intent_requests.partner_id')
                                            ->where('payment_intent_requests.partner_id', $partnerKey);
                                    })
                                    ->orWhereExists(function (QueryBuilder $sub) use ($partnerKey): void {
                                        $sub->selectRaw('1')
                                            ->from('booking_notification_intents')
                                            ->whereColumn('booking_notification_intents.booking_id', 'bookings.id')
                                            ->where('booking_notification_intents.purpose', BookingNotificationIntent::CONFIRMATION)
                                            ->where('booking_notification_intents.recipient_kind', BookingNotificationIntent::SUPPLIER)
                                            ->whereNotNull('booking_notification_intents.partner_id')
                                            ->where('booking_notification_intents.partner_id', $partnerKey);
                                    })
                                    ->orWhereExists(function (QueryBuilder $sub) use ($partnerId): void {
                                        $sub->selectRaw('1')
                                            ->from('payments')
                                            ->whereColumn('payments.booking_id', 'bookings.id')
                                            ->whereNotNull('payments.metadata')
                                            ->whereRaw("jsonb_typeof(payments.metadata) = 'object'")
                                            ->whereRaw("jsonb_exists(payments.metadata, 'partner_id')")
                                            ->whereRaw("jsonb_typeof(payments.metadata->'partner_id') IN ('number', 'string')")
                                            ->whereRaw("NULLIF(btrim(payments.metadata->>'partner_id'), '') IS NOT NULL")
                                            ->whereRaw("btrim(payments.metadata->>'partner_id') = ?", [$partnerId]);
                                    });
                            })
                            ->whereNotExists(function (QueryBuilder $sub) use ($partnerKey): void {
                                $sub->selectRaw('1')
                                    ->from('payment_intent_requests')
                                    ->whereColumn('payment_intent_requests.booking_id', 'bookings.id')
                                    ->whereNotNull('payment_intent_requests.partner_id')
                                    ->where('payment_intent_requests.partner_id', '!=', $partnerKey);
                            })
                            ->whereNotExists(function (QueryBuilder $sub) use ($partnerKey): void {
                                $sub->selectRaw('1')
                                    ->from('booking_notification_intents')
                                    ->whereColumn('booking_notification_intents.booking_id', 'bookings.id')
                                    ->where('booking_notification_intents.recipient_kind', BookingNotificationIntent::SUPPLIER)
                                    ->whereNotNull('booking_notification_intents.partner_id')
                                    ->where('booking_notification_intents.partner_id', '!=', $partnerKey);
                            })
                            ->whereNotExists(function (QueryBuilder $sub) use ($partnerId): void {
                                $sub->selectRaw('1')
                                    ->from('payments')
                                    ->whereColumn('payments.booking_id', 'bookings.id')
                                    ->whereNotNull('payments.metadata')
                                    ->whereRaw("jsonb_typeof(payments.metadata) = 'object'")
                                    ->whereRaw("jsonb_exists(payments.metadata, 'partner_id')")
                                    ->whereRaw("jsonb_typeof(payments.metadata->'partner_id') <> 'null'")
                                    ->whereRaw("(jsonb_typeof(payments.metadata->'partner_id') NOT IN ('number', 'string') OR NULLIF(btrim(payments.metadata->>'partner_id'), '') IS NULL OR btrim(payments.metadata->>'partner_id') <> ?)", [$partnerId]);
                            });
                    });
            });
    }

    public static function canAccessBooking(?User $user, Booking $booking, string $ability): bool
    {
        $partner = self::authorizedPartner($user, $ability);
        if ($partner === null) {
            return false;
        }

        return self::authorizedBookings($partner)->whereKey($booking->getKey())->exists();
    }

    public static function canAccessSupportRequest(?User $user, BookingSupportRequest $supportRequest, string $ability = self::SUPPORT_READ): bool
    {
        $partner = self::authorizedPartner($user, $ability);
        if ($partner === null) {
            return false;
        }

        return (int) $supportRequest->accepted_partner_id === (int) $partner->getKey()
            && self::authorizedBookings($partner)->whereKey($supportRequest->booking_id)->exists();
    }
}
