<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Domains\Payment\Contracts\PaymentGateway;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentIntentRequest;
use App\Domains\Payment\Services\ApplicationFeeCalculator;
use App\Domains\Payment\Services\BookingCommissionSnapshotService;
use App\Domains\Payment\Services\StripeFinancialEvidence;
use App\Domains\Payment\Services\StripeService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;

class CreatePaymentIntentAction
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly PaymentRecoveryGateway $recovery,
        private readonly ApplicationFeeCalculator $feeCalculator,
        private readonly ?BookingCommissionSnapshotService $commissionSnapshots = null,
    ) {}

    public function execute(Booking $subject): string
    {
        [$request, $payment, $pending] = $this->claim($subject);
        if ($request !== null) {
            return $this->completeIntentRequest($request, $pending);
        }

        $intentId = $payment->stripe_payment_intent_id;
        $recorded = PaymentIntentRequest::query()->where('booking_id', $pending->id)
            ->where('stripe_payment_intent_id', $intentId)->first();
        $secret = $recorded->client_secret ?? ($payment->metadata['client_secret'] ?? null);
        if ($payment->status === 'pending' && is_string($secret) && $secret !== '') {
            $this->requireAuthorizedPending($pending->fresh());

            return $secret;
        }

        $state = $this->recovery->retrieveIntentState($intentId, $payment->amount, $payment->currency,
            $payment->metadata['provider_account'] ?? 'platform', $payment->metadata['livemode'] ?? ResolveVerifiedChargePayment::configuredLivemode());
        if ($state === null) {
            throw new RuntimeException('The linked PaymentIntent requires reconciliation.');
        }
        if ($state->status === 'canceled') {
            [$replacement, , $pending] = $this->claim($subject, $intentId);
            if ($replacement === null) {
                throw new ConflictHttpException('A newer payment attempt already exists.');
            }

            return $this->completeIntentRequest($replacement, $pending);
        }
        if ($state->status === 'succeeded' || $state->clientSecret === null
            || StripeService::parseIntentId($state->clientSecret) !== $intentId) {
            throw new ConflictHttpException('The linked payment is being reconciled.');
        }

        $this->requireAuthorizedPending($pending->fresh());

        return $state->clientSecret;
    }

    /** @return array{?PaymentIntentRequest, ?Payment, Booking} */
    private function claim(Booking $subject, ?string $replacing = null): array
    {
        return DB::transaction(function () use ($subject, $replacing): array {
            $booking = Booking::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            $this->requireAuthorizedPending($booking);
            $open = PaymentIntentRequest::query()->where('booking_id', $booking->id)->whereNull('resolved_at')->first();
            if ($open !== null) {
                return [$open, null, $booking];
            }

            $payment = Payment::query()->where('booking_id', $booking->id)->where('type', 'charge')
                ->when($booking->stripe_payment_intent_id !== null, fn ($query) => $query->where('stripe_payment_intent_id', $booking->stripe_payment_intent_id))
                ->latest('id')->first();
            if ($payment !== null && $replacing !== $payment->stripe_payment_intent_id) {
                return [null, $payment, $booking];
            }

            return [$this->recordRequest($booking, $replacing), null, $booking];
        });
    }

    private function recordRequest(Booking $booking, ?string $replacing): PaymentIntentRequest
    {
        $booking->loadMissing('tour.partnerRecord');
        $partner = $booking->tour?->partnerRecord;
        if ($booking->accepted_partner_id !== null && $partner?->id !== $booking->accepted_partner_id) {
            $partner = Partner::query()->find($booking->accepted_partner_id);
        }
        $snapshot = ($partner !== null && $this->commissionSnapshots !== null)
            ? $this->commissionSnapshots->captureIfRuleExists($booking, $partner)
            : null;

        if ($snapshot !== null) {
            $destination = $snapshot->settlement_channel === BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE
                ? $snapshot->destination_account_id
                : null;
            $fee = ($destination !== null && $snapshot->commission_amount_minor > 0)
                ? (int) $snapshot->commission_amount_minor
                : null;
        } else {
            $destination = $partner?->stripe_charges_enabled ? ($partner->stripe_account_id ?: null) : null;
            $fee = $destination !== null ? $this->feeCalculator->calculate(
                $booking->total_price, (string) config('services.stripe.platform_commission_percent', '15.00'),
            ) : null;
        }
        $id = (string) Str::uuid();

        return PaymentIntentRequest::create([
            'id' => $id,
            'booking_id' => $booking->id,
            'idempotency_key' => $replacing === null ? $booking->idempotency_key : 'bookly-payment-intent-' . $id,
            'amount' => $booking->total_price,
            'currency' => $booking->currency,
            'provider_account' => 'platform',
            'livemode' => ResolveVerifiedChargePayment::configuredLivemode(),
            'destination_account_id' => $destination,
            'application_fee_amount' => $fee,
            'partner_id' => $partner?->id,
            'replaces_payment_intent_id' => $replacing,
            'metadata' => array_filter([
                'booking_reference' => $booking->reference,
                'tour_id' => (string) $booking->tour_id,
                'partner_id' => $partner !== null ? (string) $partner->id : null,
                'bookly_payment_request_id' => $id,
            ]),
        ]);
    }

    private function completeIntentRequest(PaymentIntentRequest $request, Booking $booking): string
    {
        $this->requireAuthorizedPending($booking->fresh());
        $metadata = $request->metadata;
        ksort($metadata);
        $secret = $this->gateway->createPaymentIntent(
            $request->amount, $request->currency, $request->idempotency_key,
            $request->destination_account_id, $request->application_fee_amount, $metadata,
        );
        $intentId = StripeService::parseIntentId($secret);
        if (StripeFinancialEvidence::id($intentId, 'pi_') === null || ! str_contains($secret, '_secret_')) {
            throw new RuntimeException('The provider response has no verified PaymentIntent identity.');
        }

        $current = DB::transaction(function () use ($request, $secret, $intentId): Booking {
            $booking = Booking::query()->whereKey($request->booking_id)->lockForUpdate()->firstOrFail();
            $attempt = PaymentIntentRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($attempt->stripe_payment_intent_id !== null && $attempt->stripe_payment_intent_id !== $intentId) {
                throw new RuntimeException('The provider returned a different identity for the same request.');
            }
            $payment = Payment::query()->firstOrCreate([
                'stripe_payment_intent_id' => $intentId,
                'type' => 'charge',
            ], [
                'booking_id' => $booking->id,
                'amount' => $request->amount,
                'currency' => $request->currency,
                'status' => 'pending',
                'metadata' => [
                    'payment_intent_request_id' => $request->id,
                    'provider_account' => $request->provider_account,
                    'livemode' => $request->livemode,
                    'destination_account_id' => $request->destination_account_id,
                    'application_fee_amount' => $request->application_fee_amount,
                    'partner_id' => $request->partner_id,
                ],
            ]);
            if ($payment->booking_id !== $booking->id || $payment->amount !== $request->amount
                || strtoupper($payment->currency) !== strtoupper($request->currency)) {
                throw new RuntimeException('The PaymentIntent is already bound to different booking facts.');
            }
            $attempt->update(['stripe_payment_intent_id' => $intentId, 'client_secret' => $secret, 'resolved_at' => $attempt->resolved_at ?? now()]);
            if ($booking->status === Booking::STATUS_PENDING_PAYMENT
                && ($booking->stripe_payment_intent_id === $request->replaces_payment_intent_id || $booking->stripe_payment_intent_id === null)) {
                $booking->update(['stripe_payment_intent_id' => $intentId]);
            }

            return $booking;
        });
        $this->requireAuthorizedPending($current);

        return $secret;
    }

    private function requireAuthorizedPending(?Booking $booking): void
    {
        $traveler = $booking !== null ? User::find($booking->traveler_id) : null;
        if ($traveler?->role !== 'traveler' || ! $traveler->hasVerifiedEmail()) {
            throw new AccessDeniedHttpException('A verified traveler account is required.');
        }
        if ($booking->status !== Booking::STATUS_PENDING_PAYMENT) {
            throw new ConflictHttpException('This booking can no longer be paid.');
        }
        if ($booking->pending_expires_at === null || ! now()->lt($booking->pending_expires_at)) {
            throw new GoneHttpException('This booking payment window has expired.');
        }
    }
}
