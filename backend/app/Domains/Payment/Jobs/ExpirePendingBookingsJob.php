<?php

namespace App\Domains\Payment\Jobs;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\AuditService;
use App\Domains\Payment\Contracts\PaymentGateway;
use App\Domains\Payment\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ExpirePendingBookingsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(AuditService $auditService, PaymentGateway $stripe): void
    {
        // Phase 1 — expire pending bookings inside a DB transaction. Collect
        // their PaymentIntent ids so we can cancel them AFTER the commit (no
        // Stripe I/O inside the txn). A stale intent that later succeeds then
        // hits the ConfirmBookingOnPayment guard (status is expired) and is
        // rejected — closing the late-webhook-resurrects-expired race.
        $intentsToCancel = DB::transaction(function () use ($auditService) {
            $bookings = Booking::where('status', Booking::STATUS_PENDING_PAYMENT)
                ->where('pending_expires_at', '<=', now())
                ->lockForUpdate()
                ->get();

            $intentIds = [];
            foreach ($bookings as $booking) {
                $beforeState = $booking->status;
                $booking->update(['status' => Booking::STATUS_EXPIRED]);

                $auditService->log(
                    $booking,
                    'system',
                    null,
                    'booking.expired',
                    $beforeState,
                    Booking::STATUS_EXPIRED,
                    ['reason' => 'pending_payment_timeout']
                );

                // The charge Payment row holds the intent id to cancel.
                $intentId = $booking->stripe_payment_intent_id ?? Payment::where('booking_id', $booking->id)
                    ->where('type', 'charge')
                    ->latest('id')
                    ->value('stripe_payment_intent_id');
                if ($intentId) {
                    $intentIds[$booking->id] = $intentId;
                }
            }

            return $intentIds;
        });

        // Phase 2 — best-effort cancel the Stripe PaymentIntents now that the
        // expiry has committed. Failures are logged and swallowed: expiry must
        // remain durable even if Stripe is unreachable.
        foreach ($intentsToCancel as $bookingId => $intentId) {
            try {
                $stripe->cancelPaymentIntent($intentId);
            } catch (\Throwable $e) {
                Log::warning('Failed to cancel Stripe PaymentIntent on expiry', [
                    'booking_id' => $bookingId,
                    'error_class' => $e::class,
                ]);
            }
        }

        if (count($intentsToCancel) > 0) {
            Log::info('Expired pending payment bookings', ['count' => count($intentsToCancel)]);
        }
    }
}
