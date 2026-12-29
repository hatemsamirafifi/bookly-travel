<?php

namespace App\Domains\Payment\Services;

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Payment\Exceptions\AdjustmentAlreadyDecidedException;
use App\Domains\Payment\Exceptions\SelfApprovalForbiddenException;
use App\Domains\Payment\Exceptions\UnsupportedCurrencyException;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\FinancialAdjustment;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Support\CurrencyPrecision;
use App\Domains\Payment\Support\FinanceAuditActions;
use App\Domains\Payment\Support\FinanceAuditWriter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Append-only Maker/Checker manual financial adjustment workflow (Spec 028, F8, OC-F-05).
 *
 * Guarantees:
 *   - Proposals require `propose_financial_adjustments`; decisions require
 *     `approve_financial_adjustments`.
 *   - Hard Maker/Checker invariant (`reviewed_by_user_id <> proposed_by_user_id`)
 *     is enforced here AND by the PostgreSQL `ck_fa_maker_checker` constraint —
 *     zero self-approval even for `super_admin`.
 *   - Approval posts an append-only `manual_adjustment` ledger entry and updates
 *     the adjustment atomically with a fail-closed governance audit (HTTP 503 rollback).
 *   - Anti-double-disbursement guard blocks manual disbursement adjustments on
 *     `stripe_destination_charge` bookings.
 */
final class FinancialAdjustmentService
{
    public function __construct(
        private readonly AdminAuthorizationService $authz,
        private readonly FinanceAuditWriter $auditWriter,
        private readonly SupplierEarningsLedgerService $earningsLedger,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function propose(User $maker, array $data): FinancialAdjustment
    {
        if (! $this->authz->can($maker, AdminAuthorizationService::PROPOSE_FINANCIAL_ADJUSTMENTS)) {
            abort(403, 'You are not authorized to propose financial adjustments.');
        }

        $currency = CurrencyPrecision::normalize(
            isset($data['currency']) && is_string($data['currency']) ? $data['currency'] : null,
        );
        $exponent = $currency !== null ? CurrencyPrecision::minorUnitExponent($currency) : null;
        if ($currency === null || $exponent === null) {
            throw new UnsupportedCurrencyException('Unsupported or invalid ISO 4217 currency code.');
        }

        $rawAmount = $data['amount_minor'] ?? null;
        if (is_int($rawAmount)) {
            $amountMinor = $rawAmount;
        } elseif (is_string($rawAmount) && ctype_digit(trim($rawAmount))) {
            $amountMinor = (int) trim($rawAmount);
        } else {
            throw new InvalidArgumentException('amount_minor must be an integer greater than zero.');
        }

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('amount_minor must be an integer greater than zero.');
        }

        $direction = (string) ($data['direction'] ?? '');
        if (! in_array($direction, SupplierEarningLedgerEntry::DIRECTIONS, true)) {
            throw new InvalidArgumentException("Unsupported adjustment direction [{$direction}].");
        }

        $balanceBucket = (string) ($data['balance_bucket'] ?? SupplierEarningLedgerEntry::BUCKET_AVAILABLE_EARNINGS);
        if (! in_array($balanceBucket, SupplierEarningLedgerEntry::BALANCE_BUCKETS, true)) {
            throw new InvalidArgumentException("Unsupported balance_bucket [{$balanceBucket}].");
        }

        $reasonCode = trim((string) ($data['reason_code'] ?? ''));
        if ($reasonCode === '' || strlen($reasonCode) > 48) {
            throw new InvalidArgumentException('reason_code must be a non-empty string up to 48 characters.');
        }

        $rationale = trim((string) ($data['rationale'] ?? ''));
        if ($rationale === '' || strlen($rationale) > 1000) {
            throw new InvalidArgumentException('rationale must be a non-empty string up to 1000 characters.');
        }

        $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ''));
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 191) {
            throw new InvalidArgumentException('idempotency_key must be a non-empty string up to 191 characters.');
        }

        $partnerId = (int) ($data['partner_id'] ?? 0);
        if ($partnerId <= 0) {
            throw new InvalidArgumentException('partner_id is required.');
        }

        $bookingId = isset($data['booking_id'])
            ? (int) $data['booking_id']
            : null;
        $reconciliationExceptionId = isset($data['reconciliation_exception_id'])
            ? (int) $data['reconciliation_exception_id']
            : null;
        $supportingReference = isset($data['supporting_reference']) && trim((string) $data['supporting_reference']) !== ''
            ? substr(trim((string) $data['supporting_reference']), 0, 255)
            : null;

        $this->assertNoDuplicateDisbursement($bookingId, $balanceBucket, $reasonCode);

        $existing = FinancialAdjustment::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        return $this->auditWriter->withAuditedMutation(
            function () use (
                $maker,
                $partnerId,
                $bookingId,
                $reconciliationExceptionId,
                $direction,
                $balanceBucket,
                $amountMinor,
                $currency,
                $exponent,
                $reasonCode,
                $rationale,
                $supportingReference,
                $idempotencyKey,
            ): FinancialAdjustment {
                $alreadyExisting = FinancialAdjustment::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($alreadyExisting !== null) {
                    return $alreadyExisting;
                }

                return FinancialAdjustment::create([
                    'adjustment_reference' => $this->generateReference(),
                    'partner_id' => $partnerId,
                    'booking_id' => $bookingId,
                    'reconciliation_exception_id' => $reconciliationExceptionId,
                    'direction' => $direction,
                    'balance_bucket' => $balanceBucket,
                    'amount_minor' => $amountMinor,
                    'currency' => $currency,
                    'minor_unit_exponent' => $exponent,
                    'reason_code' => $reasonCode,
                    'rationale' => $rationale,
                    'supporting_reference' => $supportingReference,
                    'idempotency_key' => $idempotencyKey,
                    'status' => FinancialAdjustment::STATUS_PENDING_APPROVAL,
                    'proposed_by_user_id' => $maker->id,
                    'proposed_at' => CarbonImmutable::now('UTC'),
                ]);
            },
            fn (FinancialAdjustment $adjustment) => $this->auditWriter->recordForActor(
                actor: $maker,
                action: FinanceAuditActions::ADJUSTMENT_PROPOSED,
                target: $adjustment,
                before: null,
                after: $this->auditWriter->adjustmentSnapshot($adjustment),
            ),
        );
    }

    public function approve(User $checker, FinancialAdjustment $adjustment, ?string $reviewNotes = null): FinancialAdjustment
    {
        if (! $this->authz->can($checker, AdminAuthorizationService::APPROVE_FINANCIAL_ADJUSTMENTS)) {
            abort(403, 'You are not authorized to approve financial adjustments.');
        }

        $notes = $reviewNotes !== null && trim($reviewNotes) !== '' ? trim($reviewNotes) : null;
        if ($notes !== null && strlen($notes) > 1000) {
            throw new InvalidArgumentException('review_notes must be at most 1000 characters.');
        }

        /** @var array{adjustment: FinancialAdjustment, before: array<string, mixed>} $result */
        $result = $this->auditWriter->withAuditedMutation(
            function () use ($checker, $adjustment, $notes): array {
                $locked = FinancialAdjustment::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
                $before = $this->auditWriter->adjustmentSnapshot($locked);

                if ((int) $locked->proposed_by_user_id === (int) $checker->id) {
                    throw new SelfApprovalForbiddenException;
                }

                if ($locked->status !== FinancialAdjustment::STATUS_PENDING_APPROVAL) {
                    throw new AdjustmentAlreadyDecidedException;
                }

                $this->assertNoDuplicateDisbursement(
                    $locked->booking_id !== null ? (int) $locked->booking_id : null,
                    (string) $locked->balance_bucket,
                    (string) $locked->reason_code,
                );

                $now = CarbonImmutable::now('UTC');

                $entry = SupplierEarningLedgerEntry::create([
                    'partner_id' => (int) $locked->partner_id,
                    'booking_id' => $locked->booking_id,
                    'adjustment_id' => (int) $locked->id,
                    'entry_type' => 'manual_adjustment',
                    'direction' => (string) $locked->direction,
                    'balance_bucket' => (string) $locked->balance_bucket,
                    'amount_minor' => (int) $locked->amount_minor,
                    'currency' => (string) $locked->currency,
                    'minor_unit_exponent' => (int) $locked->minor_unit_exponent,
                    'provenance' => SupplierEarningLedgerEntry::PROVENANCE_APPROVED_MANUAL_ADJUSTMENT,
                    'idempotency_key' => "fa:{$locked->id}:approved",
                    'actor_type' => 'admin',
                    'actor_user_id' => $checker->id,
                    'description' => substr(
                        "Approved manual adjustment {$locked->adjustment_reference} ({$locked->reason_code})",
                        0,
                        500,
                    ),
                    'effective_at' => $now,
                ]);

                $locked->status = FinancialAdjustment::STATUS_APPROVED;
                $locked->reviewed_by_user_id = $checker->id;
                $locked->reviewed_at = Carbon::now('UTC');
                $locked->review_notes = $notes;
                $locked->posted_ledger_entry_id = $entry->id;
                $locked->save();

                return ['adjustment' => $locked, 'before' => $before];
            },
            function (array $result) use ($checker): GovernanceAuditLog {
                /** @var FinancialAdjustment $updated */
                $updated = $result['adjustment'];

                return $this->auditWriter->recordForActor(
                    actor: $checker,
                    action: FinanceAuditActions::ADJUSTMENT_APPROVED,
                    target: $updated,
                    before: $result['before'],
                    after: $this->auditWriter->adjustmentSnapshot($updated),
                );
            },
        );

        return $result['adjustment'];
    }

    public function reject(User $checker, FinancialAdjustment $adjustment, string $reviewNotes): FinancialAdjustment
    {
        if (! $this->authz->can($checker, AdminAuthorizationService::APPROVE_FINANCIAL_ADJUSTMENTS)) {
            abort(403, 'You are not authorized to reject financial adjustments.');
        }

        $notes = trim($reviewNotes);
        if ($notes === '' || strlen($notes) > 1000) {
            throw new InvalidArgumentException('review_notes must be a non-empty string up to 1000 characters.');
        }

        /** @var array{adjustment: FinancialAdjustment, before: array<string, mixed>} $result */
        $result = $this->auditWriter->withAuditedMutation(
            function () use ($checker, $adjustment, $notes): array {
                $locked = FinancialAdjustment::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
                $before = $this->auditWriter->adjustmentSnapshot($locked);

                if ((int) $locked->proposed_by_user_id === (int) $checker->id) {
                    throw new SelfApprovalForbiddenException;
                }

                if ($locked->status !== FinancialAdjustment::STATUS_PENDING_APPROVAL) {
                    throw new AdjustmentAlreadyDecidedException;
                }

                $locked->status = FinancialAdjustment::STATUS_REJECTED;
                $locked->reviewed_by_user_id = $checker->id;
                $locked->reviewed_at = Carbon::now('UTC');
                $locked->review_notes = $notes;
                $locked->save();

                return ['adjustment' => $locked, 'before' => $before];
            },
            function (array $result) use ($checker): GovernanceAuditLog {
                /** @var FinancialAdjustment $updated */
                $updated = $result['adjustment'];

                return $this->auditWriter->recordForActor(
                    actor: $checker,
                    action: FinanceAuditActions::ADJUSTMENT_REJECTED,
                    target: $updated,
                    before: $result['before'],
                    after: $this->auditWriter->adjustmentSnapshot($updated),
                );
            },
        );

        return $result['adjustment'];
    }

    public function cancel(User $actor, FinancialAdjustment $adjustment, ?string $notes = null): FinancialAdjustment
    {
        $isChecker = $this->authz->can($actor, AdminAuthorizationService::APPROVE_FINANCIAL_ADJUSTMENTS);
        $isMaker = $this->authz->can($actor, AdminAuthorizationService::PROPOSE_FINANCIAL_ADJUSTMENTS)
            && (int) $actor->id === (int) $adjustment->proposed_by_user_id;

        if (! $isChecker && ! $isMaker) {
            abort(403, 'You are not authorized to cancel this financial adjustment.');
        }

        $cleanNotes = $notes !== null && trim($notes) !== '' ? substr(trim($notes), 0, 1000) : null;

        /** @var array{adjustment: FinancialAdjustment, before: array<string, mixed>} $result */
        $result = $this->auditWriter->withAuditedMutation(
            function () use ($actor, $adjustment, $cleanNotes): array {
                $locked = FinancialAdjustment::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
                $before = $this->auditWriter->adjustmentSnapshot($locked);

                $lockedIsChecker = $this->authz->can($actor, AdminAuthorizationService::APPROVE_FINANCIAL_ADJUSTMENTS);
                $lockedIsMaker = $this->authz->can($actor, AdminAuthorizationService::PROPOSE_FINANCIAL_ADJUSTMENTS)
                    && (int) $actor->id === (int) $locked->proposed_by_user_id;

                if (! $lockedIsChecker && ! $lockedIsMaker) {
                    abort(403, 'You are not authorized to cancel this financial adjustment.');
                }

                if ($locked->status !== FinancialAdjustment::STATUS_PENDING_APPROVAL) {
                    throw new AdjustmentAlreadyDecidedException;
                }

                $locked->status = FinancialAdjustment::STATUS_CANCELLED;
                if ($cleanNotes !== null) {
                    $locked->review_notes = $cleanNotes;
                }
                $locked->save();

                return ['adjustment' => $locked, 'before' => $before];
            },
            function (array $result) use ($actor): GovernanceAuditLog {
                /** @var FinancialAdjustment $updated */
                $updated = $result['adjustment'];

                return $this->auditWriter->recordForActor(
                    actor: $actor,
                    action: FinanceAuditActions::ADJUSTMENT_CANCELLED,
                    target: $updated,
                    before: $result['before'],
                    after: $this->auditWriter->adjustmentSnapshot($updated),
                );
            },
        );

        return $result['adjustment'];
    }

    private function assertNoDuplicateDisbursement(?int $bookingId, string $balanceBucket, string $reasonCode): void
    {
        if ($bookingId === null) {
            return;
        }

        $targetsDisbursement = in_array(
            $balanceBucket,
            [
                SupplierEarningLedgerEntry::BUCKET_TRANSFERRED_TO_CONNECT,
                SupplierEarningLedgerEntry::BUCKET_SETTLED_BANK_PAYOUT,
            ],
            true,
        );

        if (! $targetsDisbursement) {
            $lowerReason = strtolower($reasonCode);
            $targetsDisbursement = str_contains($lowerReason, 'payout')
                || str_contains($lowerReason, 'transfer')
                || str_contains($lowerReason, 'disburse');
        }

        if (! $targetsDisbursement) {
            return;
        }

        $snapshot = BookingCommissionSnapshot::query()
            ->where('booking_id', $bookingId)
            ->first();

        if ($snapshot !== null) {
            $this->earningsLedger->assertPlatformDisbursementAllowed($snapshot);
        }
    }

    private function generateReference(): string
    {
        $base = 'ADJ-' . CarbonImmutable::now('UTC')->format('YmdHis') . '-' . Str::upper(Str::random(6));

        return substr($base, 0, 64);
    }
}
