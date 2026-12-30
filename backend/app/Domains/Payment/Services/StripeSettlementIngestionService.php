<?php

namespace App\Domains\Payment\Services;

use App\Domains\Partner\Models\Partner;
use App\Domains\Payment\Actions\ResolveVerifiedChargePayment;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\FinancialEffect;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\StripeSettlementObject;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Support\CurrencyPrecision;
use App\Domains\Payment\Support\FinanceAuditActions;
use App\Domains\Payment\Support\FinanceAuditWriter;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Stripe\Event;

/**
 * Monotonic, idempotent Stripe settlement object ingestion and 4-stage ledger
 * poster (Spec 028, F3).
 *
 * Strictly separates:
 *   1. Customer Charge       (provider_effects / financial_ledger_entries)
 *   2. Supplier Obligation   (supplier_earning_ledger_entries from snapshot)
 *   3. Stripe Transfer       (tr_ / trr_ -> transferred_to_connect bucket)
 *   4. Bank Payout           (po_ -> settled_bank_payout bucket)
 *
 * Zero live Stripe calls; zero mutation of pre-Phase-F / canonical 8|8 rows.
 */
final class StripeSettlementIngestionService
{
    /** @var list<string> */
    public const EVENT_TYPES = [
        'transfer.created',
        'transfer.updated',
        'transfer.reversed',
        'application_fee.created',
        'application_fee.refunded',
        'payout.created',
        'payout.updated',
        'payout.paid',
        'payout.failed',
        'payout.canceled',
        'payout.reconciliation_completed',
        'charge.dispute.created',
        'charge.dispute.updated',
        'charge.dispute.funds_withdrawn',
        'charge.dispute.funds_reinstated',
        'charge.dispute.closed',
    ];

    /** @var array<string, array<string, int>> */
    private const STATUS_RANKS = [
        StripeSettlementObject::TYPE_TRANSFER => [
            'created' => 10,
            'succeeded' => 10,
            'paid' => 10,
            'partially_reversed' => 20,
            'reversed' => 30,
        ],
        StripeSettlementObject::TYPE_TRANSFER_REVERSAL => [
            'succeeded' => 10,
        ],
        StripeSettlementObject::TYPE_APPLICATION_FEE => [
            'created' => 10,
            'succeeded' => 10,
            'partially_refunded' => 20,
            'refunded' => 30,
        ],
        StripeSettlementObject::TYPE_APPLICATION_FEE_REFUND => [
            'succeeded' => 10,
        ],
        StripeSettlementObject::TYPE_PAYOUT => [
            'pending' => 10,
            'in_transit' => 20,
            'paid' => 30,
            'failed' => 30,
            'canceled' => 30,
        ],
        StripeSettlementObject::TYPE_DISPUTE => [
            'warning_needs_response' => 10,
            'warning_under_review' => 15,
            'needs_response' => 20,
            'under_review' => 25,
            'warning_closed' => 30,
            'won' => 30,
            'lost' => 30,
        ],
    ];

    /** @var array<string, list<string>> */
    private const TERMINAL_STATUSES = [
        StripeSettlementObject::TYPE_TRANSFER => ['reversed'],
        StripeSettlementObject::TYPE_APPLICATION_FEE => ['refunded'],
        StripeSettlementObject::TYPE_PAYOUT => ['paid', 'failed', 'canceled'],
        StripeSettlementObject::TYPE_DISPUTE => ['warning_closed', 'won', 'lost'],
    ];

    public function __construct(
        private readonly FinancialReconciliationService $reconciliation,
        private readonly FinanceAuditWriter $auditWriter,
    ) {}

    public function ingestEvent(Event $event, string $eventId): void
    {
        $payload = $event->toArray();
        $eventType = (string) ($payload['type'] ?? '');
        if (! in_array($eventType, self::EVENT_TYPES, true)) {
            return;
        }

        $livemode = is_bool($payload['livemode'] ?? null)
            ? $payload['livemode']
            : ResolveVerifiedChargePayment::configuredLivemode();

        if ($livemode !== ResolveVerifiedChargePayment::configuredLivemode()) {
            return;
        }

        $eventAccount = isset($payload['account']) && is_string($payload['account']) && $payload['account'] !== ''
            ? $payload['account']
            : null;
        $providerAccount = $eventAccount ?? 'platform';

        $eventCreatedAt = isset($payload['created']) && is_int($payload['created']) && $payload['created'] > 0
            ? CarbonImmutable::createFromTimestampUTC($payload['created'])
            : CarbonImmutable::now('UTC');

        $object = is_array($payload['data']['object'] ?? null) ? $payload['data']['object'] : [];
        if ($object === []) {
            return;
        }

        match ($eventType) {
            'transfer.created', 'transfer.updated' => $this->ingestTransfer($object, $providerAccount, $livemode, $eventId, $eventCreatedAt),
            'transfer.reversed' => $this->ingestTransferReversed($object, $providerAccount, $livemode, $eventId, $eventCreatedAt),
            'application_fee.created' => $this->ingestApplicationFee($object, $providerAccount, $livemode, $eventId, $eventCreatedAt),
            'application_fee.refunded' => $this->ingestApplicationFeeRefunded($object, $providerAccount, $livemode, $eventId, $eventCreatedAt),
            'payout.created',
            'payout.updated',
            'payout.paid',
            'payout.failed',
            'payout.canceled',
            'payout.reconciliation_completed' => $this->ingestPayout($eventType, $object, $providerAccount, $livemode, $eventId, $eventCreatedAt),
            'charge.dispute.created',
            'charge.dispute.updated',
            'charge.dispute.funds_withdrawn',
            'charge.dispute.funds_reinstated',
            'charge.dispute.closed' => $this->ingestDispute($eventType, $object, $providerAccount, $livemode, $eventId, $eventCreatedAt),
        };
    }

    /** @param array<string, mixed> $object */
    private function ingestTransfer(
        array $object,
        string $providerAccount,
        bool $livemode,
        string $eventId,
        CarbonImmutable $eventCreatedAt,
    ): void {
        $providerId = $this->stringId($object['id'] ?? null, 'tr_');
        $amount = (int) ($object['amount'] ?? 0);
        $currency = CurrencyPrecision::normalize(is_string($object['currency'] ?? null) ? $object['currency'] : null);
        if ($providerId === null || $amount <= 0 || $currency === null) {
            return;
        }

        $partner = $this->resolvePartner($object['destination'] ?? null);
        $chargeEffect = $this->resolveChargeEffectFromSource($object['source_transaction'] ?? null, $providerAccount, $livemode);
        $snapshot = $chargeEffect !== null
            ? BookingCommissionSnapshot::query()->where('booking_id', $chargeEffect->booking_id)->first()
            : $this->resolveSnapshotFromMetadata($object['metadata'] ?? null);

        $status = (int) ($object['amount_reversed'] ?? 0) >= $amount
            ? 'reversed'
            : ((int) ($object['amount_reversed'] ?? 0) > 0 ? 'partially_reversed' : 'succeeded');

        $transfer = $this->upsertSettlementObject(
            providerAccount: $providerAccount,
            livemode: $livemode,
            objectType: StripeSettlementObject::TYPE_TRANSFER,
            providerId: $providerId,
            status: $status,
            amountMinor: $amount,
            currency: $currency,
            eventId: $eventId,
            eventCreatedAt: $eventCreatedAt,
            partnerId: $snapshot->partner_id ?? $partner?->id,
            bookingId: $snapshot->booking_id ?? $chargeEffect?->booking_id,
            chargeEffectId: $chargeEffect?->id,
            sanitizedFacts: array_filter([
                'destination' => is_string($object['destination'] ?? null) ? $object['destination'] : null,
                'source_transaction' => is_string($object['source_transaction'] ?? null) ? $object['source_transaction'] : null,
                'amount_reversed' => isset($object['amount_reversed']) ? (int) $object['amount_reversed'] : 0,
            ], static fn ($v) => $v !== null),
        );

        if ($snapshot !== null && ! $transfer->is_conflicting) {
            $mode = $livemode ? 'live' : 'test';
            $exponent = (int) $snapshot->minor_unit_exponent;
            $sourceBucket = $snapshot->settlement_channel === BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE
                ? SupplierEarningLedgerEntry::BUCKET_PENDING_EARNINGS
                : SupplierEarningLedgerEntry::BUCKET_PLATFORM_OBLIGATION;

            $this->postIdempotentLedgerEntry(
                idempotencyKey: "v1:{$providerAccount}:{$mode}:transfer:{$providerId}:pending_debit",
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $snapshot->booking_id,
                snapshotId: (int) $snapshot->id,
                settlementObjectId: (int) $transfer->id,
                entryType: 'transfer_to_connect',
                direction: SupplierEarningLedgerEntry::DIRECTION_DEBIT,
                balanceBucket: $sourceBucket,
                amountMinor: $amount,
                currency: $currency,
                minorUnitExponent: $exponent,
                description: "Transfer to Stripe Connect ({$providerId})",
                effectiveAt: $eventCreatedAt,
            );

            $this->postIdempotentLedgerEntry(
                idempotencyKey: "v1:{$providerAccount}:{$mode}:transfer:{$providerId}:connect_credit",
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $snapshot->booking_id,
                snapshotId: (int) $snapshot->id,
                settlementObjectId: (int) $transfer->id,
                entryType: 'transfer_to_connect',
                direction: SupplierEarningLedgerEntry::DIRECTION_CREDIT,
                balanceBucket: SupplierEarningLedgerEntry::BUCKET_TRANSFERRED_TO_CONNECT,
                amountMinor: $amount,
                currency: $currency,
                minorUnitExponent: $exponent,
                description: "Transferred to Stripe Connect balance ({$providerId}; not bank payout)",
                effectiveAt: $eventCreatedAt,
            );
        }

        $this->reconciliation->reconcileTransfer($transfer, $snapshot);
    }

    /** @param array<string, mixed> $object */
    private function ingestTransferReversed(
        array $object,
        string $providerAccount,
        bool $livemode,
        string $eventId,
        CarbonImmutable $eventCreatedAt,
    ): void {
        $this->ingestTransfer($object, $providerAccount, $livemode, $eventId, $eventCreatedAt);

        $transferId = $this->stringId($object['id'] ?? null, 'tr_');
        if ($transferId === null) {
            return;
        }

        $parent = StripeSettlementObject::query()->where([
            'provider_account' => $providerAccount,
            'livemode' => $livemode,
            'object_type' => StripeSettlementObject::TYPE_TRANSFER,
            'provider_id' => $transferId,
        ])->first();

        if ($parent === null) {
            return;
        }

        $snapshot = $parent->booking_id !== null
            ? BookingCommissionSnapshot::query()->where('booking_id', $parent->booking_id)->first()
            : null;

        $reversals = is_array($object['reversals']['data'] ?? null) ? $object['reversals']['data'] : [];
        foreach ($reversals as $rev) {
            if (! is_array($rev)) {
                continue;
            }
            $revId = $this->stringId($rev['id'] ?? null, 'trr_');
            $revAmount = (int) ($rev['amount'] ?? 0);
            $revCurrency = CurrencyPrecision::normalize(is_string($rev['currency'] ?? null) ? $rev['currency'] : $parent->currency);
            if ($revId === null || $revAmount <= 0 || $revCurrency === null) {
                continue;
            }

            $reversal = $this->upsertSettlementObject(
                providerAccount: $providerAccount,
                livemode: $livemode,
                objectType: StripeSettlementObject::TYPE_TRANSFER_REVERSAL,
                providerId: $revId,
                status: 'succeeded',
                amountMinor: $revAmount,
                currency: $revCurrency,
                eventId: $eventId,
                eventCreatedAt: $eventCreatedAt,
                partnerId: $parent->partner_id,
                bookingId: $parent->booking_id,
                chargeEffectId: $parent->charge_effect_id,
                parentObjectId: (int) $parent->id,
                sanitizedFacts: [
                    'transfer_id' => $transferId,
                ],
            );

            if ($snapshot !== null && ! $reversal->is_conflicting) {
                $mode = $livemode ? 'live' : 'test';
                $this->postIdempotentLedgerEntry(
                    idempotencyKey: "v1:{$providerAccount}:{$mode}:transfer_reversal:{$revId}:debit",
                    partnerId: (int) $snapshot->partner_id,
                    bookingId: (int) $snapshot->booking_id,
                    snapshotId: (int) $snapshot->id,
                    settlementObjectId: (int) $reversal->id,
                    entryType: 'transfer_reversal',
                    direction: SupplierEarningLedgerEntry::DIRECTION_DEBIT,
                    balanceBucket: SupplierEarningLedgerEntry::BUCKET_TRANSFERRED_TO_CONNECT,
                    amountMinor: $revAmount,
                    currency: $revCurrency,
                    minorUnitExponent: (int) $snapshot->minor_unit_exponent,
                    description: "Stripe Connect transfer reversal ({$revId})",
                    effectiveAt: $eventCreatedAt,
                );
            }

            $this->reconciliation->reconcileTransferReversal($reversal, $snapshot);
        }
    }

    /** @param array<string, mixed> $object */
    private function ingestApplicationFee(
        array $object,
        string $providerAccount,
        bool $livemode,
        string $eventId,
        CarbonImmutable $eventCreatedAt,
    ): void {
        $providerId = $this->stringId($object['id'] ?? null, 'fee_');
        $amount = (int) ($object['amount'] ?? 0);
        $currency = CurrencyPrecision::normalize(is_string($object['currency'] ?? null) ? $object['currency'] : null);
        if ($providerId === null || $amount <= 0 || $currency === null) {
            return;
        }

        $partner = $this->resolvePartner($object['account'] ?? null);
        $chargeEffect = $this->resolveChargeEffectFromSource($object['charge'] ?? null, $providerAccount, $livemode);
        $snapshot = $chargeEffect !== null
            ? BookingCommissionSnapshot::query()->where('booking_id', $chargeEffect->booking_id)->first()
            : null;

        $amountRefunded = (int) ($object['amount_refunded'] ?? 0);
        $status = $amountRefunded >= $amount
            ? 'refunded'
            : ($amountRefunded > 0 ? 'partially_refunded' : 'succeeded');

        $fee = $this->upsertSettlementObject(
            providerAccount: $providerAccount,
            livemode: $livemode,
            objectType: StripeSettlementObject::TYPE_APPLICATION_FEE,
            providerId: $providerId,
            status: $status,
            amountMinor: $amount,
            currency: $currency,
            eventId: $eventId,
            eventCreatedAt: $eventCreatedAt,
            partnerId: $snapshot->partner_id ?? $partner?->id,
            bookingId: $snapshot->booking_id ?? $chargeEffect?->booking_id,
            chargeEffectId: $chargeEffect?->id,
            sanitizedFacts: array_filter([
                'charge' => is_string($object['charge'] ?? null) ? $object['charge'] : null,
                'amount_refunded' => $amountRefunded,
            ], static fn ($v) => $v !== null),
        );

        $this->reconciliation->reconcileApplicationFee($fee, $snapshot);
    }

    /** @param array<string, mixed> $object */
    private function ingestApplicationFeeRefunded(
        array $object,
        string $providerAccount,
        bool $livemode,
        string $eventId,
        CarbonImmutable $eventCreatedAt,
    ): void {
        $this->ingestApplicationFee($object, $providerAccount, $livemode, $eventId, $eventCreatedAt);

        $feeId = $this->stringId($object['id'] ?? null, 'fee_');
        if ($feeId === null) {
            return;
        }

        $parent = StripeSettlementObject::query()->where([
            'provider_account' => $providerAccount,
            'livemode' => $livemode,
            'object_type' => StripeSettlementObject::TYPE_APPLICATION_FEE,
            'provider_id' => $feeId,
        ])->first();

        if ($parent === null) {
            return;
        }

        $snapshot = $parent->booking_id !== null
            ? BookingCommissionSnapshot::query()->where('booking_id', $parent->booking_id)->first()
            : null;

        $refunds = is_array($object['refunds']['data'] ?? null) ? $object['refunds']['data'] : [];
        foreach ($refunds as $ref) {
            if (! is_array($ref)) {
                continue;
            }
            $refId = $this->stringId($ref['id'] ?? null, 'fr_');
            $refAmount = (int) ($ref['amount'] ?? 0);
            $refCurrency = CurrencyPrecision::normalize(is_string($ref['currency'] ?? null) ? $ref['currency'] : $parent->currency);
            if ($refId === null || $refAmount <= 0 || $refCurrency === null) {
                continue;
            }

            $feeRefund = $this->upsertSettlementObject(
                providerAccount: $providerAccount,
                livemode: $livemode,
                objectType: StripeSettlementObject::TYPE_APPLICATION_FEE_REFUND,
                providerId: $refId,
                status: 'succeeded',
                amountMinor: $refAmount,
                currency: $refCurrency,
                eventId: $eventId,
                eventCreatedAt: $eventCreatedAt,
                partnerId: $parent->partner_id,
                bookingId: $parent->booking_id,
                chargeEffectId: $parent->charge_effect_id,
                parentObjectId: (int) $parent->id,
                sanitizedFacts: [
                    'application_fee_id' => $feeId,
                ],
            );

            $this->reconciliation->reconcileApplicationFeeRefund($feeRefund, $snapshot);
        }
    }

    /** @param array<string, mixed> $object */
    private function ingestPayout(
        string $eventType,
        array $object,
        string $providerAccount,
        bool $livemode,
        string $eventId,
        CarbonImmutable $eventCreatedAt,
    ): void {
        $providerId = $this->stringId($object['id'] ?? null, 'po_');
        $amount = (int) ($object['amount'] ?? 0);
        $currency = CurrencyPrecision::normalize(is_string($object['currency'] ?? null) ? $object['currency'] : null);
        if ($providerId === null || $amount <= 0 || $currency === null) {
            return;
        }

        // Never auto-create partners for unknown connected accounts.
        $partner = $this->resolvePartner($providerAccount);
        if ($providerAccount !== 'platform' && $partner === null) {
            $this->reconciliation->recordOrphanedSettlementObject(
                providerAccount: $providerAccount,
                livemode: $livemode,
                objectType: StripeSettlementObject::TYPE_PAYOUT,
                providerId: $providerId,
                summary: "Payout [{$providerId}] received for unknown connected account [{$providerAccount}].",
                currency: $currency,
                observedMinor: $amount,
            );

            return;
        }

        $status = match ($eventType) {
            'payout.paid', 'payout.reconciliation_completed' => 'paid',
            'payout.failed' => 'failed',
            'payout.canceled' => 'canceled',
            default => is_string($object['status'] ?? null) && $object['status'] !== '' ? $object['status'] : 'pending',
        };

        $arrivalDate = isset($object['arrival_date']) && is_int($object['arrival_date']) && $object['arrival_date'] > 0
            ? CarbonImmutable::createFromTimestampUTC($object['arrival_date'])->toDateString()
            : null;
        $failureCode = isset($object['failure_code']) && is_string($object['failure_code'])
            ? substr($object['failure_code'], 0, 64)
            : null;
        $failureMessage = $this->sanitizeFailureMessage(is_string($object['failure_message'] ?? null) ? $object['failure_message'] : null);

        $payout = $this->upsertSettlementObject(
            providerAccount: $providerAccount,
            livemode: $livemode,
            objectType: StripeSettlementObject::TYPE_PAYOUT,
            providerId: $providerId,
            status: $status,
            amountMinor: $amount,
            currency: $currency,
            eventId: $eventId,
            eventCreatedAt: $eventCreatedAt,
            partnerId: $partner?->id,
            bookingId: null,
            arrivalDate: $arrivalDate,
            failureCode: $failureCode,
            failureMessage: $failureMessage,
            sanitizedFacts: array_filter([
                'method' => is_string($object['method'] ?? null) ? $object['method'] : null,
                'payout_type' => is_string($object['type'] ?? null) ? $object['type'] : null,
                'reconciliation_completed' => $eventType === 'payout.reconciliation_completed' ? true : null,
            ], static fn ($v) => $v !== null),
        );

        if ($payout->is_conflicting) {
            return;
        }

        if ($payout->status === 'paid' && $partner !== null) {
            $exponent = CurrencyPrecision::minorUnitExponent($currency);
            if ($exponent !== null) {
                $mode = $livemode ? 'live' : 'test';
                $this->postIdempotentLedgerEntry(
                    idempotencyKey: "v1:{$providerAccount}:{$mode}:payout:{$providerId}:bank_payout_settled",
                    partnerId: (int) $partner->id,
                    bookingId: null,
                    snapshotId: null,
                    settlementObjectId: (int) $payout->id,
                    entryType: 'bank_payout_settled',
                    direction: SupplierEarningLedgerEntry::DIRECTION_CREDIT,
                    balanceBucket: SupplierEarningLedgerEntry::BUCKET_SETTLED_BANK_PAYOUT,
                    amountMinor: $amount,
                    currency: $currency,
                    minorUnitExponent: $exponent,
                    description: "Connected-account bank payout settled ({$providerId})",
                    effectiveAt: $eventCreatedAt,
                );
            }
        } elseif (in_array($payout->status, ['failed', 'canceled'], true)) {
            $this->reconciliation->recordPayoutFailure($payout);
        }
    }

    /** @param array<string, mixed> $object */
    private function ingestDispute(
        string $eventType,
        array $object,
        string $providerAccount,
        bool $livemode,
        string $eventId,
        CarbonImmutable $eventCreatedAt,
    ): void {
        $providerId = $this->stringId($object['id'] ?? null, 'dp_');
        $amount = (int) ($object['amount'] ?? 0);
        $currency = CurrencyPrecision::normalize(is_string($object['currency'] ?? null) ? $object['currency'] : null);
        if ($providerId === null || $amount <= 0 || $currency === null) {
            return;
        }

        $chargeEffect = $this->resolveChargeEffectFromSource($object['charge'] ?? null, $providerAccount, $livemode);
        $payment = null;
        if ($chargeEffect !== null) {
            $payment = Payment::query()->find($chargeEffect->payment_id);
        } elseif (is_string($object['payment_intent'] ?? null) && $object['payment_intent'] !== '') {
            $payment = Payment::query()
                ->where('stripe_payment_intent_id', $object['payment_intent'])
                ->where('type', 'charge')
                ->first();
        }

        $bookingId = $chargeEffect->booking_id ?? $payment?->booking_id;
        $snapshot = $bookingId !== null
            ? BookingCommissionSnapshot::query()->where('booking_id', $bookingId)->first()
            : null;
        $partner = $providerAccount !== 'platform' ? $this->resolvePartner($providerAccount) : null;

        $status = is_string($object['status'] ?? null) && $object['status'] !== ''
            ? $object['status']
            : ($eventType === 'charge.dispute.created' ? 'needs_response' : 'under_review');

        $feeMinor = $this->extractDisputeFee($object);
        $evidenceDueAt = isset($object['evidence_details']['due_by']) && is_int($object['evidence_details']['due_by']) && $object['evidence_details']['due_by'] > 0
            ? CarbonImmutable::createFromTimestampUTC($object['evidence_details']['due_by'])
            : null;

        $dispute = $this->upsertSettlementObject(
            providerAccount: $providerAccount,
            livemode: $livemode,
            objectType: StripeSettlementObject::TYPE_DISPUTE,
            providerId: $providerId,
            status: $status,
            amountMinor: $amount,
            currency: $currency,
            eventId: $eventId,
            eventCreatedAt: $eventCreatedAt,
            partnerId: $snapshot->partner_id ?? $partner?->id,
            bookingId: $snapshot->booking_id ?? $bookingId,
            chargeEffectId: $chargeEffect?->id,
            feeMinor: $feeMinor,
            evidenceDueAt: $evidenceDueAt,
            sanitizedFacts: array_filter([
                'reason' => is_string($object['reason'] ?? null) ? $object['reason'] : null,
                'event_type' => $eventType,
            ], static fn ($v) => $v !== null),
        );

        if ($snapshot === null || $dispute->is_conflicting) {
            return;
        }

        $mode = $livemode ? 'live' : 'test';
        $exponent = (int) $snapshot->minor_unit_exponent;
        $sourceBucket = $snapshot->settlement_channel === BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE
            ? SupplierEarningLedgerEntry::BUCKET_PENDING_EARNINGS
            : SupplierEarningLedgerEntry::BUCKET_PLATFORM_OBLIGATION;

        if (in_array($eventType, ['charge.dispute.created', 'charge.dispute.funds_withdrawn'], true)) {
            $this->postIdempotentLedgerEntry(
                idempotencyKey: "v1:{$providerAccount}:{$mode}:dispute:{$providerId}:hold_source_debit",
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $snapshot->booking_id,
                snapshotId: (int) $snapshot->id,
                settlementObjectId: (int) $dispute->id,
                entryType: 'dispute_hold',
                direction: SupplierEarningLedgerEntry::DIRECTION_DEBIT,
                balanceBucket: $sourceBucket,
                amountMinor: $amount,
                currency: $currency,
                minorUnitExponent: $exponent,
                description: "Dispute hold debit ({$providerId})",
                effectiveAt: $eventCreatedAt,
            );
            $this->postIdempotentLedgerEntry(
                idempotencyKey: "v1:{$providerAccount}:{$mode}:dispute:{$providerId}:hold_bucket_credit",
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $snapshot->booking_id,
                snapshotId: (int) $snapshot->id,
                settlementObjectId: (int) $dispute->id,
                entryType: 'dispute_hold',
                direction: SupplierEarningLedgerEntry::DIRECTION_CREDIT,
                balanceBucket: SupplierEarningLedgerEntry::BUCKET_HELD_DISPUTE,
                amountMinor: $amount,
                currency: $currency,
                minorUnitExponent: $exponent,
                description: "Dispute hold placed ({$providerId})",
                effectiveAt: $eventCreatedAt,
            );
            $this->reconciliation->recordDisputeOpened($dispute);
        } elseif ($eventType === 'charge.dispute.funds_reinstated' || ($eventType === 'charge.dispute.closed' && $dispute->status === 'won')) {
            $this->postIdempotentLedgerEntry(
                idempotencyKey: "v1:{$providerAccount}:{$mode}:dispute:{$providerId}:release_hold_debit",
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $snapshot->booking_id,
                snapshotId: (int) $snapshot->id,
                settlementObjectId: (int) $dispute->id,
                entryType: 'dispute_release',
                direction: SupplierEarningLedgerEntry::DIRECTION_DEBIT,
                balanceBucket: SupplierEarningLedgerEntry::BUCKET_HELD_DISPUTE,
                amountMinor: $amount,
                currency: $currency,
                minorUnitExponent: $exponent,
                description: "Dispute hold released ({$providerId})",
                effectiveAt: $eventCreatedAt,
            );
            $this->postIdempotentLedgerEntry(
                idempotencyKey: "v1:{$providerAccount}:{$mode}:dispute:{$providerId}:release_source_credit",
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $snapshot->booking_id,
                snapshotId: (int) $snapshot->id,
                settlementObjectId: (int) $dispute->id,
                entryType: 'dispute_release',
                direction: SupplierEarningLedgerEntry::DIRECTION_CREDIT,
                balanceBucket: $sourceBucket,
                amountMinor: $amount,
                currency: $currency,
                minorUnitExponent: $exponent,
                description: "Dispute funds restored ({$providerId})",
                effectiveAt: $eventCreatedAt,
            );
        } elseif ($eventType === 'charge.dispute.closed' && $dispute->status === 'lost') {
            $this->postIdempotentLedgerEntry(
                idempotencyKey: "v1:{$providerAccount}:{$mode}:dispute:{$providerId}:loss_debit",
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $snapshot->booking_id,
                snapshotId: (int) $snapshot->id,
                settlementObjectId: (int) $dispute->id,
                entryType: 'dispute_loss',
                direction: SupplierEarningLedgerEntry::DIRECTION_DEBIT,
                balanceBucket: SupplierEarningLedgerEntry::BUCKET_HELD_DISPUTE,
                amountMinor: $amount,
                currency: $currency,
                minorUnitExponent: $exponent,
                description: "Dispute loss confirmed ({$providerId})",
                effectiveAt: $eventCreatedAt,
            );

            if ($feeMinor !== null && $feeMinor > 0) {
                $this->postIdempotentLedgerEntry(
                    idempotencyKey: "v1:{$providerAccount}:{$mode}:dispute:{$providerId}:fee_debit",
                    partnerId: (int) $snapshot->partner_id,
                    bookingId: (int) $snapshot->booking_id,
                    snapshotId: (int) $snapshot->id,
                    settlementObjectId: (int) $dispute->id,
                    entryType: 'dispute_fee',
                    direction: SupplierEarningLedgerEntry::DIRECTION_DEBIT,
                    balanceBucket: $sourceBucket,
                    amountMinor: $feeMinor,
                    currency: $currency,
                    minorUnitExponent: $exponent,
                    description: "Dispute fee assessed ({$providerId})",
                    effectiveAt: $eventCreatedAt,
                );
            }
        }
    }

    /** @param array<string, mixed> $sanitizedFacts */
    private function upsertSettlementObject(
        string $providerAccount,
        bool $livemode,
        string $objectType,
        string $providerId,
        string $status,
        int $amountMinor,
        string $currency,
        string $eventId,
        CarbonImmutable $eventCreatedAt,
        ?int $partnerId = null,
        ?int $bookingId = null,
        ?int $chargeEffectId = null,
        ?int $parentObjectId = null,
        ?int $feeMinor = null,
        ?string $arrivalDate = null,
        ?string $failureCode = null,
        ?string $failureMessage = null,
        ?CarbonImmutable $evidenceDueAt = null,
        array $sanitizedFacts = [],
    ): StripeSettlementObject {
        $incomingRank = self::STATUS_RANKS[$objectType][$status] ?? 0;

        $existing = StripeSettlementObject::query()
            ->where([
                'provider_account' => $providerAccount,
                'livemode' => $livemode,
                'object_type' => $objectType,
                'provider_id' => $providerId,
            ])
            ->lockForUpdate()
            ->first();

        if ($existing === null) {
            $created = StripeSettlementObject::create([
                'provider_account' => $providerAccount,
                'livemode' => $livemode,
                'object_type' => $objectType,
                'provider_id' => $providerId,
                'partner_id' => $partnerId,
                'booking_id' => $bookingId,
                'charge_effect_id' => $chargeEffectId,
                'parent_object_id' => $parentObjectId,
                'status' => $status,
                'status_rank' => $incomingRank,
                'amount_minor' => $amountMinor,
                'fee_minor' => $feeMinor,
                'currency' => $currency,
                'failure_code' => $failureCode,
                'failure_message' => $failureMessage,
                'arrival_date' => $arrivalDate,
                'evidence_due_at' => $evidenceDueAt,
                'source_event_id' => $eventId,
                'provider_event_created_at' => $eventCreatedAt,
                'is_conflicting' => false,
                'sanitized_facts' => $sanitizedFacts,
            ]);

            $this->auditWriter->recordForSystem(
                action: FinanceAuditActions::SETTLEMENT_OBJECT_INGESTED,
                target: $created,
                before: null,
                after: $this->auditWriter->settlementObjectSnapshot($created),
                metadata: ['event_id' => $eventId],
            );

            return $created;
        }

        $terminalStatuses = self::TERMINAL_STATUSES[$objectType] ?? [];
        $existingIsTerminal = in_array($existing->status, $terminalStatuses, true);
        $incomingIsTerminal = in_array($status, $terminalStatuses, true);

        if ($existingIsTerminal && $incomingIsTerminal && $status !== $existing->status) {
            $existing->update(['is_conflicting' => true]);
            $this->reconciliation->recordConflictingSettlementEvent($existing, $status, $eventId);

            return $existing->fresh();
        }

        // Monotonic rank guard: delayed lower-rank webhooks cannot regress state.
        if ($incomingRank < (int) $existing->status_rank) {
            return $existing;
        }

        $updates = [
            'status' => $status,
            'status_rank' => max((int) $existing->status_rank, $incomingRank),
            'source_event_id' => $eventId,
            'provider_event_created_at' => $eventCreatedAt->greaterThan($existing->provider_event_created_at)
                ? $eventCreatedAt
                : $existing->provider_event_created_at,
        ];

        if ($existing->partner_id === null && $partnerId !== null) {
            $updates['partner_id'] = $partnerId;
        }
        if ($existing->booking_id === null && $bookingId !== null) {
            $updates['booking_id'] = $bookingId;
        }
        if ($feeMinor !== null) {
            $updates['fee_minor'] = $feeMinor;
        }
        if ($arrivalDate !== null) {
            $updates['arrival_date'] = $arrivalDate;
        }
        if ($failureCode !== null) {
            $updates['failure_code'] = $failureCode;
        }
        if ($failureMessage !== null) {
            $updates['failure_message'] = $failureMessage;
        }
        if ($evidenceDueAt !== null) {
            $updates['evidence_due_at'] = $evidenceDueAt;
        }
        if ($sanitizedFacts !== []) {
            $updates['sanitized_facts'] = array_merge($existing->sanitized_facts, $sanitizedFacts);
        }

        $existing->update($updates);

        return $existing->fresh();
    }

    private function postIdempotentLedgerEntry(
        string $idempotencyKey,
        int $partnerId,
        ?int $bookingId,
        ?int $snapshotId,
        int $settlementObjectId,
        string $entryType,
        string $direction,
        string $balanceBucket,
        int $amountMinor,
        string $currency,
        int $minorUnitExponent,
        string $description,
        CarbonImmutable $effectiveAt,
    ): void {
        if ($amountMinor <= 0) {
            return;
        }

        $exists = SupplierEarningLedgerEntry::query()
            ->where('idempotency_key', $idempotencyKey)
            ->exists();

        if ($exists) {
            return;
        }

        try {
            SupplierEarningLedgerEntry::create([
                'partner_id' => $partnerId,
                'booking_id' => $bookingId,
                'commission_snapshot_id' => $snapshotId,
                'settlement_object_id' => $settlementObjectId,
                'entry_type' => $entryType,
                'direction' => $direction,
                'balance_bucket' => $balanceBucket,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'minor_unit_exponent' => $minorUnitExponent,
                'provenance' => SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT,
                'idempotency_key' => $idempotencyKey,
                'actor_type' => 'webhook',
                'description' => substr($description, 0, 500),
                'effective_at' => $effectiveAt,
            ]);
        } catch (QueryException $e) {
            if ((string) ($e->errorInfo[0] ?? $e->getCode()) === '23505') {
                return;
            }

            throw $e;
        }
    }

    private function resolvePartner(mixed $accountId): ?Partner
    {
        if (! is_string($accountId) || trim($accountId) === '' || $accountId === 'platform') {
            return null;
        }

        return Partner::query()->where('stripe_account_id', $accountId)->first();
    }

    private function resolveChargeEffectFromSource(mixed $chargeId, string $providerAccount, bool $livemode): ?FinancialEffect
    {
        $validChargeId = $this->stringId($chargeId, 'ch_');
        if ($validChargeId === null) {
            return null;
        }

        return FinancialEffect::query()
            ->where('type', FinancialEffect::TYPE_CHARGE)
            ->where('provider_account', $providerAccount)
            ->where('livemode', $livemode)
            ->where('provider_id', $validChargeId)
            ->first();
    }

    private function resolveSnapshotFromMetadata(mixed $metadata): ?BookingCommissionSnapshot
    {
        if (! is_array($metadata)) {
            return null;
        }

        $ref = $metadata['booking_reference'] ?? null;
        if (! is_string($ref) || $ref === '') {
            return null;
        }

        $bookingId = DB::table('bookings')->where('reference', $ref)->value('id');
        if ($bookingId === null) {
            return null;
        }

        return BookingCommissionSnapshot::query()->where('booking_id', (int) $bookingId)->first();
    }

    /** @param array<string, mixed> $object */
    private function extractDisputeFee(array $object): ?int
    {
        if (isset($object['fee_minor']) && is_int($object['fee_minor']) && $object['fee_minor'] >= 0) {
            return $object['fee_minor'];
        }

        $txns = $object['balance_transactions'] ?? null;
        if (! is_array($txns)) {
            return null;
        }

        $totalFee = 0;
        $found = false;
        foreach ($txns as $txn) {
            if (is_array($txn) && isset($txn['fee']) && is_int($txn['fee']) && $txn['fee'] >= 0) {
                $totalFee += $txn['fee'];
                $found = true;
            }
        }

        return $found ? $totalFee : null;
    }

    private function sanitizeFailureMessage(?string $message): ?string
    {
        if ($message === null || trim($message) === '') {
            return null;
        }

        // Scrub IBAN-like strings and long digit runs (account/routing numbers).
        $scrubbed = (string) preg_replace('/\b[A-Z]{2}\d{2}[A-Z0-9]{10,30}\b/i', '[REDACTED]', $message);
        $scrubbed = (string) preg_replace('/\b\d{6,}\b/', '[REDACTED]', $scrubbed);

        return substr(trim($scrubbed), 0, 255);
    }

    private function stringId(mixed $value, string $prefix): ?string
    {
        if (! is_string($value) || ! str_starts_with($value, $prefix)) {
            return null;
        }

        return preg_match('/\A[A-Za-z0-9_]{4,255}\z/', $value) === 1 ? $value : null;
    }
}
