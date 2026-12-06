<?php

namespace App\Domains\Payment\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\BookingNotificationIntents;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\StripeWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Event;

class StripeDisputeState
{
    public function __construct(
        private readonly BookingNotificationIntents $notifications,
    ) {}

    public function record(Event $event, string $eventId, string $outcome): void
    {
        // The local charge PaymentIntents belong to the platform account,
        // including charges with a connected destination.
        $intentId = data_get($event, 'data.object.payment_intent');
        $disputeId = data_get($event, 'data.object.id');
        if (data_get($event, 'account') !== null || ! is_string($intentId) || $intentId === ''
            || ! is_string($disputeId) || $disputeId === '') {
            return;
        }

        DB::transaction(function () use ($intentId, $disputeId, $eventId, $outcome): void {
            $chargeQuery = Payment::query()->where('stripe_payment_intent_id', $intentId)->where('type', 'charge');
            $bookingId = (clone $chargeQuery)->value('booking_id');
            if ($bookingId === null || Booking::query()->lockForUpdate()->find($bookingId) === null) {
                return;
            }

            $payment = $chargeQuery->where('booking_id', $bookingId)->lockForUpdate()->first();
            if ($payment === null) {
                return;
            }

            $metadata = $payment->metadata ?? [];
            $disputes = $metadata['stripe_disputes'] ?? [];
            // A replayed opening or conflicting closure must preserve the
            // outcome already recorded for this provider dispute.
            if (! in_array($disputes[$disputeId] ?? null, ['won', 'lost', $outcome], true)) {
                $disputes[$disputeId] = $outcome;
                $metadata['stripe_disputes'] = $disputes;
                $payment->metadata = $metadata;

                if (in_array($payment->status, ['succeeded', 'disputed'], true)) {
                    $payment->status = array_intersect(['open', 'lost'], $disputes) === [] ? 'succeeded' : 'disputed';
                }

                $payment->save();

                if ($outcome === 'open') {
                    Log::error('ADMIN ALERT: Dispute created for payment — admin review required', ['payment_id' => $payment->id]);
                    $this->notifications->recordAdministratorAlert('payment_disputed', 'payment', $payment->id);
                }
            }

            StripeWebhookEvent::where('stripe_event_id', $eventId)
                ->update(['processing_status' => 'processed', 'processed_at' => now()]);
        });
    }
}
