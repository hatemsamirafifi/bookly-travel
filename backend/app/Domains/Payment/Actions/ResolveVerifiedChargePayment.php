<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentIntentRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ResolveVerifiedChargePayment
{
    public function __construct(private readonly PaymentRecoveryGateway $gateway) {}

    public function execute(ChargeFacts $capture): ?Payment
    {
        $invoiceBooking = $capture->invoiceId !== null
            ? Booking::query()->where('stripe_invoice_id', $capture->invoiceId)->first()
            : null;
        $payment = $capture->paymentIntentId !== null
            ? Payment::query()->where('stripe_payment_intent_id', $capture->paymentIntentId)->where('type', 'charge')->first()
            : null;

        if ($payment !== null) {
            return $this->matchesScope($payment, $capture)
                && ($invoiceBooking === null || $invoiceBooking->id === $payment->booking_id) ? $payment : null;
        }

        if ($capture->paymentIntentId === null) {
            return null;
        }

        if ($invoiceBooking !== null) {
            return $this->attachInvoiceCapture($invoiceBooking, $capture);
        }

        $request = PaymentIntentRequest::query()->where('stripe_payment_intent_id', $capture->paymentIntentId)->first();
        if ($request === null) {
            $requestId = $this->gateway->paymentIntentRequestId($capture->paymentIntentId, $capture->account, $capture->livemode);
            $request = $requestId !== null && Str::isUuid($requestId) ? PaymentIntentRequest::find($requestId) : null;
        }

        return $request !== null ? $this->attachAttemptCapture($request, $capture) : null;
    }

    private function attachAttemptCapture(PaymentIntentRequest $request, ChargeFacts $capture): ?Payment
    {
        return DB::transaction(function () use ($request, $capture): ?Payment {
            $booking = Booking::query()->whereKey($request->booking_id)->lockForUpdate()->first();
            $claim = PaymentIntentRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($booking === null || $booking->id !== $claim->booking_id
                || $claim->provider_account !== $capture->account || $claim->livemode !== $capture->livemode
                || $claim->amount !== $capture->amount || strtoupper($claim->currency) !== strtoupper($capture->currency)
                || ($claim->stripe_payment_intent_id !== null && $claim->stripe_payment_intent_id !== $capture->paymentIntentId)) {
                return null;
            }

            $payment = $this->attach($booking, $capture, [
                'payment_intent_request_id' => $claim->id,
                'destination_account_id' => $claim->destination_account_id,
                'application_fee_amount' => $claim->application_fee_amount,
                'partner_id' => $claim->partner_id,
            ]);
            if ($payment !== null) {
                $claim->update([
                    'stripe_payment_intent_id' => $capture->paymentIntentId,
                    'resolved_at' => $claim->resolved_at ?? now(),
                ]);
            }

            return $payment;
        });
    }

    private function attachInvoiceCapture(Booking $invoiceBooking, ChargeFacts $capture): ?Payment
    {
        return DB::transaction(function () use ($invoiceBooking, $capture): ?Payment {
            $booking = Booking::query()->whereKey($invoiceBooking->id)->lockForUpdate()->first();
            if ($booking === null || $booking->stripe_invoice_id !== $capture->invoiceId
                || $capture->account !== 'platform' || $capture->livemode !== self::configuredLivemode()) {
                return null;
            }

            return $this->attach($booking, $capture, ['invoice_id' => $capture->invoiceId]);
        });
    }

    private function attach(Booking $booking, ChargeFacts $capture, array $metadata): ?Payment
    {
        $payment = Payment::query()->firstOrCreate([
            'stripe_payment_intent_id' => $capture->paymentIntentId,
            'type' => 'charge',
        ], [
            'booking_id' => $booking->id,
            'amount' => $booking->total_price,
            'currency' => $booking->currency,
            'status' => 'pending',
            'metadata' => $metadata + ['provider_account' => $capture->account, 'livemode' => $capture->livemode],
        ]);

        return $payment->booking_id === $booking->id && $this->matchesScope($payment, $capture) ? $payment : null;
    }

    private function matchesScope(Payment $payment, ChargeFacts $capture): bool
    {
        return ($payment->metadata['provider_account'] ?? 'platform') === $capture->account
            && ($payment->metadata['livemode'] ?? self::configuredLivemode()) === $capture->livemode;
    }

    public static function configuredLivemode(): bool
    {
        $secret = config('services.stripe.secret');

        return is_string($secret) && (str_starts_with($secret, 'sk_live_') || str_starts_with($secret, 'rk_live_'));
    }
}
