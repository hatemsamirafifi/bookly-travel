<?php

namespace App\Domains\Booking\Queries;

use Illuminate\Database\Eloquent\Builder;

final class SupplierBookingSchedule
{
    public const START = "coalesce((bookings.departure_snapshot->>'starts_at')::timestamptz, purchased_departure.starts_at)";

    public const ZONE = "coalesce(bookings.departure_snapshot->>'timezone', purchased_departure.timezone)";

    public static function joinLegacyDeparture(Builder $query): void
    {
        $query->leftJoin('tour_departures as purchased_departure', function ($join): void {
            $join->on('purchased_departure.id', '=', 'bookings.tour_departure_id')
                ->on('purchased_departure.tour_id', '=', 'bookings.tour_id')
                ->on('purchased_departure.local_date', '=', 'bookings.tour_date')
                ->whereRaw('purchased_departure.tour_option_id IS NOT DISTINCT FROM bookings.tour_option_id')
                ->whereNull('bookings.departure_snapshot');
        });
    }
}
