<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingConversation;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerMembership;
use App\Domains\Partner\Support\PartnerTeamAccess;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class BookingMessageAccess
{
    public const TRAVELER = 'traveler';

    public const SUPPLIER = 'supplier';

    public const READ = 'booking-messages:read';

    public const SEND = 'booking-messages:send';

    public const MARK_READ = 'booking-messages:mark-read';

    public const REPORT = 'booking-messages:report';

    public const ABILITIES = [self::READ, self::SEND, self::MARK_READ, self::REPORT];

    public const OPEN_STATES = [Booking::STATUS_CONFIRMED, Booking::STATUS_CANCELLATION_REQUESTED];

    public const HISTORY_STATES = [
        Booking::STATUS_CONFIRMED,
        Booking::STATUS_CANCELLATION_REQUESTED,
        Booking::STATUS_COMPLETED,
        Booking::STATUS_CANCELLED,
        Booking::STATUS_NO_SHOW,
    ];

    public static function allows(User $user, string $ability): bool
    {
        if (PartnerTeamAccess::isMembershipBoundToken($user)) {
            return PartnerTeamAccess::allows($user, $ability);
        }

        return ($user->status ?? 'active') === 'active'
            && $user->tokenCan($ability)
            && ($ability !== self::SEND || $user->tokenCan('*') || ! $user->tokenCan('partner:read-only'));
    }

    /**
     * Resolve the supplier-side participant user id for a staff actor.
     *
     * Delegated staff members converse under the owner binding (the owner's
     * `user_id` on the partner row), while the actual acting staff user is
     * recorded as `sender_user_id` on each message. Non-staff and owner actors
     * keep their own id.
     */
    public static function supplierParticipantUserId(int $userId, ?int $partnerId): int
    {
        if ($partnerId !== null
            && PartnerMembership::query()
                ->where('partner_id', $partnerId)
                ->where('user_id', $userId)
                ->where('status', PartnerMembership::STATUS_ACTIVE)
                ->where('role', '!=', PartnerMembership::ROLE_OWNER)
                ->exists()) {
            return (int) (Partner::query()->whereKey($partnerId)->value('user_id') ?? $userId);
        }

        return $userId;
    }

    public static function hasScopedAbility(User $user): bool
    {
        foreach (self::ABILITIES as $ability) {
            if ($user->tokenCan($ability)) {
                return true;
            }
        }

        return false;
    }

    public static function supplierRouteAbility(?string $route): ?string
    {
        return match ($route) {
            'partner.booking-messages.inbox', 'partner.booking-messages.show' => self::READ,
            'partner.booking-messages.send' => self::SEND,
            'partner.booking-messages.read' => self::MARK_READ,
            'partner.booking-messages.report' => self::REPORT,
            default => null,
        };
    }

    /** @return Builder<Booking> */
    public static function bookings(string $actor, int $userId, ?int $partnerId): Builder
    {
        $bookings = Booking::query()->whereNotNull('bookings.traveler_id')
            ->whereNotNull('bookings.accepted_partner_id')
            ->whereNull('bookings.anonymized_at');

        if ($actor === self::SUPPLIER) {
            return $bookings->where('bookings.accepted_partner_id', $partnerId);
        }

        return $bookings->where('bookings.traveler_id', $userId);
    }

    /** @return Builder<BookingConversation> */
    public static function conversations(string $actor, int $userId, ?int $partnerId): Builder
    {
        $ownedBookings = self::bookings($actor, $userId, $partnerId)
            ->selectRaw('1')
            ->whereIn('bookings.status', self::HISTORY_STATES)
            ->whereColumn('bookings.id', 'booking_conversations.booking_id')
            ->whereColumn('bookings.traveler_id', 'booking_conversations.traveler_user_id');

        $conversationUserId = $actor === self::SUPPLIER
            ? self::supplierParticipantUserId($userId, $partnerId)
            : $userId;

        return BookingConversation::query()
            ->where($actor . '_user_id', $conversationUserId)
            ->whereNotNull('last_message_id')
            ->whereExists($ownedBookings->toBase());
    }

    public static function recipient(Booking $booking, string $kind): ?User
    {
        if ($booking->anonymized_at !== null || $booking->traveler_id === null || $booking->accepted_partner_id === null) {
            return null;
        }

        if ($kind === self::TRAVELER) {
            $user = $booking->loadMissing('traveler')->traveler;

            return $user?->role === 'traveler' && ($user->status ?? 'active') === 'active' ? $user : null;
        }

        $partner = $booking->loadMissing('acceptedSupplier.user')->acceptedSupplier;
        $user = $partner?->user;

        return $partner && (int) $partner->id === (int) $booking->accepted_partner_id
            && $partner->is_active && in_array($partner->onboarding_status, ['approved', 'complete'], true)
            && $user?->role === 'partner'
            && ($user->status ?? 'active') === 'active' ? $user : null;
    }
}
