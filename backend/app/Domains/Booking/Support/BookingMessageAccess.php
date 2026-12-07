<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingConversation;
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
        return ($user->status ?? 'active') === 'active'
            && $user->tokenCan($ability)
            && ($ability !== self::SEND || $user->tokenCan('*') || ! $user->tokenCan('partner:read-only'));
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
            return $bookings->where('bookings.accepted_partner_id', $partnerId)
                ->whereRelation('tour', 'partner_id', $partnerId);
        }

        return $bookings->where('bookings.traveler_id', $userId);
    }

    /** @return Builder<BookingConversation> */
    public static function conversations(string $actor, int $userId, ?int $partnerId): Builder
    {
        $ownedBookings = self::bookings($actor, $userId, $partnerId)
            ->select('bookings.id')->whereIn('bookings.status', self::HISTORY_STATES);

        return BookingConversation::query()
            ->where($actor . '_user_id', $userId)
            ->whereNotNull('last_message_id')
            ->whereIn('booking_id', $ownedBookings->whereColumn('bookings.traveler_id', 'booking_conversations.traveler_user_id'));
    }

    public static function recipient(Booking $booking, string $kind): ?User
    {
        $booking->loadMissing(['traveler', 'tour.partnerRecord.user']);
        if ($booking->anonymized_at !== null || $booking->traveler_id === null || $booking->accepted_partner_id === null) {
            return null;
        }

        if ($kind === self::TRAVELER) {
            $user = $booking->traveler;

            return $user?->role === 'traveler' && ($user->status ?? 'active') === 'active' ? $user : null;
        }

        $partner = $booking->tour?->partnerRecord;
        $user = $partner?->user;

        return $partner && (int) $partner->id === (int) $booking->accepted_partner_id
            && $partner->is_active && in_array($partner->onboarding_status, ['approved', 'complete'], true)
            && $user?->role === 'partner'
            && ($user->status ?? 'active') === 'active' ? $user : null;
    }
}
