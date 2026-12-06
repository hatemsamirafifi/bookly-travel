<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\Listeners\ConfirmBookingOnPayment;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentIntentRequest;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ConfirmDeterministicPaymentAction
{
    public function __construct(private readonly ConfirmBookingOnPayment $confirmBooking) {}

    public function execute(string $reference, int $travelerId, string $clientSecret): Booking
    {
        abort_unless(app()->environment(['local', 'testing']) && config('services.payment.gateway') === 'deterministic', 404);

        return DB::transaction(function () use ($reference, $travelerId, $clientSecret): Booking {
            $booking = Booking::where('reference', $reference)
                ->where('traveler_id', $travelerId)
                ->lockForUpdate()
                ->first();

            if (! $booking) {
                throw new NotFoundHttpException('Booking not found.');
            }

            $intentId = explode('_secret_', $clientSecret, 2)[0];
            $payment = Payment::where('booking_id', $booking->id)
                ->where('stripe_payment_intent_id', $intentId)
                ->where('type', 'charge')
                ->lockForUpdate()
                ->first();
            $storedSecret = $payment?->metadata['client_secret'] ?? PaymentIntentRequest::query()
                ->where('booking_id', $booking->id)
                ->where('stripe_payment_intent_id', $intentId)
                ->first()?->client_secret;

            if (! $payment || ! is_string($storedSecret) || ! hash_equals($storedSecret, $clientSecret)) {
                throw new NotFoundHttpException('Booking payment not found.');
            }

            if ($booking->status === Booking::STATUS_CONFIRMED && $payment->status === 'succeeded') {
                return $booking;
            }

            if ($booking->status !== Booking::STATUS_PENDING_PAYMENT
                || ! in_array($payment->status, ['pending', 'succeeded'], true)
                || $booking->pending_expires_at === null || ! now()->lt($booking->pending_expires_at)) {
                throw new ConflictHttpException('This booking can no longer be paid.');
            }

            $capture = new ChargeFacts(
                'ch_det_' . substr(hash('sha256', $intentId), 0, 32), $intentId, $payment->amount,
                $payment->currency, 'platform', false, cardBrand: 'deterministic-test', cardLastFour: '4242',
            );
            $payment->update(['metadata' => array_merge($payment->metadata ?? [], ['deterministic_charge_id' => $capture->id])]);
            $this->confirmBooking->confirmVerifiedCapture($payment, $capture);
            $booking->refresh();

            return $booking;
        });
    }
}
