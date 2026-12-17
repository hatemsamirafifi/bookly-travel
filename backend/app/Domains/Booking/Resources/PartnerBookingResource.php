<?php

namespace App\Domains\Booking\Resources;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingAuditLog;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Partner\Support\PartnerReadAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** @mixin Booking */
class PartnerBookingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $departure = $this->purchasedDeparture();
        $pricing = $this->pricing_snapshot;
        $audit = $this->relationLoaded('auditLogs') ? $this->resource->getRelation('auditLogs') : null;
        /** @var BookingNotificationIntent|null $intent */
        $intent = $this->resource->getRelationValue('partnerConfirmationIntent');
        $user = $request->user();
        $canManage = $user !== null && ! PartnerReadAccess::isRestricted($user);
        /** @var Carbon|null $sentAt */
        $sentAt = $intent?->getAttribute('sent_at');
        /** @var Carbon|null $cancelledAt */
        $cancelledAt = $this->resource->getAttribute('cancelled_at');

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status,
            'tour' => [
                'id' => $this->tour_id,
                'slug' => $this->tour->slug,
                'title' => $this->supplierTourTitle(),
                'cover_image_url' => $this->tour->cover_image_url,
            ],
            'traveler' => $this->when($this->relationLoaded('traveler'), function (): array {
                $traveler = $this->traveler ?? $this->guestIdentity;

                return [
                    'id' => $this->traveler_id,
                    'name' => $traveler->name ?? '',
                    'email' => $traveler->email ?? '',
                    'phone' => $traveler->phone ?? null,
                ];
            }),
            'booking_date' => $this->created_at->toDateString(),
            'tour_date' => $this->tour_date->toDateString(),
            'tour_time' => isset($departure['local_time']) ? substr($departure['local_time'], 0, 5) : $this->start_time?->format('H:i'),
            'participants' => [[
                'tier_id' => $pricing['tier_id'] ?? $this->pricing_tier_id ?? 'standard',
                'tier_name' => $pricing['tier_name'] ?? 'Standard',
                'count' => $this->participant_count,
                'price_per_person' => $this->price_per_person / 100,
            ]],
            'total_participants' => $this->participant_count,
            'total_amount' => $this->total_price / 100,
            'total_amount_minor' => $this->total_price,
            'currency' => $this->currency,
            'option' => $this->bookingOption(),
            'meeting' => $this->purchasedMeeting(),
            'tour_departure_id' => $this->tour_departure_id,
            'departure' => $departure,
            'pricing_tier_id' => $this->pricing_tier_id,
            'pricing_snapshot' => $pricing === null ? null : array_intersect_key($pricing, array_flip([
                'mode', 'tier_id', 'tier_name', 'min_participants', 'max_participants', 'unit_price_cents', 'total_price_cents', 'currency', 'participant_count',
            ])),
            'special_requests' => null,
            'payment_status' => $this->relationLoaded('supplierCharge') ? $this->supplierCharge?->status : null,
            'confirmation' => $intent === null ? null : [
                'status' => match (true) {
                    $intent->sent_at !== null => 'sent',
                    $intent->skipped_at !== null => 'skipped',
                    $intent->ambiguous_at !== null => 'uncertain',
                    default => 'pending',
                },
                'sent_at' => $sentAt?->toIso8601String(),
            ],
            'cancellation_reason' => $this->when($this->relationLoaded('traveler'), $this->cancellation_reason),
            'cancelled_at' => $cancelledAt?->toIso8601String(),
            'audit' => $this->when($audit !== null, fn () => [
                'has_more' => $audit->count() > 30,
                'events' => $audit->take(30)->map(fn (BookingAuditLog $entry) => [
                    'actor_type' => $entry->actor_type,
                    'action' => $entry->action,
                    'before_state' => $entry->before_state,
                    'after_state' => $entry->after_state,
                    'occurred_at' => $entry->created_at->toIso8601String(),
                ])->values(),
            ]),
            'can_manage' => $canManage,
            'can_complete' => $canManage && $this->status === Booking::STATUS_CONFIRMED && $this->tour_date->lt(Carbon::today()),
            'can_request_cancellation' => $canManage && $this->status === Booking::STATUS_CONFIRMED,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
