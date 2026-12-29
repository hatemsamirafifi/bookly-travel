<?php

namespace App\Domains\Payment\Services;

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Models\StripeSettlementObject;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Support\FinanceAuditActions;
use App\Domains\Payment\Support\FinanceAuditWriter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Visible financial reconciliation and discrepancy queue service (Spec 028, F3/F8).
 *
 * Guarantees:
 *   - Every mismatch, orphan, payout failure, or conflicting terminal event
 *     is persisted as a deduped FinancialReconciliationException (never swallowed).
 *   - Zero live Stripe calls; zero mutation of canonical 8|8 recovery rows.
 *   - Anti-double-disbursement guard delegates to SupplierEarningsLedgerService.
 */
final class FinancialReconciliationService
{
    public function __construct(
        private readonly SupplierEarningsLedgerService $earningsLedger,
        private readonly FinanceAuditWriter $auditWriter,
        private readonly AdminAuthorizationService $authz,
    ) {}

    public function reconcileTransfer(
        StripeSettlementObject $transfer,
        ?BookingCommissionSnapshot $snapshot = null,
    ): ?FinancialReconciliationException {
        if ($snapshot === null) {
            return $this->recordOrphanedSettlementObject(
                providerAccount: $transfer->provider_account,
                livemode: (bool) $transfer->livemode,
                objectType: $transfer->object_type,
                providerId: $transfer->provider_id,
                summary: "Transfer [{$transfer->provider_id}] has no linked Phase F booking commission snapshot.",
                currency: $transfer->currency,
                observedMinor: (int) $transfer->amount_minor,
                settlementObjectId: (int) $transfer->id,
                partnerId: $transfer->partner_id,
            );
        }

        $expectedCurrency = strtoupper($snapshot->currency);
        $observedCurrency = strtoupper($transfer->currency);
        $expectedMinor = (int) $snapshot->net_supplier_obligation_minor;
        $observedMinor = (int) $transfer->amount_minor;

        if ($observedCurrency !== $expectedCurrency || $observedMinor !== $expectedMinor) {
            return $this->recordException(
                dedupeKey: $this->objectDedupeKey('transfer_amount_mismatch', $transfer),
                exceptionType: 'transfer_amount_mismatch',
                severity: FinancialReconciliationException::SEVERITY_CRITICAL,
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $snapshot->booking_id,
                settlementObjectId: (int) $transfer->id,
                currency: $observedCurrency,
                expectedMinor: $expectedMinor,
                observedMinor: $observedMinor,
                summary: "Transfer [{$transfer->provider_id}] ({$observedMinor} {$observedCurrency}) does not match expected supplier obligation ({$expectedMinor} {$expectedCurrency}).",
                details: [
                    'provider_id' => $transfer->provider_id,
                    'expected_currency' => $expectedCurrency,
                    'observed_currency' => $observedCurrency,
                ],
            );
        }

        return null;
    }

    public function reconcileApplicationFee(
        StripeSettlementObject $fee,
        ?BookingCommissionSnapshot $snapshot = null,
    ): ?FinancialReconciliationException {
        if ($snapshot === null) {
            return $this->recordOrphanedSettlementObject(
                providerAccount: $fee->provider_account,
                livemode: (bool) $fee->livemode,
                objectType: $fee->object_type,
                providerId: $fee->provider_id,
                summary: "Application fee [{$fee->provider_id}] has no linked Phase F booking commission snapshot.",
                currency: $fee->currency,
                observedMinor: (int) $fee->amount_minor,
                settlementObjectId: (int) $fee->id,
                partnerId: $fee->partner_id,
            );
        }

        $expectedCurrency = strtoupper($snapshot->currency);
        $observedCurrency = strtoupper($fee->currency);
        $expectedMinor = (int) $snapshot->commission_amount_minor;
        $observedMinor = (int) $fee->amount_minor;

        if ($observedCurrency !== $expectedCurrency || $observedMinor !== $expectedMinor) {
            return $this->recordException(
                dedupeKey: $this->objectDedupeKey('application_fee_mismatch', $fee),
                exceptionType: 'application_fee_mismatch',
                severity: FinancialReconciliationException::SEVERITY_CRITICAL,
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $snapshot->booking_id,
                settlementObjectId: (int) $fee->id,
                currency: $observedCurrency,
                expectedMinor: $expectedMinor,
                observedMinor: $observedMinor,
                summary: "Application fee [{$fee->provider_id}] ({$observedMinor} {$observedCurrency}) does not match snapshot commission ({$expectedMinor} {$expectedCurrency}).",
                details: [
                    'provider_id' => $fee->provider_id,
                    'expected_currency' => $expectedCurrency,
                    'observed_currency' => $observedCurrency,
                ],
            );
        }

        return null;
    }

    public function reconcileApplicationFeeRefund(
        StripeSettlementObject $feeRefund,
        ?BookingCommissionSnapshot $snapshot = null,
    ): ?FinancialReconciliationException {
        if ($snapshot === null) {
            return $this->recordOrphanedSettlementObject(
                providerAccount: $feeRefund->provider_account,
                livemode: (bool) $feeRefund->livemode,
                objectType: $feeRefund->object_type,
                providerId: $feeRefund->provider_id,
                summary: "Application fee refund [{$feeRefund->provider_id}] has no linked booking commission snapshot.",
                currency: $feeRefund->currency,
                observedMinor: (int) $feeRefund->amount_minor,
                settlementObjectId: (int) $feeRefund->id,
                partnerId: $feeRefund->partner_id,
            );
        }

        $observedTotal = (int) StripeSettlementObject::query()
            ->where('booking_id', $snapshot->booking_id)
            ->where('object_type', StripeSettlementObject::TYPE_APPLICATION_FEE_REFUND)
            ->sum('amount_minor');

        $expectedTotal = (int) SupplierEarningLedgerEntry::query()
            ->where('booking_id', $snapshot->booking_id)
            ->where('entry_type', 'refund_commission_reversal')
            ->sum('amount_minor');

        if ($observedTotal !== $expectedTotal) {
            return $this->recordException(
                dedupeKey: $this->objectDedupeKey('refund_reversal_mismatch', $feeRefund),
                exceptionType: 'refund_reversal_mismatch',
                severity: FinancialReconciliationException::SEVERITY_CRITICAL,
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $snapshot->booking_id,
                settlementObjectId: (int) $feeRefund->id,
                currency: strtoupper($feeRefund->currency),
                expectedMinor: $expectedTotal,
                observedMinor: $observedTotal,
                summary: "Cumulative application fee refunds ({$observedTotal}) do not match commission reversals ({$expectedTotal}).",
                details: [
                    'provider_id' => $feeRefund->provider_id,
                    'object_type' => $feeRefund->object_type,
                ],
            );
        }

        return null;
    }

    public function reconcileTransferReversal(
        StripeSettlementObject $reversal,
        ?BookingCommissionSnapshot $snapshot = null,
    ): ?FinancialReconciliationException {
        if ($snapshot === null) {
            return $this->recordOrphanedSettlementObject(
                providerAccount: $reversal->provider_account,
                livemode: (bool) $reversal->livemode,
                objectType: $reversal->object_type,
                providerId: $reversal->provider_id,
                summary: "Transfer reversal [{$reversal->provider_id}] has no linked booking commission snapshot.",
                currency: $reversal->currency,
                observedMinor: (int) $reversal->amount_minor,
                settlementObjectId: (int) $reversal->id,
                partnerId: $reversal->partner_id,
            );
        }

        $observedTotal = (int) StripeSettlementObject::query()
            ->where('booking_id', $snapshot->booking_id)
            ->where('object_type', StripeSettlementObject::TYPE_TRANSFER_REVERSAL)
            ->sum('amount_minor');

        $refundPrincipal = (int) SupplierEarningLedgerEntry::query()
            ->where('booking_id', $snapshot->booking_id)
            ->where('entry_type', 'refund_principal')
            ->sum('amount_minor');

        $commissionReversal = (int) SupplierEarningLedgerEntry::query()
            ->where('booking_id', $snapshot->booking_id)
            ->where('entry_type', 'refund_commission_reversal')
            ->sum('amount_minor');

        $expectedTotal = max(0, $refundPrincipal - $commissionReversal);

        if ($observedTotal !== $expectedTotal) {
            return $this->recordException(
                dedupeKey: $this->objectDedupeKey('refund_reversal_mismatch', $reversal),
                exceptionType: 'refund_reversal_mismatch',
                severity: FinancialReconciliationException::SEVERITY_CRITICAL,
                partnerId: (int) $snapshot->partner_id,
                bookingId: (int) $snapshot->booking_id,
                settlementObjectId: (int) $reversal->id,
                currency: strtoupper($reversal->currency),
                expectedMinor: $expectedTotal,
                observedMinor: $observedTotal,
                summary: "Cumulative transfer reversals ({$observedTotal}) do not match expected net refund deduction ({$expectedTotal}).",
                details: [
                    'provider_id' => $reversal->provider_id,
                    'object_type' => $reversal->object_type,
                ],
            );
        }

        return null;
    }

    public function recordPayoutFailure(StripeSettlementObject $payout): FinancialReconciliationException
    {
        $type = $payout->status === 'canceled' ? 'payout_canceled' : 'payout_failed';
        $priorFailures = $payout->partner_id !== null
            ? FinancialReconciliationException::query()
                ->where('partner_id', $payout->partner_id)
                ->whereIn('exception_type', ['payout_failed', 'payout_canceled'])
                ->where('dedupe_key', '!=', $this->objectDedupeKey($type, $payout))
                ->count()
            : 0;

        $severity = $priorFailures > 0
            ? FinancialReconciliationException::SEVERITY_CRITICAL
            : FinancialReconciliationException::SEVERITY_WARNING;

        $code = $payout->failure_code ?? $payout->status;

        return $this->recordException(
            dedupeKey: $this->objectDedupeKey($type, $payout),
            exceptionType: $type,
            severity: $severity,
            partnerId: $payout->partner_id,
            bookingId: null,
            settlementObjectId: (int) $payout->id,
            currency: strtoupper($payout->currency),
            expectedMinor: (int) $payout->amount_minor,
            observedMinor: 0,
            summary: "Connected-account payout [{$payout->provider_id}] {$payout->status} ({$code}).",
            details: array_filter([
                'provider_id' => $payout->provider_id,
                'failure_code' => $payout->failure_code,
                'failure_message' => $payout->failure_message,
            ]),
        );
    }

    public function recordDisputeOpened(StripeSettlementObject $dispute): FinancialReconciliationException
    {
        return $this->recordException(
            dedupeKey: $this->objectDedupeKey('dispute_opened', $dispute),
            exceptionType: 'dispute_opened',
            severity: FinancialReconciliationException::SEVERITY_WARNING,
            partnerId: $dispute->partner_id,
            bookingId: $dispute->booking_id,
            settlementObjectId: (int) $dispute->id,
            currency: strtoupper($dispute->currency),
            expectedMinor: (int) $dispute->amount_minor,
            observedMinor: (int) $dispute->amount_minor,
            summary: "Dispute [{$dispute->provider_id}] opened ({$dispute->status}).",
            details: [
                'provider_id' => $dispute->provider_id,
                'status' => $dispute->status,
            ],
        );
    }

    public function recordConflictingSettlementEvent(
        StripeSettlementObject $object,
        string $attemptedStatus,
        string $eventId,
    ): FinancialReconciliationException {
        return $this->recordException(
            dedupeKey: $this->objectDedupeKey('conflicting_settlement_event', $object),
            exceptionType: 'conflicting_settlement_event',
            severity: FinancialReconciliationException::SEVERITY_CRITICAL,
            partnerId: $object->partner_id,
            bookingId: $object->booking_id,
            settlementObjectId: (int) $object->id,
            currency: strtoupper($object->currency),
            expectedMinor: (int) $object->amount_minor,
            observedMinor: (int) $object->amount_minor,
            summary: "Conflicting terminal status [{$attemptedStatus}] received for [{$object->object_type}:{$object->provider_id}] (kept [{$object->status}]).",
            details: [
                'provider_id' => $object->provider_id,
                'existing_status' => $object->status,
                'attempted_status' => $attemptedStatus,
                'event_id' => $eventId,
            ],
        );
    }

    public function recordOrphanedSettlementObject(
        string $providerAccount,
        bool $livemode,
        string $objectType,
        string $providerId,
        string $summary,
        ?string $currency = null,
        ?int $observedMinor = null,
        ?int $settlementObjectId = null,
        ?int $partnerId = null,
    ): FinancialReconciliationException {
        $mode = $livemode ? 'live' : 'test';

        return $this->recordException(
            dedupeKey: "orphaned_settlement_object:{$providerAccount}:{$mode}:{$objectType}:{$providerId}",
            exceptionType: 'orphaned_settlement_object',
            severity: FinancialReconciliationException::SEVERITY_WARNING,
            partnerId: $partnerId,
            bookingId: null,
            settlementObjectId: $settlementObjectId,
            currency: $currency !== null ? strtoupper($currency) : null,
            expectedMinor: null,
            observedMinor: $observedMinor,
            summary: $summary,
            details: [
                'provider_account' => $providerAccount,
                'object_type' => $objectType,
                'provider_id' => $providerId,
            ],
        );
    }

    public function assertDisbursementAllowed(BookingCommissionSnapshot $snapshot): void
    {
        $this->earningsLedger->assertPlatformDisbursementAllowed($snapshot);
    }

    public function assign(User $actor, FinancialReconciliationException $exception, int $assigneeUserId): FinancialReconciliationException
    {
        $this->assertCanWorkQueue($actor, 'assign reconciliation exceptions');

        if ($assigneeUserId <= 0 || ! User::query()->whereKey($assigneeUserId)->exists()) {
            throw new InvalidArgumentException('assigneeUserId must reference an existing user.');
        }

        /** @var array{exception: FinancialReconciliationException, before: array<string, mixed>} $result */
        $result = $this->auditWriter->withAuditedMutation(
            function () use ($exception, $assigneeUserId): array {
                $locked = FinancialReconciliationException::query()->whereKey($exception->id)->lockForUpdate()->firstOrFail();
                $before = $this->auditWriter->reconciliationExceptionSnapshot($locked);

                $locked->assigned_to_user_id = $assigneeUserId;
                $locked->save();

                return ['exception' => $locked, 'before' => $before];
            },
            function (array $result) use ($actor, $assigneeUserId): GovernanceAuditLog {
                /** @var FinancialReconciliationException $updated */
                $updated = $result['exception'];

                return $this->auditWriter->recordForActor(
                    actor: $actor,
                    action: FinanceAuditActions::RECONCILIATION_ASSIGNED,
                    target: $updated,
                    before: $result['before'],
                    after: $this->auditWriter->reconciliationExceptionSnapshot($updated),
                    metadata: ['assigned_to_user_id' => $assigneeUserId],
                );
            },
        );

        return $result['exception'];
    }

    public function markInvestigating(User $actor, FinancialReconciliationException $exception, ?string $notes = null): FinancialReconciliationException
    {
        $this->assertCanWorkQueue($actor, 'investigate reconciliation exceptions');
        $cleanNotes = $notes !== null ? $this->sanitizeInternalNote($notes) : '';

        /** @var array{exception: FinancialReconciliationException, before: array<string, mixed>} $result */
        $result = $this->auditWriter->withAuditedMutation(
            function () use ($exception, $cleanNotes): array {
                $locked = FinancialReconciliationException::query()->whereKey($exception->id)->lockForUpdate()->firstOrFail();
                $this->assertNotTerminal($locked);
                $before = $this->auditWriter->reconciliationExceptionSnapshot($locked);

                $locked->status = FinancialReconciliationException::STATUS_INVESTIGATING;
                if ($cleanNotes !== '') {
                    $details = $locked->details;
                    $details['investigation_notes'] = $cleanNotes;
                    $locked->details = $details;
                }
                $locked->save();

                return ['exception' => $locked, 'before' => $before];
            },
            function (array $result) use ($actor, $cleanNotes): GovernanceAuditLog {
                /** @var FinancialReconciliationException $updated */
                $updated = $result['exception'];

                return $this->auditWriter->recordForActor(
                    actor: $actor,
                    action: FinanceAuditActions::RECONCILIATION_INVESTIGATING,
                    target: $updated,
                    before: $result['before'],
                    after: $this->auditWriter->reconciliationExceptionSnapshot($updated),
                    metadata: $cleanNotes !== '' ? ['notes' => $cleanNotes] : [],
                );
            },
        );

        return $result['exception'];
    }

    public function resolve(User $actor, FinancialReconciliationException $exception, string $resolutionNotes): FinancialReconciliationException
    {
        $this->assertCanWorkQueue($actor, 'resolve reconciliation exceptions');

        return $this->closeException($actor, $exception, $resolutionNotes, FinancialReconciliationException::STATUS_RESOLVED, FinanceAuditActions::RECONCILIATION_RESOLVED);
    }

    public function waive(User $actor, FinancialReconciliationException $exception, string $resolutionNotes): FinancialReconciliationException
    {
        if (! $this->authz->can($actor, AdminAuthorizationService::APPROVE_FINANCIAL_ADJUSTMENTS)) {
            abort(403, 'You are not authorized to waive reconciliation exceptions.');
        }

        return $this->closeException($actor, $exception, $resolutionNotes, FinancialReconciliationException::STATUS_WAIVED, FinanceAuditActions::RECONCILIATION_WAIVED);
    }

    public function addDisputeNote(User $actor, StripeSettlementObject $object, string $note): StripeSettlementObject
    {
        if (! $this->authz->can($actor, AdminAuthorizationService::MANAGE_FINANCIAL_DISPUTES)) {
            abort(403, 'You are not authorized to add internal dispute notes.');
        }

        if ($object->object_type !== StripeSettlementObject::TYPE_DISPUTE) {
            throw new InvalidArgumentException('Internal notes can only be added to dispute settlement objects.');
        }

        $cleanNote = $this->sanitizeInternalNote($note);
        if ($cleanNote === '') {
            throw new InvalidArgumentException('Internal note must be non-empty.');
        }

        /** @var array{object: StripeSettlementObject, before: array<string, mixed>} $result */
        $result = $this->auditWriter->withAuditedMutation(
            function () use ($object, $actor, $cleanNote): array {
                $locked = StripeSettlementObject::query()->whereKey($object->id)->lockForUpdate()->firstOrFail();
                if ($locked->object_type !== StripeSettlementObject::TYPE_DISPUTE) {
                    throw new InvalidArgumentException('Internal notes can only be added to dispute settlement objects.');
                }

                $before = $this->auditWriter->settlementObjectSnapshot($locked);
                $facts = $locked->sanitized_facts;
                $existingNotes = is_array($facts['internal_notes'] ?? null) ? $facts['internal_notes'] : [];
                $existingNotes[] = [
                    'note' => $cleanNote,
                    'actor_user_id' => (int) $actor->id,
                    'recorded_at' => CarbonImmutable::now('UTC')->toIso8601String(),
                ];
                $facts['internal_notes'] = $existingNotes;
                $locked->sanitized_facts = $facts;
                $locked->save();

                return ['object' => $locked, 'before' => $before];
            },
            function (array $result) use ($actor, $cleanNote): GovernanceAuditLog {
                /** @var StripeSettlementObject $updated */
                $updated = $result['object'];

                return $this->auditWriter->recordForActor(
                    actor: $actor,
                    action: FinanceAuditActions::DISPUTE_NOTE_ADDED,
                    target: $updated,
                    before: $result['before'],
                    after: $this->auditWriter->settlementObjectSnapshot($updated),
                    metadata: ['note' => $cleanNote],
                );
            },
        );

        return $result['object'];
    }

    private function closeException(
        User $actor,
        FinancialReconciliationException $exception,
        string $resolutionNotes,
        string $targetStatus,
        string $auditAction,
    ): FinancialReconciliationException {
        $notes = trim($resolutionNotes);
        if ($notes === '' || strlen($notes) > 1000) {
            throw new InvalidArgumentException('resolutionNotes must be a non-empty string up to 1000 characters.');
        }

        /** @var array{exception: FinancialReconciliationException, before: array<string, mixed>} $result */
        $result = $this->auditWriter->withAuditedMutation(
            function () use ($exception, $actor, $notes, $targetStatus): array {
                $locked = FinancialReconciliationException::query()->whereKey($exception->id)->lockForUpdate()->firstOrFail();
                $this->assertNotTerminal($locked);
                $before = $this->auditWriter->reconciliationExceptionSnapshot($locked);

                $locked->status = $targetStatus;
                $locked->resolved_by_user_id = $actor->id;
                $locked->resolved_at = Carbon::now('UTC');
                $locked->resolution_notes = $notes;
                $locked->save();

                return ['exception' => $locked, 'before' => $before];
            },
            function (array $result) use ($actor, $auditAction): GovernanceAuditLog {
                /** @var FinancialReconciliationException $updated */
                $updated = $result['exception'];

                return $this->auditWriter->recordForActor(
                    actor: $actor,
                    action: $auditAction,
                    target: $updated,
                    before: $result['before'],
                    after: $this->auditWriter->reconciliationExceptionSnapshot($updated),
                );
            },
        );

        return $result['exception'];
    }

    private function assertCanWorkQueue(User $actor, string $description): void
    {
        if (! $this->authz->can($actor, AdminAuthorizationService::MANAGE_FINANCIAL_DISPUTES)
            && ! $this->authz->can($actor, AdminAuthorizationService::PROPOSE_FINANCIAL_ADJUSTMENTS)) {
            abort(403, "You are not authorized to {$description}.");
        }
    }

    private function assertNotTerminal(FinancialReconciliationException $exception): void
    {
        if (in_array($exception->status, [
            FinancialReconciliationException::STATUS_RESOLVED,
            FinancialReconciliationException::STATUS_WAIVED,
        ], true)) {
            throw new ConflictHttpException("Reconciliation exception [{$exception->id}] is already [{$exception->status}].");
        }
    }

    private function sanitizeInternalNote(string $note): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', ' ', $note) ?? $note;
        $clean = preg_replace('/\b(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]+\b/', '[redacted-secret]', $clean) ?? $clean;
        $clean = preg_replace('/\bwhsec_[A-Za-z0-9]+\b/', '[redacted-secret]', $clean) ?? $clean;
        $clean = preg_replace('/\b(password|passwd|secret|token|api[_-]?key|authorization)\s*[:=]\s*\S+/i', '$1=[redacted-secret]', $clean) ?? $clean;
        $clean = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[redacted-email]', $clean) ?? $clean;
        $clean = preg_replace('/\b[A-Z]{2}\d{2}[A-Z0-9]{11,30}\b/i', '[redacted-iban]', $clean) ?? $clean;
        $clean = preg_replace('/\b(?:\d[ -]?){13,19}\b/', '[redacted-card]', $clean) ?? $clean;
        $clean = preg_replace('/\b\+?\d[\d\s().\-]{7,}\d\b/', '[redacted-phone]', $clean) ?? $clean;

        return substr(trim($clean), 0, 1000);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function recordException(
        string $dedupeKey,
        string $exceptionType,
        string $severity,
        ?int $partnerId,
        ?int $bookingId,
        ?int $settlementObjectId,
        ?string $currency,
        ?int $expectedMinor,
        ?int $observedMinor,
        string $summary,
        array $details = [],
    ): FinancialReconciliationException {
        $now = CarbonImmutable::now('UTC');
        $existing = FinancialReconciliationException::query()
            ->where('dedupe_key', $dedupeKey)
            ->first();

        if ($existing !== null) {
            $newCount = (int) $existing->occurrence_count + 1;
            $updates = [
                'last_seen_at' => $now,
                'occurrence_count' => $newCount,
            ];
            if ($severity === FinancialReconciliationException::SEVERITY_CRITICAL && $existing->severity !== FinancialReconciliationException::SEVERITY_CRITICAL) {
                $updates['severity'] = FinancialReconciliationException::SEVERITY_CRITICAL;
            }
            $existing->update($updates);

            return $existing->fresh();
        }

        $delta = ($expectedMinor !== null && $observedMinor !== null)
            ? ($observedMinor - $expectedMinor)
            : null;

        $exception = FinancialReconciliationException::create([
            'dedupe_key' => $dedupeKey,
            'exception_type' => $exceptionType,
            'severity' => $severity,
            'status' => FinancialReconciliationException::STATUS_OPEN,
            'partner_id' => $partnerId,
            'booking_id' => $bookingId,
            'settlement_object_id' => $settlementObjectId,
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

        $this->auditWriter->recordForSystem(
            action: FinanceAuditActions::RECONCILIATION_EXCEPTION_OPENED,
            target: $exception,
            before: null,
            after: $this->auditWriter->reconciliationExceptionSnapshot($exception),
        );

        return $exception;
    }

    private function objectDedupeKey(string $prefix, StripeSettlementObject $object): string
    {
        $mode = $object->livemode ? 'live' : 'test';

        return "{$prefix}:{$object->provider_account}:{$mode}:{$object->object_type}:{$object->provider_id}";
    }
}
