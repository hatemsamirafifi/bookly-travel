<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\BookingNotificationIntents;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Events\RefundCompleted;
use App\Domains\Payment\Models\FinancialEffect;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\RefundCommand;
use App\Domains\Payment\Services\LedgerService;
use App\Domains\Payment\Services\StripeFinancialEvidence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

class ProcessRefundAction
{
    // The provider can discard an idempotency entry after 24 hours.
    private const REPLAY_HOURS = 23;

    private const PENDING_REFUND_STATES = ['pending', 'requires_action'];

    private const REFUND_STATES = ['pending', 'requires_action', 'succeeded', 'failed', 'canceled'];

    public function __construct(
        private readonly PaymentRecoveryGateway $gateway,
        private readonly LedgerService $ledger,
        private readonly BookingNotificationIntents $notifications,
    ) {}

    public function requestForCapture(Payment $chargePayment, ChargeFacts $facts): void
    {
        DB::transaction(function () use ($chargePayment, $facts): void {
            $booking = Booking::query()->lockForUpdate()->findOrFail($chargePayment->booking_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($chargePayment->id);
            $effect = $this->findCharge($facts->id, $facts->account, $facts->livemode);

            if (! $effect || $effect->booking_id !== $booking->id || $effect->payment_id !== $payment->id
                || $effect->amount !== $facts->amount || $effect->currency !== strtoupper($facts->currency)
                || $payment->stripe_payment_intent_id !== $facts->paymentIntentId) {
                throw new LogicException('Refund obligation requires a matching verified capture.');
            }

            $this->recordCaptureCommand($booking, $payment, $effect);
        });
    }

    public function recordCancellationRefund(Booking $booking): void
    {
        DB::transaction(function () use ($booking): void {
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            if ($locked->status !== Booking::STATUS_CANCELLED) {
                throw new LogicException('Cancellation refund requires a cancelled booking.');
            }

            $winningEffectId = $locked->getAttribute('confirmed_charge_effect_id');
            if ($winningEffectId !== null) {
                $effect = FinancialEffect::query()->where('type', FinancialEffect::TYPE_CHARGE)
                    ->where('booking_id', $locked->id)->findOrFail($winningEffectId);
                $payment = Payment::query()->where('booking_id', $locked->id)
                    ->lockForUpdate()->findOrFail($effect->payment_id);
                $this->recordCaptureCommand($locked, $payment, $effect);

                return;
            }

            RefundCommand::query()->firstOrCreate(['command_key' => 'booking:' . $locked->id], [
                'booking_id' => $locked->id,
                'next_attempt_at' => now(),
            ]);
        });
    }

    public function execute(Booking $booking): void
    {
        DB::afterCommit(function () use ($booking): void {
            $this->runDueCommands(10, $booking->id);
        });
    }

    public function recoverPending(int $limit = 100): int
    {
        $limit = max(0, min($limit, 100));
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->recoverCommittedCommands($limit));

            return 0;
        }

        return $this->recoverCommittedCommands($limit);
    }

    private function recoverCommittedCommands(int $limit): int
    {
        $this->discoverLegacyCommands($limit);

        return $this->runDueCommands($limit);
    }

    public function reconcileRefund(RefundFacts $facts): bool
    {
        $charge = $this->findCharge($facts->chargeId, $facts->account, $facts->livemode);
        if (! $charge) {
            return false;
        }

        return DB::transaction(function () use ($charge, $facts): bool {
            $booking = Booking::query()->lockForUpdate()->findOrFail($charge->booking_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($charge->payment_id);
            $capture = $this->captureFacts($charge, $payment);
            if (! $this->matchesRefund($capture, $facts) || ! $this->observeRefund($charge, $facts)) {
                return false;
            }

            if ($facts->status === 'succeeded') {
                $effect = $this->ledger->recordVerifiedRefund($payment, $facts);
                if ($effect->wasRecentlyCreated) {
                    $refund = Payment::query()->findOrFail($effect->payment_id);
                    DB::afterCommit(fn () => event(new RefundCompleted($refund, $booking)));
                }
                if ($this->verifiedRefundedAmount($charge) === $charge->amount) {
                    RefundCommand::query()->where('charge_effect_id', $charge->id)
                        ->where('status', '!=', RefundCommand::STATUS_COMPLETE)
                        ->update($this->completeAttributes('verified_balance_returned'));
                }
            }

            return true;
        });
    }

    private function observeRefund(FinancialEffect $charge, RefundFacts $facts): bool
    {
        $identity = ['charge_effect_id' => $charge->id, 'provider_refund_id' => $facts->id];
        $observation = DB::table('refund_observations')->where($identity)->first();
        if ($observation && (int) $observation->amount !== $facts->amount) {
            return false;
        }

        // A late pending event cannot reopen a refund already observed as terminal.
        if (! $observation || $facts->status === 'succeeded' || in_array($observation->status, self::PENDING_REFUND_STATES, true)) {
            DB::table('refund_observations')->updateOrInsert($identity, ['amount' => $facts->amount, 'status' => $facts->status]);
        }

        return true;
    }

    private function recordCaptureCommand(Booking $booking, Payment $payment, FinancialEffect $effect): void
    {
        // Earlier releases persisted this row before submitting by PaymentIntent.
        // The old key, scope, omitted amount and destination flags must be reused.
        $legacy = Payment::query()->where('booking_id', $booking->id)
            ->where('stripe_payment_intent_id', $payment->stripe_payment_intent_id)
            ->where('type', 'refund')->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('provider_effects')->whereColumn('provider_effects.payment_id', 'payments.id');
            })->oldest('id')->first();
        $now = now();
        $pendingUntil = $legacy?->status === 'pending' ? $legacy->updated_at?->copy()->addMinutes(5) : null;
        $destination = ! empty($payment->metadata['destination_account_id']);

        RefundCommand::query()->firstOrCreate(['command_key' => 'charge:' . $effect->id], [
            'booking_id' => $booking->id,
            'charge_effect_id' => $effect->id,
            'idempotency_key' => $legacy
                ? 'refund_' . $booking->reference
                : 'refund_charge_' . hash('sha256', json_encode([$effect->provider_account, $effect->livemode, $effect->provider_id], JSON_THROW_ON_ERROR)),
            'legacy_intent_request' => $legacy !== null,
            'reverse_transfer' => $destination,
            'refund_application_fee' => $destination && (int) ($payment->metadata['application_fee_amount'] ?? 0) > 0,
            'first_attempted_at' => $legacy?->created_at,
            'provider_refund_id' => $legacy?->stripe_refund_id,
            'next_attempt_at' => $pendingUntil !== null && $pendingUntil->gt($now) ? $pendingUntil : $now,
        ]);
    }

    private function discoverLegacyCommands(int $limit): void
    {
        $bookingIds = Payment::query()->where('type', 'refund')->whereIn('status', ['pending', 'failed'])
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('bookings')->whereColumn('bookings.id', 'payments.booking_id')
                    ->where('bookings.status', Booking::STATUS_CANCELLED);
            })->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('refund_commands')->whereColumn('refund_commands.booking_id', 'payments.booking_id');
            })->distinct()->orderBy('booking_id')->limit($limit)->pluck('booking_id');

        foreach (Booking::query()->whereIn('id', $bookingIds)->get() as $booking) {
            try {
                $this->recordCancellationRefund($booking);
            } catch (Throwable) {
                $this->notifications->recordAdministratorAlert('legacy_refund_discovery_failed', 'booking', $booking->id);
            }
        }
    }

    private function runDueCommands(int $limit, ?int $bookingId = null): int
    {
        $handled = 0;
        while ($handled < $limit && ($command = $this->claimDueCommand($bookingId))) {
            try {
                if ($command->charge_effect_id === null) {
                    $this->resolveLegacyCancellation($command);
                } else {
                    $this->settleCapture($command);
                }
            } catch (Throwable) {
                $this->defer($command, 'refund_reconciliation_error', alert: true);
            }
            $handled++;
        }

        return $handled;
    }

    private function claimDueCommand(?int $bookingId): ?RefundCommand
    {
        return DB::transaction(function () use ($bookingId): ?RefundCommand {
            $command = RefundCommand::query()
                ->whereIn('status', [RefundCommand::STATUS_PENDING, RefundCommand::STATUS_UNRESOLVED])
                ->where('next_attempt_at', '<=', now())
                ->where(fn ($query) => $query->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now()))
                ->when($bookingId !== null, fn ($query) => $query->where('booking_id', $bookingId))
                ->orderBy('next_attempt_at')->orderBy('id')->lock('for update skip locked')->first();
            if ($command) {
                $command->update([
                    'lease_token' => Str::uuid()->toString(),
                    'lease_expires_at' => now()->addMinutes(5),
                    'attempts' => $command->attempts + 1,
                ]);
            }

            return $command;
        });
    }

    private function resolveLegacyCancellation(RefundCommand $command): void
    {
        $booking = Booking::query()->findOrFail($command->booking_id);
        $candidate = $this->legacyWinningPayment($booking);
        if ($candidate === null) {
            $this->defer($command, 'legacy_capture_unverified', alert: true);

            return;
        }

        $account = $candidate->metadata['provider_account'] ?? 'platform';
        $livemode = $candidate->metadata['livemode'] ?? ResolveVerifiedChargePayment::configuredLivemode();
        if (! StripeFinancialEvidence::scope(['account' => $account, 'livemode' => $livemode])) {
            $this->defer($command, 'legacy_capture_scope_unresolved', alert: true);

            return;
        }
        $facts = $this->gateway->retrieveCaptureForIntent($candidate->stripe_payment_intent_id, $account, $livemode);
        if (! $facts || $facts->paymentIntentId !== $candidate->stripe_payment_intent_id
            || $facts->account !== $account || $facts->livemode !== $livemode
            || $facts->amount !== $booking->total_price || strtoupper($facts->currency) !== strtoupper($booking->currency)) {
            $this->defer($command, 'legacy_capture_unverified', alert: true);

            return;
        }

        DB::transaction(function () use ($command, $candidate, $facts): void {
            $locked = Booking::query()->lockForUpdate()->findOrFail($command->booking_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($candidate->id);
            if ($this->legacyWinningPayment($locked)?->id !== $payment->id
                || ! $this->ownedCommand($command)->lockForUpdate()->exists()) {
                return;
            }

            $existingWinner = $locked->getAttribute('confirmed_charge_effect_id');
            $effect = $this->ledger->recordVerifiedCharge($payment, $facts);
            if ($existingWinner !== null && (int) $existingWinner !== $effect->id) {
                $this->defer($command, 'legacy_capture_conflicts_with_winner', alert: true);

                return;
            }
            if ($existingWinner === null) {
                $locked->forceFill(['confirmed_charge_effect_id' => $effect->id])->save();
            }
            $this->recordCaptureCommand($locked, $payment, $effect);
            $this->ownedCommand($command)->update($this->completeAttributes('verified_capture_handoff'));
        });
    }

    private function legacyWinningPayment(Booking $booking): ?Payment
    {
        if ($booking->status !== Booking::STATUS_CANCELLED || $booking->payment_confirmed_at === null) {
            return null;
        }

        // The previous completion listener recorded one debit under the same booking lock.
        $candidates = Payment::query()->where('booking_id', $booking->id)->where('type', 'charge')
            ->whereIn('status', ['succeeded', 'refunded'])
            ->where('amount', $booking->total_price)->where('currency', $booking->currency)
            ->when($booking->stripe_payment_intent_id !== null,
                fn ($query) => $query->where('stripe_payment_intent_id', $booking->stripe_payment_intent_id))
            ->whereExists(function ($query) use ($booking): void {
                $query->selectRaw('1')->from('financial_ledger_entries')
                    ->whereColumn('financial_ledger_entries.payment_id', 'payments.id')
                    ->whereColumn('financial_ledger_entries.booking_id', 'payments.booking_id')
                    ->whereColumn('financial_ledger_entries.amount', 'payments.amount')
                    ->whereColumn('financial_ledger_entries.currency', 'payments.currency')
                    ->where('financial_ledger_entries.entry_type', 'debit')
                    ->where('financial_ledger_entries.created_at', '<=', $booking->payment_confirmed_at)
                    ->when($booking->stripe_payment_intent_id === null,
                        fn ($entries) => $entries->whereNotExists(fn ($effects) => $effects->from('provider_effects')
                            ->whereColumn('ledger_entry_id', 'financial_ledger_entries.id')));
            })->limit(2)->get();

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    private function settleCapture(RefundCommand $command): void
    {
        $charge = FinancialEffect::query()->where('type', FinancialEffect::TYPE_CHARGE)->findOrFail($command->charge_effect_id);
        $payment = Payment::query()->findOrFail($charge->payment_id);
        $capture = $this->captureFacts($charge, $payment);
        if ($this->verifiedRefundedAmount($charge) === $capture->amount) {
            $this->ownedCommand($command)->update($this->completeAttributes('verified_balance_returned'));

            return;
        }

        $refunds = $this->gateway->refundsForCharge($capture->id, $capture->account, $capture->livemode);
        $listed = [];
        foreach ($refunds as $refund) {
            if (! $this->matchesRefund($capture, $refund) || isset($listed[$refund->id])) {
                $this->defer($command, 'refund_list_unverified', alert: true);

                return;
            }
            $listed[$refund->id] = $refund;
        }

        foreach ($listed as $refund) {
            if (! $this->reconcileRefund($refund)) {
                $this->defer($command, 'refund_capture_unverified', alert: true);

                return;
            }
        }

        $remaining = $capture->amount - $this->verifiedRefundedAmount($charge);
        if ($remaining === 0) {
            $this->ownedCommand($command)->update($this->completeAttributes('verified_balance_returned'));

            return;
        }

        $recorded = FinancialEffect::query()->where('charge_effect_id', $charge->id)->pluck('provider_id');
        if ($recorded->contains(fn (string $id): bool => ($listed[$id]->status ?? null) !== 'succeeded')) {
            $this->defer($command, 'refund_list_incomplete', alert: true);

            return;
        }
        if ($this->hasPendingRefund($charge)) {
            $this->defer($command, 'provider_refund_pending');

            return;
        }
        if ($command->provider_refund_id !== null) {
            $this->defer($command, 'prior_refund_unresolved', alert: true);

            return;
        }

        $request = $this->prepareRequest($command, $charge, $remaining);
        if ($request) {
            $this->sendRefund($request, $capture, $remaining);
        }
    }

    private function prepareRequest(RefundCommand $command, FinancialEffect $charge, int $remaining): ?RefundCommand
    {
        return DB::transaction(function () use ($command, $charge, $remaining): ?RefundCommand {
            Booking::query()->lockForUpdate()->findOrFail($charge->booking_id);
            $locked = $this->ownedCommand($command)->lockForUpdate()->first();
            if (! $locked || $locked->idempotency_key === null) {
                return null;
            }

            if ($locked->first_attempted_at?->lte(now()->subHours(self::REPLAY_HOURS))) {
                $this->defer($command, 'refund_replay_window_elapsed', alert: true);

                return null;
            }
            if ($remaining <= 0 || ($locked->requested_amount !== null && $locked->requested_amount !== $remaining)) {
                $this->defer($command, 'frozen_refund_balance_changed', alert: true);

                return null;
            }
            if ($charge->amount - $this->verifiedRefundedAmount($charge) !== $remaining || $this->hasPendingRefund($charge)) {
                $this->defer($command, 'verify_refund_balance');

                return null;
            }

            $locked->update([
                'requested_amount' => $locked->legacy_intent_request ? null : ($locked->requested_amount ?? $remaining),
                'first_attempted_at' => $locked->first_attempted_at ?? now(),
            ]);

            return $locked;
        });
    }

    private function sendRefund(RefundCommand $command, ChargeFacts $capture, int $remaining): void
    {
        $key = $command->idempotency_key;
        if ($key === null) {
            throw new LogicException('Refund request requires its frozen idempotency key.');
        }

        $facts = $this->gateway->requestRefund(
            $capture,
            $key,
            $command->requested_amount,
            $command->reverse_transfer,
            $command->refund_application_fee,
            $command->legacy_intent_request,
        );

        if (! $this->matchesRefund($capture, $facts) || $facts->amount !== ($command->requested_amount ?? $remaining)) {
            $this->defer($command, 'refund_response_unverified', alert: true);

            return;
        }

        $this->ownedCommand($command)->update(['provider_refund_id' => $facts->id]);
        if (! $this->reconcileRefund($facts)) {
            $this->defer($command, 'refund_capture_unverified', alert: true);

            return;
        }

        $failed = in_array($facts->status, ['failed', 'canceled'], true);
        $this->defer($command, $failed ? 'provider_refund_failed' : 'verify_refund_balance', alert: $failed);
    }

    private function findCharge(string $id, string $account, bool $livemode): ?FinancialEffect
    {
        return FinancialEffect::query()->where('type', FinancialEffect::TYPE_CHARGE)
            ->where('provider_id', $id)->where('provider_account', $account)->where('livemode', $livemode)->first();
    }

    private function captureFacts(FinancialEffect $effect, Payment $payment): ChargeFacts
    {
        return new ChargeFacts(
            $effect->provider_id,
            $payment->stripe_payment_intent_id,
            $effect->amount,
            $effect->currency,
            $effect->provider_account,
            $effect->livemode,
        );
    }

    private function matchesRefund(ChargeFacts $capture, RefundFacts $facts): bool
    {
        return $facts->id !== ''
            && $facts->chargeId === $capture->id
            && $facts->account === $capture->account
            && $facts->livemode === $capture->livemode
            && ($facts->paymentIntentId === null || $facts->paymentIntentId === $capture->paymentIntentId)
            && strtoupper($facts->currency) === strtoupper($capture->currency)
            && $facts->amount > 0 && $facts->amount <= $capture->amount
            && in_array($facts->status, self::REFUND_STATES, true);
    }

    private function verifiedRefundedAmount(FinancialEffect $charge): int
    {
        return (int) FinancialEffect::query()->where('charge_effect_id', $charge->id)->sum('amount');
    }

    private function hasPendingRefund(FinancialEffect $charge): bool
    {
        return DB::table('refund_observations')->where('charge_effect_id', $charge->id)
            ->whereIn('status', self::PENDING_REFUND_STATES)->exists();
    }

    /** @return Builder<RefundCommand> */
    private function ownedCommand(RefundCommand $command): Builder
    {
        return RefundCommand::query()->whereKey($command->id)->where('lease_token', $command->lease_token)
            ->where('lease_expires_at', '>', now())->where('status', '!=', RefundCommand::STATUS_COMPLETE);
    }

    private function completeAttributes(string $result): array
    {
        return [
            'status' => RefundCommand::STATUS_COMPLETE,
            'last_result' => $result,
            'lease_token' => null,
            'lease_expires_at' => null,
        ];
    }

    private function defer(RefundCommand $command, string $reason, bool $alert = false): void
    {
        DB::transaction(function () use ($command, $reason, $alert): void {
            $delay = min(60, 2 ** min($command->attempts, 6));
            $updated = $this->ownedCommand($command)->update([
                'status' => $alert ? RefundCommand::STATUS_UNRESOLVED : RefundCommand::STATUS_PENDING,
                'last_result' => $reason,
                'next_attempt_at' => now()->addMinutes($delay),
                'lease_token' => null,
                'lease_expires_at' => null,
            ]);

            if ($updated && $alert) {
                $this->notifications->recordAdministratorAlert($reason, 'refund_command', $command->id);
            }
        });
    }
}
