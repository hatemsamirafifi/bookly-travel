<?php

namespace App\Domains\Payment\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Exceptions\UnresolvedFinancialEffect;
use App\Domains\Payment\Models\FinancialEffect;
use App\Domains\Payment\Models\FinancialLedgerEntry;
use App\Domains\Payment\Models\Payment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class LedgerService
{
    public function __construct(
        private readonly ?SupplierEarningsLedgerService $supplierEarningsLedger = null,
    ) {}

    public function recordVerifiedCharge(Payment $payment, ChargeFacts $facts): FinancialEffect
    {
        $identity = $this->effectIdentity(FinancialEffect::TYPE_CHARGE, $facts->account, $facts->livemode, $facts->id);
        $currency = $this->verifiedCurrency($facts->amount, $facts->currency);

        try {
            return DB::transaction(function () use ($payment, $facts, $identity, $currency): FinancialEffect {
                $payment = $this->lockChargePayment($payment);
                $this->requireChargeAssociation($payment, $facts);

                $existing = FinancialEffect::where($identity)->first();
                if ($existing !== null) {
                    $matched = $this->requireMatchingEffect($existing, $payment->id, null, $facts->amount, $currency);
                    $this->supplierEarningsLedger?->recordVerifiedChargeEffectIfSnapshotExists($matched);

                    return $matched;
                }

                $entry = $this->recordVerifiedEntry($payment, 'debit', $facts->amount, $currency);

                $effect = FinancialEffect::create($identity + [
                    'booking_id' => $payment->booking_id,
                    'payment_id' => $payment->id,
                    'ledger_entry_id' => $entry->id,
                    'amount' => $facts->amount,
                    'currency' => $currency,
                ]);
                $this->supplierEarningsLedger?->recordVerifiedChargeEffectIfSnapshotExists($effect);

                return $effect;
            });
        } catch (UniqueConstraintViolationException) {
            // The savepoint rolls back a tentative debit if a different worker owns this fact.
            return $this->requireMatchingEffect(FinancialEffect::where($identity)->first(), $payment->id, null, $facts->amount, $currency);
        }
    }

    public function recordVerifiedRefund(Payment $chargePayment, RefundFacts $facts): FinancialEffect
    {
        if ($facts->status !== 'succeeded') {
            throw new UnresolvedFinancialEffect('refund_not_succeeded');
        }

        $identity = $this->effectIdentity(FinancialEffect::TYPE_REFUND, $facts->account, $facts->livemode, $facts->id);
        $currency = $this->verifiedCurrency($facts->amount, $facts->currency);

        try {
            return DB::transaction(function () use ($chargePayment, $facts, $identity, $currency): FinancialEffect {
                $chargePayment = $this->lockChargePayment($chargePayment);
                $charge = $this->requireRefundCharge($chargePayment, $facts, $currency);

                $existing = FinancialEffect::where($identity)->first();
                if ($existing !== null) {
                    $matched = $this->requireMatchingEffect($existing, null, $charge->id, $facts->amount, $currency);
                    $this->supplierEarningsLedger?->recordVerifiedRefundEffectIfSnapshotExists($matched);

                    return $matched;
                }

                $refunded = (int) FinancialEffect::where('charge_effect_id', $charge->id)->sum('amount');
                if ($refunded + $facts->amount > $charge->amount) {
                    throw new UnresolvedFinancialEffect('refund_exceeds_verified_charge');
                }

                $refund = $this->verifiedRefundPayment($chargePayment, $facts, $currency);
                $entry = $this->recordVerifiedEntry($refund, 'credit', $facts->amount, $currency);

                $effect = FinancialEffect::create($identity + [
                    'booking_id' => $refund->booking_id,
                    'payment_id' => $refund->id,
                    'ledger_entry_id' => $entry->id,
                    'charge_effect_id' => $charge->id,
                    'amount' => $facts->amount,
                    'currency' => $currency,
                ]);
                $this->supplierEarningsLedger?->recordVerifiedRefundEffectIfSnapshotExists($effect);

                return $effect;
            });
        } catch (UniqueConstraintViolationException) {
            $charge = $this->requireRefundCharge($chargePayment, $facts, $currency);

            return $this->requireMatchingEffect(FinancialEffect::where($identity)->first(), null, $charge->id, $facts->amount, $currency);
        }
    }

    public function recordCharge(Payment $payment): bool
    {
        $entry = FinancialLedgerEntry::firstOrCreate(
            [
                'payment_id' => $payment->id,
                'entry_type' => 'debit',
            ],
            [
                'booking_id' => $payment->booking_id,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'actor' => 'system',
                'description' => 'Payment captured for booking ' . $payment->booking->reference,
            ]
        );

        return $entry->wasRecentlyCreated;
    }

    public function hasChargeRecord(Payment $payment): bool
    {
        return FinancialLedgerEntry::where('payment_id', $payment->id)
            ->where('entry_type', 'debit')
            ->exists();
    }

    public function recordRefund(Payment $payment): bool
    {
        $entry = FinancialLedgerEntry::firstOrCreate(
            [
                'payment_id' => $payment->id,
                'entry_type' => 'credit',
            ],
            [
                'booking_id' => $payment->booking_id,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'actor' => 'system',
                'description' => 'Refund issued for booking ' . $payment->booking->reference,
            ]
        );

        return $entry->wasRecentlyCreated;
    }

    /** @return array{type: string, provider_account: string, livemode: bool, provider_id: string} */
    private function effectIdentity(string $type, string $account, bool $livemode, string $id): array
    {
        $prefix = $type === FinancialEffect::TYPE_CHARGE ? 'ch_' : 're_';
        if (! str_starts_with($id, $prefix) || preg_match('/\A[A-Za-z0-9_]{4,255}\z/', $id) !== 1
            || preg_match('/\A[A-Za-z0-9_-]{1,255}\z/', $account) !== 1) {
            throw new UnresolvedFinancialEffect('invalid_provider_identity');
        }

        return ['type' => $type, 'provider_account' => $account, 'livemode' => $livemode, 'provider_id' => $id];
    }

    private function verifiedCurrency(int $amount, string $currency): string
    {
        $currency = strtoupper($currency);
        if ($amount <= 0 || $amount > 2147483647 || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            throw new UnresolvedFinancialEffect('invalid_provider_amount_or_currency');
        }

        return $currency;
    }

    private function lockChargePayment(Payment $payment): Payment
    {
        $booking = Booking::whereKey($payment->booking_id)->lockForUpdate()->first();
        if ($booking === null) {
            throw new UnresolvedFinancialEffect('charge_booking_not_found');
        }

        $locked = Payment::whereKey($payment->id)->where('booking_id', $booking->id)
            ->where('type', 'charge')->lockForUpdate()->first();
        if ($locked === null) {
            throw new UnresolvedFinancialEffect('charge_payment_not_found');
        }

        return $locked->setRelation('booking', $booking);
    }

    private function requireChargeAssociation(Payment $payment, ChargeFacts $facts): void
    {
        $matchesIntent = $facts->paymentIntentId !== null && $payment->stripe_payment_intent_id === $facts->paymentIntentId;
        $matchesInvoice = $facts->paymentIntentId === null && $facts->invoiceId !== null
            && $payment->booking->stripe_invoice_id === $facts->invoiceId
            && ($payment->metadata['invoice_id'] ?? null) === $facts->invoiceId;

        if ((! $matchesIntent && ! $matchesInvoice)
            || (isset($payment->metadata['provider_account']) && $payment->metadata['provider_account'] !== $facts->account)
            || (isset($payment->metadata['livemode']) && $payment->metadata['livemode'] !== $facts->livemode)) {
            throw new UnresolvedFinancialEffect('charge_association_mismatch');
        }
    }

    private function requireRefundCharge(Payment $payment, RefundFacts $facts, string $currency): FinancialEffect
    {
        $identity = $this->effectIdentity(FinancialEffect::TYPE_CHARGE, $facts->account, $facts->livemode, $facts->chargeId);
        $charge = FinancialEffect::where($identity)->first();

        if ($charge === null
            || $charge->payment_id !== $payment->id
            || $charge->booking_id !== $payment->booking_id
            || $charge->currency !== $currency
            || ($facts->paymentIntentId !== null && $payment->stripe_payment_intent_id !== $facts->paymentIntentId)) {
            throw new UnresolvedFinancialEffect('refund_requires_matching_verified_charge');
        }

        return $charge;
    }

    private function requireMatchingEffect(?FinancialEffect $effect, ?int $paymentId, ?int $chargeEffectId, int $amount, string $currency): FinancialEffect
    {
        if ($effect === null || ($paymentId !== null && $effect->payment_id !== $paymentId)
            || $effect->charge_effect_id !== $chargeEffectId || $effect->amount !== $amount || $effect->currency !== $currency) {
            throw new UnresolvedFinancialEffect('provider_effect_conflict');
        }

        return $effect;
    }

    private function verifiedRefundPayment(Payment $charge, RefundFacts $facts, string $currency): Payment
    {
        $previous = Payment::where('type', 'refund')->where('stripe_refund_id', $facts->id)
            ->whereNotExists(function ($effects): void {
                $effects->from('provider_effects')->whereColumn('provider_effects.payment_id', 'payments.id');
            })->limit(2)->get();
        if ($previous->isNotEmpty()) {
            $refund = $previous->first();
            if ($previous->count() !== 1 || $refund->booking_id !== $charge->booking_id
                || ! in_array($refund->stripe_payment_intent_id, [$charge->stripe_payment_intent_id, $charge->stripe_payment_intent_id . '_refund'], true)
                || $refund->amount !== $facts->amount || strtoupper($refund->currency) !== $currency) {
                throw new UnresolvedFinancialEffect('historical_refund_association_conflict');
            }

            if ($refund->status !== 'refunded') {
                $refund->update(['status' => 'refunded']);
            }

            return $refund->setRelation('booking', $charge->booking);
        }

        $unknownLegacyCredit = Payment::where('booking_id', $charge->booking_id)->where('type', 'refund')
            ->whereIn('stripe_payment_intent_id', [$charge->stripe_payment_intent_id, $charge->stripe_payment_intent_id . '_refund'])
            ->whereNull('stripe_refund_id')
            ->where(function ($query): void {
                $query->where('status', 'refunded')->orWhereExists(function ($ledger): void {
                    $ledger->from('financial_ledger_entries')->whereColumn('financial_ledger_entries.payment_id', 'payments.id')
                        ->where('financial_ledger_entries.entry_type', 'credit');
                });
            })->exists();
        if ($unknownLegacyCredit) {
            throw new UnresolvedFinancialEffect('historical_refund_identity_missing');
        }

        return Payment::create([
            'booking_id' => $charge->booking_id,
            'stripe_payment_intent_id' => $charge->stripe_payment_intent_id,
            'stripe_refund_id' => $facts->id,
            'type' => 'refund',
            'amount' => $facts->amount,
            'currency' => $currency,
            'status' => 'refunded',
        ])->setRelation('booking', $charge->booking);
    }

    private function recordVerifiedEntry(Payment $payment, string $type, int $amount, string $currency): FinancialLedgerEntry
    {
        $description = ($type === 'debit' ? 'Payment captured for booking ' : 'Refund issued for booking ') . $payment->booking->reference;
        $prior = FinancialLedgerEntry::where('payment_id', $payment->id)->where('entry_type', $type)
            ->where('actor', 'system')->where('description', $description)->limit(2)->get();

        if ($prior->isNotEmpty()) {
            $entry = $prior->first();
            if ($prior->count() !== 1 || $entry->booking_id !== $payment->booking_id
                || $entry->amount !== $amount || strtoupper($entry->currency) !== $currency) {
                throw new UnresolvedFinancialEffect('historical_ledger_association_conflict');
            }

            return $entry;
        }

        return FinancialLedgerEntry::create([
            'payment_id' => $payment->id,
            'booking_id' => $payment->booking_id,
            'entry_type' => $type,
            'amount' => $amount,
            'currency' => $currency,
            'actor' => 'system',
            'description' => $description,
        ]);
    }
}
