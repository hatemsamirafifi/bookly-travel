<?php

namespace App\Domains\Booking\DTOs;

use App\Domains\Booking\Models\Booking;
use App\Models\TourDeparture;
use Illuminate\Support\Carbon;

class BookingResponseDTO
{
    public static function fromBooking(Booking $booking): array
    {
        $tour = $booking->tour;

        $data = [
            'reference' => $booking->reference,
            'tour' => [
                'slug' => $tour->slug,
                'title' => '',
                'location' => $tour->location,
            ],
            'tour_date' => $booking->tour_date->toDateString(),
            'participant_count' => $booking->participant_count,
            'pricing' => [
                'price_per_person' => [
                    'amount' => $booking->price_per_person,
                    'currency' => $booking->currency,
                    'formatted' => Booking::formatPrice($booking->price_per_person, $booking->currency),
                ],
                'total' => [
                    'amount' => $booking->total_price,
                    'currency' => $booking->currency,
                    'formatted' => Booking::formatPrice($booking->total_price, $booking->currency),
                ],
            ],
            'total_price' => [
                'amount' => $booking->total_price,
                'currency' => $booking->currency,
                'formatted' => Booking::formatPrice($booking->total_price, $booking->currency),
            ],
            'status' => $booking->status,
            'cancellation_policy' => $booking->cancellation_policy,
            'cancellation_window_hours' => $booking->cancellation_window_hours,
            'can_cancel' => $booking->canCancel(),
            // `cancelled_at` is cast `datetime` (Carbon at runtime) but larastan
            // types custom datetime casts as string, so parse it explicitly to
            // keep the analyzer happy without changing the serialized shape.
            'cancelled_at' => $booking->cancelled_at
                ? Carbon::parse($booking->cancelled_at)->toIso8601String()
                : null,
            'created_at' => $booking->created_at->toIso8601String(),
        ];

        // Add traveler name when loaded
        if ($booking->relationLoaded('traveler')) {
            $data['traveler_name'] = $booking->traveler->name;
        }

        // Add payment details when loaded
        if ($booking->relationLoaded('payment') && $booking->payment) {
            $data['payment'] = [
                'status' => $booking->payment->status,
                'amount' => [
                    'amount' => $booking->payment->amount,
                    'currency' => $booking->payment->currency,
                    'formatted' => Booking::formatPrice($booking->payment->amount, $booking->payment->currency),
                ],
                'card_last_four' => $booking->payment->card_last_four,
                'card_brand' => $booking->payment->card_brand,
                'paid_at' => $booking->payment_confirmed_at?->toIso8601String(),
            ];
        }

        // Add richer tour detail when available
        if ($tour->relationLoaded('translations')) {
            $translation = $tour->translations->firstWhere('locale', $booking->locale)
                ?? $tour->sourceTranslation()
                ?? $tour->translations->firstWhere('locale', 'en');
            if ($translation) {
                $data['tour']['title'] = $translation->title;
            }
        }

        $data['tour'] = array_merge($data['tour'], [
            'cover_image_url' => $tour->cover_image_url,
        ]);

        // The option the traveler bought, exactly as it was served to them at
        // purchase time (snapshotted title/pickup in their requested booking
        // locale, with the text's actual locale). Null for option-less
        // bookings — legacy rows and tours without options keep working.
        $data['option'] = $booking->bookingOption();

        // EGM-005 D3, D5: Concrete departure and pricing snapshot
        /** @var array<string, mixed>|null $snapshot */
        $snapshot = $booking->getAttribute('departure_snapshot');
        if ($snapshot !== null) {
            unset($snapshot['requested_departure_id'], $snapshot['meeting']);
            $data['departure'] = $snapshot;
        } elseif ($booking->tour_departure_id) {
            /** @var TourDeparture|null $departure */
            $departure = $booking->relationLoaded('departure') ? $booking->departure : $booking->departure()->first();
            $data['departure'] = $departure ? [
                'id' => $departure->id,
                'starts_at' => $departure->starts_at->toIso8601String(),
                'timezone' => $departure->timezone,
                'local_date' => $departure->local_date,
                'local_time' => $departure->local_time,
            ] : null;
        }

        if ($booking->pricing_snapshot) {
            $data['pricing_snapshot'] = $booking->pricing_snapshot;
        }

        return $data;
    }
}
