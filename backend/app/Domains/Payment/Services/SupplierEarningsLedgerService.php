<?php

namespace App\Domains\Payment\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payment\Exceptions\DuplicateSettlementBlockedException;
use App\Domains\Payment\Exceptions\LedgerIdempotencyConflictException;
use App\Domains\Payment\Exceptions\MissingCommissionSnapshotException;
use App\Domains\Payment\Exceptions\UnsupportedCurrencyException;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\FinancialEffect;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Support\CurrencyPrecision;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Append-only supplier earnings ledger writer (Spec 028, F1).
 *
 * Enforces:
 *   - Strictly append-only inserts (zero UPDATE/DELETE; DB trigger SQLSTATE 55000).
 *   - Deterministic idempotency keys per provider effect and entry type.
 *   - Prospective-only cutover (OC-F-07): pre-Phase-F bookings without snapshots
 *     are never backfilled or mutated.
 *   - Cumulative rounding-safe partial refund commission reversal (OC-F-03).
 *   - Anti-double-disbursement guard for destination-charge bookings (FR-F3-08).
 */
final class SupplierEarningsLedgerService
{
    public function __construct(
        private readonly CommissionMathService $math,
    ) {}

    /**
     * @return list<SupplierEarningLedgerEntry>
     */
    public function recordVerifiedChargeEffect(FinancialEffect $effect, ?CarbonInterface $effectiveAt = null): array
    {
        if ($effect->type !== FinancialEffect::TYPE_CHARGE) {
            throw new InvalidArgumentException("Expected charge FinancialEffect, got [{$effect->type}].");
        }

        $snapshot = BookingCommissionSnapshot::query()
            ->where('booking_id', $effect->booking_id)
            ->first();

        if ($snapshot === null) {
            throw new MissingCommissionSnapshotException(
                "No immutable commission snapshot exists for booking [{$effect->booking_id}].",
            );
        }

        $currency = $this->validateMatchingCurrency($effect->currency, $snapshot->currency);
        $exponent = (int) $snapshot->minor_unit_exponent;

        if ((int) $effect->amount !== (int) $snapshot->gross_amount_minor) {
            $expected = (int) $snapshot->gross_amount_minor;
            $observed = (int) $effect->amount;
            $this->recordReconciliationException(
                dedupeKey: sprintf('charge_amount_mismatch:%s:%s:%s', $effect->provider_account, $effect->livemode ? 'live' : 'test', $effect->provider_id),
                exceptionType: 'charge_amount_mismatch',
                severity: FinancialReconciliationException::SEVERITY_CRITICAL,
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $effect->booking_id,
                currency: $currency,
                expectedMinor: $expected,
                observedMinor: $observed,
                summary: "Verified charge amount [{$observed}] does not match snapshot gross [{$expected}].",
                details: [
                    'provider_effect_id' => $effect->id,
                    'provider_id' => $effect->provider_id,
                ],
            );

            throw new LedgerIdempotencyConflictException(
                "Verified charge amount [{$observed}] conflicts with commission snapshot gross [{$expected}].",
            );
        }

        $bucket = $this->bucketForChannel($snapshot->settlement_channel);
        $effectiveAtUtc = ($effectiveAt !== null ? CarbonImmutable::instance($effectiveAt) : CarbonImmutable::now('UTC'))->utc();
        $mode = $effect->livemode ? 'live' : 'test';

        $specs = [
            [
                'entry_type' => 'booking_gross_earning',
                'direction' => SupplierEarningLedgerEntry::DIRECTION_CREDIT,
                'amount_minor' => (int) $snapshot->gross_amount_minor,
                'description' => "Verified gross booking earning ({$effect->provider_id})",
            ],
        ];

        if ((int) $snapshot->supplier_discount_minor > 0) {
            $specs[] = [
                'entry_type' => 'booking_supplier_discount',
                'direction' => SupplierEarningLedgerEntry::DIRECTION_DEBIT,
                'amount_minor' => (int) $snapshot->supplier_discount_minor,
                'description' => "Supplier-funded discount ({$effect->provider_id})",
            ];
        }

        if ((int) $snapshot->tax_amount_minor > 0) {
            $specs[] = [
                'entry_type' => 'booking_tax_withholding',
                'direction' => SupplierEarningLedgerEntry::DIRECTION_DEBIT,
                'amount_minor' => (int) $snapshot->tax_amount_minor,
                'description' => "Itemized tax excluded from supplier earnings ({$effect->provider_id})",
            ];
        }

        if ((int) $snapshot->commission_amount_minor > 0) {
            $specs[] = [
                'entry_type' => 'booking_commission',
                'direction' => SupplierEarningLedgerEntry::DIRECTION_DEBIT,
                'amount_minor' => (int) $snapshot->commission_amount_minor,
                'description' => "Platform commission ({$snapshot->rate_bps} bps, {$snapshot->rule_code} v{$snapshot->rule_version})",
            ];
        }

        $conflictToRecord = null;

        try {
            /** @var list<SupplierEarningLedgerEntry> $entries */
            $entries = DB::transaction(function () use (
                $effect,
                $snapshot,
                $currency,
                $exponent,
                $bucket,
                $effectiveAtUtc,
                $mode,
                $specs,
                &$conflictToRecord,
            ): array {
                Booking::query()->whereKey($effect->booking_id)->lockForUpdate()->first();

                $posted = [];
                foreach ($specs as $spec) {
                    $idempotencyKey = sprintf(
                        'v1:%s:%s:charge:%s:%s',
                        $effect->provider_account,
                        $mode,
                        $effect->provider_id,
                        $spec['entry_type'],
                    );

                    $posted[] = $this->postIdempotentEntry(
                        idempotencyKey: $idempotencyKey,
                        partnerId: (int) $snapshot->partner_id,
                        bookingId: (int) $effect->booking_id,
                        commissionSnapshotId: (int) $snapshot->id,
                        providerEffectId: (int) $effect->id,
                        entryType: $spec['entry_type'],
                        direction: $spec['direction'],
                        balanceBucket: $bucket,
                        amountMinor: $spec['amount_minor'],
                        currency: $currency,
                        minorUnitExponent: $exponent,
                        description: $spec['description'],
                        effectiveAtUtc: $effectiveAtUtc,
                        conflictOut: $conflictToRecord,
                    );
                }

                return $posted;
            });

            return $entries;
        } catch (LedgerIdempotencyConflictException $e) {
            if ($conflictToRecord !== null) {
                $this->recordReconciliationException(...$conflictToRecord);
            }

            throw $e;
        }
    }

    /**
     * Prospective cutover hook (OC-F-07): posts supplier earning entries only
     * when the booking has an immutable Phase F commission snapshot.
     *
     * @return list<SupplierEarningLedgerEntry>
     */
    public function recordVerifiedChargeEffectIfSnapshotExists(FinancialEffect $effect, ?CarbonInterface $effectiveAt = null): array
    {
        $hasSnapshot = BookingCommissionSnapshot::query()
            ->where('booking_id', $effect->booking_id)
            ->exists();

        if (! $hasSnapshot) {
            return [];
        }

        return $this->recordVerifiedChargeEffect($effect, $effectiveAt);
    }

    /**
     * @return list<SupplierEarningLedgerEntry>
     */
    public function recordVerifiedRefundEffect(FinancialEffect $effect, ?CarbonInterface $effectiveAt = null): array
    {
        if ($effect->type !== FinancialEffect::TYPE_REFUND || $effect->charge_effect_id === null) {
            throw new InvalidArgumentException('Expected refund FinancialEffect linked to a charge effect.');
        }

        $snapshot = BookingCommissionSnapshot::query()
            ->where('booking_id', $effect->booking_id)
            ->first();

        if ($snapshot === null) {
            throw new MissingCommissionSnapshotException(
                "No immutable commission snapshot exists for booking [{$effect->booking_id}].",
            );
        }

        $currency = $this->validateMatchingCurrency($effect->currency, $snapshot->currency);
        $exponent = (int) $snapshot->minor_unit_exponent;
        $bucket = $this->bucketForChannel($snapshot->settlement_channel);
        $effectiveAtUtc = ($effectiveAt !== null ? CarbonImmutable::instance($effectiveAt) : CarbonImmutable::now('UTC'))->utc();
        $mode = $effect->livemode ? 'live' : 'test';

        $principalKey = sprintf('v1:%s:%s:refund:%s:refund_principal', $effect->provider_account, $mode, $effect->provider_id);
        $commissionKey = sprintf('v1:%s:%s:refund:%s:refund_commission_reversal', $effect->provider_account, $mode, $effect->provider_id);

        $conflictToRecord = null;

        try {
            /** @var list<SupplierEarningLedgerEntry> $entries */
            $entries = DB::transaction(function () use (
                $effect,
                $snapshot,
                $currency,
                $exponent,
                $bucket,
                $effectiveAtUtc,
                $principalKey,
                $commissionKey,
                &$conflictToRecord,
            ): array {
                Booking::query()->whereKey($effect->booking_id)->lockForUpdate()->first();

                // Idempotency short-circuit BEFORE recomputing cumulative math.
                $existingPrincipal = SupplierEarningLedgerEntry::query()
                    ->where('idempotency_key', $principalKey)
                    ->first();

                if ($existingPrincipal !== null) {
                    $this->assertMatchingEntry(
                        existing: $existingPrincipal,
                        partnerId: (int) $snapshot->partner_id,
                        bookingId: (int) $effect->booking_id,
                        entryType: 'refund_principal',
                        direction: SupplierEarningLedgerEntry::DIRECTION_DEBIT,
                        balanceBucket: $bucket,
                        amountMinor: (int) $effect->amount,
                        currency: $currency,
                        conflictOut: $conflictToRecord,
                    );

                    $result = [$existingPrincipal];
                    $existingCommission = SupplierEarningLedgerEntry::query()
                        ->where('idempotency_key', $commissionKey)
                        ->first();
                    if ($existingCommission !== null) {
                        $result[] = $existingCommission;
                    }

                    return $result;
                }

                $priorRefundedPrincipal = (int) SupplierEarningLedgerEntry::query()
                    ->where('booking_id', $effect->booking_id)
                    ->where('entry_type', 'refund_principal')
                    ->sum('amount_minor');

                $priorRefundedCommission = (int) SupplierEarningLedgerEntry::query()
                    ->where('booking_id', $effect->booking_id)
                    ->where('entry_type', 'refund_commission_reversal')
                    ->sum('amount_minor');

                $allocation = $this->math->calculatePartialRefundFromSnapshot(
                    snapshot: $snapshot,
                    priorRefundedPrincipalMinor: $priorRefundedPrincipal,
                    priorRefundedCommissionMinor: $priorRefundedCommission,
                    currentRefundPrincipalMinor: (int) $effect->amount,
                );

                $posted = [
                    $this->postIdempotentEntry(
                        idempotencyKey: $principalKey,
                        partnerId: (int) $snapshot->partner_id,
                        bookingId: (int) $effect->booking_id,
                        commissionSnapshotId: (int) $snapshot->id,
                        providerEffectId: (int) $effect->id,
                        entryType: 'refund_principal',
                        direction: SupplierEarningLedgerEntry::DIRECTION_DEBIT,
                        balanceBucket: $bucket,
                        amountMinor: $allocation->refundPrincipalMinor,
                        currency: $currency,
                        minorUnitExponent: $exponent,
                        description: "Verified refund principal ({$effect->provider_id})",
                        effectiveAtUtc: $effectiveAtUtc,
                        conflictOut: $conflictToRecord,
                    ),
                ];

                if ($allocation->commissionReversalMinor > 0) {
                    $posted[] = $this->postIdempotentEntry(
                        idempotencyKey: $commissionKey,
                        partnerId: (int) $snapshot->partner_id,
                        bookingId: (int) $effect->booking_id,
                        commissionSnapshotId: (int) $snapshot->id,
                        providerEffectId: (int) $effect->id,
                        entryType: 'refund_commission_reversal',
                        direction: SupplierEarningLedgerEntry::DIRECTION_CREDIT,
                        balanceBucket: $bucket,
                        amountMinor: $allocation->commissionReversalMinor,
                        currency: $currency,
                        minorUnitExponent: $exponent,
                        description: "Proportional commission reversal ({$effect->provider_id})",
                        effectiveAtUtc: $effectiveAtUtc,
                        conflictOut: $conflictToRecord,
                    );
                }

                return $posted;
            });

            return $entries;
        } catch (LedgerIdempotencyConflictException $e) {
            if ($conflictToRecord !== null) {
                $this->recordReconciliationException(...$conflictToRecord);
            }

            throw $e;
        }
    }

    /**
     * Prospective cutover hook (OC-F-07): posts refund reversal entries only
     * when the booking has an immutable Phase F commission snapshot.
     *
     * @return list<SupplierEarningLedgerEntry>
     */
    public function recordVerifiedRefundEffectIfSnapshotExists(FinancialEffect $effect, ?CarbonInterface $effectiveAt = null): array
    {
        $hasSnapshot = BookingCommissionSnapshot::query()
            ->where('booking_id', $effect->booking_id)
            ->exists();

        if (! $hasSnapshot) {
            return [];
        }

        return $this->recordVerifiedRefundEffect($effect, $effectiveAt);
    }

    /**
     * Hard anti-double-disbursement guard (FR-F3-08): destination-charge
     * bookings are transferred automatically by Stripe upon capture and MUST
     * NEVER receive a second outbound transfer or alternative payout.
     */
    public function assertPlatformDisbursementAllowed(BookingCommissionSnapshot $snapshot): void
    {
        if ($snapshot->settlement_channel === BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE) {
            throw new DuplicateSettlementBlockedException(
                "Booking [{$snapshot->booking_id}] uses stripe_destination_charge; manual or alternative disbursement is blocked.",
            );
        }
    }

    public function bucketForChannel(string $settlementChannel): string
    {
        return match ($settlementChannel) {
            BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE => SupplierEarningLedgerEntry::BUCKET_PENDING_EARNINGS,
            BookingCommissionSnapshot::CHANNEL_PLATFORM_HELD_UNTRANSFERRED => SupplierEarningLedgerEntry::BUCKET_PLATFORM_OBLIGATION,
            default => throw new InvalidArgumentException("Unsupported settlement channel [{$settlementChannel}]."),
        };
    }

    /**
     * @param  array<string, mixed>|null  $conflictOut
     */
    private function postIdempotentEntry(
        string $idempotencyKey,
        int $partnerId,
        int $bookingId,
        int $commissionSnapshotId,
        int $providerEffectId,
        string $entryType,
        string $direction,
        string $balanceBucket,
        int $amountMinor,
        string $currency,
        int $minorUnitExponent,
        string $description,
        CarbonImmutable $effectiveAtUtc,
        ?array &$conflictOut,
    ): SupplierEarningLedgerEntry {
        $existing = SupplierEarningLedgerEntry::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            $this->assertMatchingEntry(
                $existing,
                $partnerId,
                $bookingId,
                $entryType,
                $direction,
                $balanceBucket,
                $amountMinor,
                $currency,
                $conflictOut,
            );

            return $existing;
        }

        try {
            return SupplierEarningLedgerEntry::create([
                'partner_id' => $partnerId,
                'booking_id' => $bookingId,
                'commission_snapshot_id' => $commissionSnapshotId,
                'provider_effect_id' => $providerEffectId,
                'entry_type' => $entryType,
                'direction' => $direction,
                'balance_bucket' => $balanceBucket,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'minor_unit_exponent' => $minorUnitExponent,
                'provenance' => SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT,
                'idempotency_key' => $idempotencyKey,
                'actor_type' => 'system',
                'description' => $description,
                'effective_at' => $effectiveAtUtc,
            ]);
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            if ($sqlState === '23505') {
                $concurrent = SupplierEarningLedgerEntry::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->firstOrFail();

                $this->assertMatchingEntry(
                    $concurrent,
                    $partnerId,
                    $bookingId,
                    $entryType,
                    $direction,
                    $balanceBucket,
                    $amountMinor,
                    $currency,
                    $conflictOut,
                );

                return $concurrent;
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>|null  $conflictOut
     */
    private function assertMatchingEntry(
        SupplierEarningLedgerEntry $existing,
        int $partnerId,
        int $bookingId,
        string $entryType,
        string $direction,
        string $balanceBucket,
        int $amountMinor,
        string $currency,
        ?array &$conflictOut,
    ): void {
        if (
            (int) $existing->partner_id !== $partnerId
            || (int) $existing->booking_id !== $bookingId
            || $existing->entry_type !== $entryType
            || $existing->direction !== $direction
            || $existing->balance_bucket !== $balanceBucket
            || (int) $existing->amount_minor !== $amountMinor
            || strtoupper($existing->currency) !== $currency
        ) {
            $conflictOut = [
                'dedupeKey' => 'ledger_idempotency_conflict:' . $existing->idempotency_key,
                'exceptionType' => 'ledger_idempotency_conflict',
                'severity' => FinancialReconciliationException::SEVERITY_CRITICAL,
                'partnerId' => $partnerId,
                'bookingId' => $bookingId,
                'currency' => $currency,
                'expectedMinor' => (int) $existing->amount_minor,
                'observedMinor' => $amountMinor,
                'summary' => "Conflicting ledger facts for idempotency_key [{$existing->idempotency_key}].",
                'details' => [
                    'existing_entry_id' => $existing->id,
                    'entry_type' => $entryType,
                ],
            ];

            throw new LedgerIdempotencyConflictException(
                "Conflicting ledger facts for idempotency_key [{$existing->idempotency_key}].",
            );
        }
    }

    private function validateMatchingCurrency(string $effectCurrency, string $snapshotCurrency): string
    {
        $normEffect = CurrencyPrecision::normalize($effectCurrency);
        $normSnapshot = CurrencyPrecision::normalize($snapshotCurrency);
        if (
            $normEffect === null
            || $normSnapshot === null
            || CurrencyPrecision::minorUnitExponent($normEffect) === null
            || CurrencyPrecision::minorUnitExponent($normSnapshot) === null
        ) {
            throw new UnsupportedCurrencyException("Unsupported or invalid currency [{$effectCurrency}].");
        }

        if ($normEffect !== $normSnapshot) {
            throw new LedgerIdempotencyConflictException(
                "Effect currency [{$normEffect}] does not match snapshot currency [{$normSnapshot}].",
            );
        }

        return $normEffect;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function recordReconciliationException(
        string $dedupeKey,
        string $exceptionType,
        string $severity,
        ?int $partnerId,
        ?int $bookingId,
        ?string $currency,
        ?int $expectedMinor,
        ?int $observedMinor,
        string $summary,
        array $details = [],
    ): void {
        $now = CarbonImmutable::now('UTC');
        $existing = FinancialReconciliationException::query()
            ->where('dedupe_key', $dedupeKey)
            ->first();

        if ($existing !== null) {
            $existing->update([
                'last_seen_at' => $now,
                'occurrence_count' => (int) $existing->occurrence_count + 1,
            ]);

            return;
        }

        $delta = ($expectedMinor !== null && $observedMinor !== null)
            ? ($observedMinor - $expectedMinor)
            : null;

        FinancialReconciliationException::create([
            'dedupe_key' => $dedupeKey,
            'exception_type' => $exceptionType,
            'severity' => $severity,
            'status' => FinancialReconciliationException::STATUS_OPEN,
            'partner_id' => $partnerId,
            'booking_id' => $bookingId,
            'currency' => $currency,
            'expected_amount_minor' => $expectedMinor,
            'observed_amount_minor' => $observedMinor,
            'delta_minor' => $delta,
            'summary' => substr($summary, 0, 500),
            'details' => $details,
            'first_detected_at' => $now,
            'last_seen_at' => $now,
            'occurrence_count' => 1,
        ]);
    }
}
