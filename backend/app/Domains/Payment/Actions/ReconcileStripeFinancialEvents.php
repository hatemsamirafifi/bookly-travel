<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Booking\Services\BookingNotificationIntents;
use App\Domains\Payment\Actions\WebhookHandlers\HandleRefunded;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Exceptions\UnresolvedFinancialEffect;
use App\Domains\Payment\Listeners\ConfirmBookingOnPayment;
use App\Domains\Payment\Models\FinancialEffect;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Services\StripeFinancialEvidence as Evidence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ReconcileStripeFinancialEvents
{
    private const LOCAL_CAPTURE = 'local.capture.recovery';

    public const CLASS_PERMANENT_DATA = 'permanent_data';

    public const CLASS_ASSOCIATION_MISMATCH = 'association_mismatch';

    public const CLASS_PROVIDER_EVIDENCE = 'provider_evidence';

    public const CLASS_TRANSIENT = 'transient';

    /** @var array<string, array{class: string, max_attempts: int}> */
    private const RETRY_POLICIES = [
        'provider_scope_unresolved' => ['class' => self::CLASS_PERMANENT_DATA, 'max_attempts' => 1],
        'invoice_identity_unresolved' => ['class' => self::CLASS_PERMANENT_DATA, 'max_attempts' => 1],
        'capture_payment_unresolved' => ['class' => self::CLASS_ASSOCIATION_MISMATCH, 'max_attempts' => 3],
        'booking_disposition_unresolved' => ['class' => self::CLASS_ASSOCIATION_MISMATCH, 'max_attempts' => 3],
        'refund_charge_unresolved' => ['class' => self::CLASS_ASSOCIATION_MISMATCH, 'max_attempts' => 3],
        'refund_association_unresolved' => ['class' => self::CLASS_ASSOCIATION_MISMATCH, 'max_attempts' => 3],
        'effect_association_unresolved' => ['class' => self::CLASS_ASSOCIATION_MISMATCH, 'max_attempts' => 3],
        'capture_facts_unavailable' => ['class' => self::CLASS_PROVIDER_EVIDENCE, 'max_attempts' => 5],
        'invoice_capture_unresolved' => ['class' => self::CLASS_PROVIDER_EVIDENCE, 'max_attempts' => 5],
        'refund_facts_unavailable' => ['class' => self::CLASS_PROVIDER_EVIDENCE, 'max_attempts' => 5],
        'refund_pending' => ['class' => self::CLASS_TRANSIENT, 'max_attempts' => 12],
        'processing_interrupted' => ['class' => self::CLASS_TRANSIENT, 'max_attempts' => 12],
    ];

    public function __construct(
        private readonly PaymentRecoveryGateway $gateway,
        private readonly ResolveVerifiedChargePayment $payments,
        private readonly ConfirmBookingOnPayment $confirmation,
        private readonly HandleRefunded $refunds,
        private readonly BookingNotificationIntents $notifications,
        private readonly ?GovernanceAuditService $audit = null,
    ) {}

    /**
     * Bounded retry budget classified by unresolved failure reason.
     *
     * Unrecognized reasons fail closed into association_mismatch (3 attempts).
     *
     * @return array{class: string, max_attempts: int}
     */
    public static function retryPolicyFor(string $reason): array
    {
        return self::RETRY_POLICIES[$reason] ?? [
            'class' => self::CLASS_ASSOCIATION_MISMATCH,
            'max_attempts' => 3,
        ];
    }

    public function recoverPending(int $limit = 100): int
    {
        $this->discoverOrphanPayments($limit);
        $ids = $this->due()->orderByRaw('COALESCE(reconcile_due_at, created_at)')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $this->process($id);
        }

        return $ids->count();
    }

    public function process(int $id): void
    {
        $event = DB::transaction(function () use ($id): ?StripeWebhookEvent {
            $event = $this->due()->whereKey($id)->lockForUpdate()->first();
            if ($event === null) {
                return null;
            }
            $event->update([
                'lease_token' => (string) Str::uuid(),
                'lease_expires_at' => now()->addMinutes(5),
                'reconcile_attempts' => $event->reconcile_attempts + 1,
            ]);

            return $event;
        });
        if ($event === null) {
            return;
        }

        try {
            $reason = $this->reconcile($event);
        } catch (UnresolvedFinancialEffect) {
            $reason = 'effect_association_unresolved';
        } catch (\Throwable $error) {
            Log::warning('Financial inbox work will retry', ['inbox_id' => $event->id, 'error_class' => $error::class]);
            $reason = 'processing_interrupted';
        }

        DB::transaction(function () use ($event, $reason): void {
            $updates = ['lease_token' => null, 'lease_expires_at' => null, 'unresolved_reason' => $reason];

            if ($reason === null) {
                $updates += [
                    'processing_status' => StripeWebhookEvent::STATUS_PROCESSED,
                    'processed_at' => $event->processed_at ?? now(),
                    'reconciled_at' => now(),
                    'reconcile_due_at' => null,
                    'quarantined_at' => null,
                    'quarantine_reason' => null,
                    'quarantine_class' => null,
                ];
                StripeWebhookEvent::query()->whereKey($event->id)->where('lease_token', $event->lease_token)->update($updates);

                return;
            }

            $effectiveAttempts = max(1, $event->reconcile_attempts - $event->quarantine_attempt_floor);
            $policy = self::retryPolicyFor($reason);

            if ($effectiveAttempts >= $policy['max_attempts']) {
                $beforeState = [
                    'processing_status' => $event->processing_status,
                    'unresolved_reason' => $event->unresolved_reason,
                    'reconcile_attempts' => $event->reconcile_attempts,
                    'quarantined_at' => $event->quarantined_at?->toIso8601String(),
                    'quarantine_reason' => $event->quarantine_reason,
                    'quarantine_class' => $event->quarantine_class,
                ];
                $quarantinedAt = now();
                $updates += [
                    'processing_status' => StripeWebhookEvent::STATUS_QUARANTINED,
                    'reconcile_due_at' => null,
                    'quarantined_at' => $quarantinedAt,
                    'quarantine_reason' => $reason,
                    'quarantine_class' => $policy['class'],
                ];
                $updated = StripeWebhookEvent::query()->whereKey($event->id)->where('lease_token', $event->lease_token)->update($updates);

                if ($updated) {
                    $afterState = [
                        'processing_status' => StripeWebhookEvent::STATUS_QUARANTINED,
                        'unresolved_reason' => $reason,
                        'reconcile_attempts' => $event->reconcile_attempts,
                        'quarantined_at' => $quarantinedAt->toIso8601String(),
                        'quarantine_reason' => $reason,
                        'quarantine_class' => $policy['class'],
                    ];
                    $this->notifications->recordAdministratorAlert($reason, 'stripe_inbox', $event->id);
                    $this->notifications->recordAdministratorAlert('recovery_quarantined', 'stripe_inbox', $event->id);
                    ($this->audit ?? app(GovernanceAuditService::class))->logSystem(
                        'financial_recovery.quarantined',
                        $event,
                        $beforeState,
                        $afterState,
                        [
                            'reason' => $reason,
                            'failure_class' => $policy['class'],
                            'reconcile_attempts' => $event->reconcile_attempts,
                            'effective_attempts' => $effectiveAttempts,
                            'max_attempts' => $policy['max_attempts'],
                        ],
                    );
                }

                return;
            }

            $updates += [
                'processing_status' => StripeWebhookEvent::STATUS_UNRESOLVED,
                'reconcile_due_at' => now()->addMinutes(min(360, 2 ** min(8, $effectiveAttempts))),
            ];
            $updated = StripeWebhookEvent::query()->whereKey($event->id)->where('lease_token', $event->lease_token)->update($updates);
            if ($updated && ($reason !== 'refund_pending' || $effectiveAttempts >= 3)) {
                $this->notifications->recordAdministratorAlert($reason, 'stripe_inbox', $event->id);
            }
        });
    }

    /** @return Builder<StripeWebhookEvent> */
    private function due(): Builder
    {
        return StripeWebhookEvent::query()
            ->whereIn('event_type', [...Evidence::EVENT_TYPES, self::LOCAL_CAPTURE])
            ->whereNull('reconciled_at')
            ->whereNull('quarantined_at')
            ->where('processing_status', '!=', StripeWebhookEvent::STATUS_QUARANTINED)
            ->where(fn (Builder $rows) => $rows->whereNull('reconcile_due_at')->orWhere('reconcile_due_at', '<=', now()))
            ->where(fn (Builder $rows) => $rows->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now()));
    }

    private function reconcile(StripeWebhookEvent $event): ?string
    {
        $facts = $event->financial_facts ?? $this->legacyFacts($event);
        if (! Evidence::scope($facts)) {
            return 'provider_scope_unresolved';
        }

        return match ($event->event_type) {
            'charge.refunded' => $this->reconcileChargeRefunds($facts),
            'refund.created', 'refund.updated', 'refund.failed', 'charge.refund.updated' => $this->reconcileRefundEvent($facts),
            'invoice.paid' => $this->reconcileInvoice($facts),
            self::LOCAL_CAPTURE => $this->reconcileLocalPayment($facts),
            default => $this->reconcileCharge($event->event_type, $facts),
        };
    }

    private function legacyFacts(StripeWebhookEvent $event): array
    {
        $payload = $event->raw_payload;
        if (! is_string($payload) || ! hash_equals($event->payload_hash, hash('sha256', $payload))) {
            return [];
        }
        $raw = json_decode($payload, true);

        return is_array($raw) && ($raw['id'] ?? null) === $event->stripe_event_id && ($raw['type'] ?? null) === $event->event_type
            ? Evidence::fromEvent($raw) : [];
    }

    private function reconcileCharge(string $type, array $facts): ?string
    {
        $capture = Evidence::signedCapture($type, $facts);
        if ($capture === null) {
            if ($type === 'payment_intent.succeeded' && ($id = Evidence::id($facts['id'] ?? null, 'pi_')) !== null) {
                $capture = $this->gateway->retrieveCaptureForIntent($id, $facts['account'], $facts['livemode']);
            } elseif ($type === 'charge.succeeded' && ($id = Evidence::id($facts['id'] ?? null, 'ch_')) !== null) {
                $capture = $this->gateway->retrieveCharge($id, $facts['account'], $facts['livemode']);
            }
        }

        return $this->applyCapture($capture);
    }

    private function reconcileInvoice(array $facts): ?string
    {
        $id = Evidence::id($facts['id'] ?? null, 'in_');
        if ($id === null) {
            return 'invoice_identity_unresolved';
        }
        if (($facts['paid_out_of_band'] ?? null) === true || ($facts['amount_paid'] ?? null) === 0) {
            return null;
        }
        $capture = $this->gateway->retrieveCaptureForInvoice($id, $facts['account'], $facts['livemode']);

        return $capture?->invoiceId === $id ? $this->applyCapture($capture) : 'invoice_capture_unresolved';
    }

    private function applyCapture(?ChargeFacts $capture): ?string
    {
        if ($capture === null) {
            return 'capture_facts_unavailable';
        }
        $payment = $this->payments->execute($capture);
        if ($payment === null) {
            return 'capture_payment_unresolved';
        }

        return $this->confirmation->confirmVerifiedCapture($payment, $capture) ? null : 'booking_disposition_unresolved';
    }

    private function reconcileChargeRefunds(array $facts): ?string
    {
        $chargeId = Evidence::id($facts['id'] ?? null, 'ch_');
        if ($chargeId === null) {
            return 'refund_charge_unresolved';
        }
        $refunds = $this->gateway->refundsForCharge($chargeId, $facts['account'], $facts['livemode']);
        if ($refunds === []) {
            return 'refund_facts_unavailable';
        }
        $reason = null;
        foreach ($refunds as $refund) {
            $result = $this->applyRefund($refund);
            $reason ??= $result;
        }

        return $reason;
    }

    private function reconcileRefundEvent(array $facts): ?string
    {
        $refund = Evidence::signedRefund($facts);
        if ($refund === null || in_array($refund->status, ['pending', 'requires_action'], true)) {
            $chargeId = Evidence::id($facts['charge'] ?? null, 'ch_');
            $refundId = Evidence::id($facts['id'] ?? null, 're_');
            if ($chargeId !== null && $refundId !== null) {
                foreach ($this->gateway->refundsForCharge($chargeId, $facts['account'], $facts['livemode']) as $current) {
                    if ($current->id === $refundId) {
                        $refund = $current;
                        break;
                    }
                }
            }
        }

        return $refund === null ? 'refund_facts_unavailable' : $this->applyRefund($refund);
    }

    private function applyRefund(RefundFacts $refund): ?string
    {
        if (in_array($refund->status, ['failed', 'canceled'], true)) {
            return null;
        }
        if ($refund->status !== 'succeeded') {
            return 'refund_pending';
        }
        if (FinancialEffect::query()->where([
            'provider_id' => $refund->chargeId, 'provider_account' => $refund->account,
            'livemode' => $refund->livemode, 'type' => FinancialEffect::TYPE_CHARGE,
        ])->exists()) {
            return $this->refunds->reconcile($refund) ? null : 'refund_association_unresolved';
        }

        $capture = $this->gateway->retrieveCharge($refund->chargeId, $refund->account, $refund->livemode);
        $payment = $capture !== null ? $this->payments->execute($capture) : null;
        if ($capture === null || $payment === null) {
            return 'refund_charge_unresolved';
        }

        return DB::transaction(function () use ($payment, $capture, $refund): ?string {
            $disposed = $this->confirmation->confirmVerifiedCapture($payment, $capture, canFulfill: false);
            $credited = $this->refunds->reconcile($refund);

            return $disposed && $credited ? null : 'refund_association_unresolved';
        });
    }

    private function discoverOrphanPayments(int $limit): void
    {
        $payments = Payment::query()->where('type', 'charge')->where(function ($rows): void {
            $rows->whereIn('status', ['succeeded', 'refunded', 'disputed'])->orWhereExists(function ($refunds): void {
                $refunds->from('payments as related_refunds')->whereColumn('related_refunds.booking_id', 'payments.booking_id')
                    ->whereColumn('related_refunds.stripe_payment_intent_id', 'payments.stripe_payment_intent_id')
                    ->where('related_refunds.type', 'refund')->where('related_refunds.status', 'refunded');
            });
        })->where(function ($work): void {
            $work->whereNotExists(function ($effects): void {
                $effects->from('provider_effects')->whereColumn('provider_effects.payment_id', 'payments.id')->where('type', 'charge');
            })->orWhereExists(function ($bookings): void {
                $bookings->from('bookings')->whereColumn('bookings.id', 'payments.booking_id')
                    ->where('status', 'pending_payment')->whereNull('confirmed_charge_effect_id');
            });
        })->whereNotExists(function ($inbox): void {
            $inbox->from('stripe_webhook_events')->whereRaw("stripe_event_id = 'local-capture:' || payments.id");
        })->orderBy('id')->limit($limit)->get();

        foreach ($payments as $payment) {
            $facts = [
                'id' => $payment->stripe_payment_intent_id,
                'account' => $payment->metadata['provider_account'] ?? 'platform',
                'livemode' => $payment->metadata['livemode'] ?? ResolveVerifiedChargePayment::configuredLivemode(),
                'payment_id' => $payment->id,
            ];
            $json = json_encode($facts, JSON_THROW_ON_ERROR);
            StripeWebhookEvent::query()->insertOrIgnore([
                'stripe_event_id' => 'local-capture:' . $payment->id,
                'event_type' => self::LOCAL_CAPTURE,
                'payload_hash' => hash('sha256', $json),
                'financial_facts' => $json,
                'created_at' => now(),
            ]);
        }
    }

    private function reconcileLocalPayment(array $facts): ?string
    {
        $intentId = Evidence::id($facts['id'] ?? null, 'pi_');
        if ($intentId === null) {
            return 'capture_payment_unresolved';
        }
        $verified = FinancialEffect::query()->where('payment_id', $facts['payment_id'] ?? null)
            ->where('type', FinancialEffect::TYPE_CHARGE)->first();
        $capture = $verified !== null
            ? new ChargeFacts($verified->provider_id, $intentId, $verified->amount, $verified->currency, $verified->provider_account, $verified->livemode)
            : $this->gateway->retrieveCaptureForIntent($intentId, $facts['account'], $facts['livemode']);
        if ($capture === null) {
            return 'capture_facts_unavailable';
        }
        $payment = $this->payments->execute($capture);
        if ($payment === null || $payment->id !== ($facts['payment_id'] ?? null)) {
            return 'capture_payment_unresolved';
        }
        $hasLegacyRefund = Payment::query()->where('booking_id', $payment->booking_id)->where('type', 'refund')
            ->where('stripe_payment_intent_id', $intentId)->where('status', 'refunded')->exists();
        $refunds = $hasLegacyRefund
            ? $this->gateway->refundsForCharge($capture->id, $capture->account, $capture->livemode) : [];
        if ($hasLegacyRefund && $refunds === []) {
            return 'refund_facts_unavailable';
        }
        $canFulfill = ! collect($refunds)->contains(fn (RefundFacts $refund): bool => $refund->status === 'succeeded');

        return DB::transaction(function () use ($payment, $capture, $refunds, $canFulfill): ?string {
            $reason = $this->confirmation->confirmVerifiedCapture($payment, $capture, $canFulfill)
                ? null : 'booking_disposition_unresolved';
            foreach ($refunds as $refund) {
                $result = $this->applyRefund($refund);
                $reason ??= $result;
            }

            return $reason;
        });
    }
}
