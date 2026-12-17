<?php

namespace App\Domains\Payment\Listeners;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\AuditService;
use App\Domains\Booking\Services\BookingNotificationIntents;
use App\Domains\Payment\Actions\ProcessRefundAction;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\Events\PaymentSucceeded;
use App\Domains\Payment\Exceptions\UnresolvedFinancialEffect;
use App\Domains\Payment\Models\FinancialLedgerEntry;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Services\LedgerService;
use Illuminate\Support\Facades\DB;

class ConfirmBookingOnPayment
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AuditService $audit,
        private readonly ProcessRefundAction $refunds,
        private readonly BookingNotificationIntents $notifications,
    ) {}

    public function handle(PaymentSucceeded $event): void
    {
        if (isset($event->capture) && $event->booking->id === $event->payment->booking_id) {
            $this->confirmVerifiedCapture($event->payment, $event->capture);
        }
    }

    public function confirmVerifiedCapture(Payment $payment, ChargeFacts $capture, bool $canFulfill = true): bool
    {
        return DB::transaction(function () use ($payment, $capture, $canFulfill): bool {
            $booking = Booking::query()->lockForUpdate()->findOrFail($payment->booking_id);
            $lockedPayment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($lockedPayment->booking_id !== $booking->id || $lockedPayment->type !== 'charge') {
                throw new UnresolvedFinancialEffect('Capture booking association changed.');
            }

            $winnerIntent = $booking->stripe_payment_intent_id;
            if ($winnerIntent === null && $booking->confirmed_charge_effect_id === null && $booking->payment_confirmed_at !== null) {
                $winnerIntent = $this->historicalWinnerIntent($booking);
            }
            $effect = $this->ledger->recordVerifiedCharge($lockedPayment, $capture);
            if (in_array($lockedPayment->status, ['pending', 'failed'], true)) {
                $lockedPayment->update([
                    'status' => 'succeeded',
                    'card_brand' => $capture->cardBrand ?? $lockedPayment->card_brand,
                    'card_last_four' => $capture->cardLastFour ?? $lockedPayment->card_last_four,
                ]);
            }

            if ((int) $booking->confirmed_charge_effect_id === $effect->id) {
                return true;
            }

            if ($booking->confirmed_charge_effect_id !== null) {
                $this->refunds->requestForCapture($lockedPayment, $capture);

                return true;
            }

            if ($booking->payment_confirmed_at !== null
                || in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_COMPLETED, Booking::STATUS_NO_SHOW], true)) {
                if ($booking->payment_confirmed_at === null
                    || ($booking->pending_expires_at !== null && ! $booking->payment_confirmed_at->lt($booking->pending_expires_at))) {
                    return false;
                }

                if ($winnerIntent === null || $capture->paymentIntentId === null) {
                    return false;
                }
                if ($winnerIntent !== $capture->paymentIntentId) {
                    $this->refunds->requestForCapture($lockedPayment, $capture);

                    return true;
                }
                if ($capture->amount !== $booking->total_price || strtoupper($capture->currency) !== strtoupper($booking->currency)) {
                    return false;
                }

                $booking->update(['confirmed_charge_effect_id' => $effect->id]);

                return true;
            }

            if ($booking->status !== Booking::STATUS_PENDING_PAYMENT) {
                $this->refunds->requestForCapture($lockedPayment, $capture);

                return true;
            }

            if ($booking->pending_expires_at === null || $booking->traveler_id === null) {
                return false;
            }

            $decisionTime = now();
            if (! $canFulfill || ! $decisionTime->lt($booking->pending_expires_at)
                || $capture->amount !== $booking->total_price
                || strtoupper($capture->currency) !== strtoupper($booking->currency)) {
                $booking->update(['status' => Booking::STATUS_EXPIRED]);
                $this->audit->log($booking, 'system', null, 'unconfirmable_capture',
                    Booking::STATUS_PENDING_PAYMENT, Booking::STATUS_EXPIRED, ['payment_id' => $lockedPayment->id]);
                $this->refunds->requestForCapture($lockedPayment, $capture);

                return true;
            }

            $booking->update([
                'status' => Booking::STATUS_CONFIRMED,
                'payment_confirmed_at' => $decisionTime,
                'confirmed_charge_effect_id' => $effect->id,
                'stripe_payment_intent_id' => $capture->paymentIntentId ?? $booking->stripe_payment_intent_id,
            ]);
            $this->audit->log($booking, 'system', null, 'payment_confirmed',
                Booking::STATUS_PENDING_PAYMENT, Booking::STATUS_CONFIRMED, ['payment_id' => $lockedPayment->id]);
            $this->notifications->recordConfirmation($booking);

            return true;
        });
    }

    private function historicalWinnerIntent(Booking $booking): ?string
    {
        // A verified event arriving today cannot establish which payment won
        // a historical booking. Use one matching debit present at confirmation.
        $entries = FinancialLedgerEntry::query()
            ->where('booking_id', $booking->id)->where('entry_type', 'debit')
            ->where('amount', $booking->total_price)->where('currency', strtoupper($booking->currency))
            ->where('created_at', '<=', $booking->payment_confirmed_at)
            ->whereNotExists(fn ($effects) => $effects->from('provider_effects')
                ->whereColumn('ledger_entry_id', 'financial_ledger_entries.id'))
            ->with('payment')->limit(2)->get();
        $payment = $entries->count() === 1 ? $entries->first()?->payment : null;

        return $payment?->type === 'charge' && $payment->booking_id === $booking->id ? $payment->stripe_payment_intent_id : null;
    }
}
