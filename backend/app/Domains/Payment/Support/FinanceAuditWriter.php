<?php

namespace App\Domains\Payment\Support;

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\FinancialAdjustment;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Models\PartnerPerformanceTier;
use App\Domains\Payment\Models\SettlementStatement;
use App\Domains\Payment\Models\SettlementStatementLine;
use App\Domains\Payment\Models\StripeSettlementObject;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Fail-closed governance audit writer for Phase F finance mutations (Spec 028).
 *
 * Mirrors PartnerTeamAuditWriter: validates action catalog and morph alias
 * lengths, redacts sensitive/PII keys recursively, and vetoes the surrounding
 * transaction with HTTP 503 when the append-only audit row cannot be persisted.
 */
final class FinanceAuditWriter
{
    /** @var list<string> */
    public const FORBIDDEN_KEYS = [
        'email',
        'phone',
        'traveler_name',
        'traveler_email',
        'traveler_phone',
        'password',
        'token',
        'secret',
        'iban',
        'account_number',
    ];

    public function __construct(private readonly GovernanceAuditService $audit) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>  $metadata
     */
    public function recordForActor(
        User $actor,
        string $action,
        CommissionRule|PartnerPerformanceTier|BookingCommissionSnapshot|SupplierEarningLedgerEntry|StripeSettlementObject|FinancialReconciliationException|SettlementStatement|SettlementStatementLine|FinancialAdjustment $target,
        ?array $before = null,
        ?array $after = null,
        array $metadata = [],
    ): GovernanceAuditLog {
        $this->assertValidAction($action);
        $this->assertActorTypeLength($actor);
        $this->assertTargetTypeLength($target);

        $entry = $this->audit->log(
            $actor,
            $action,
            $target,
            before: $this->sanitizePayload($before),
            after: $this->sanitizePayload($after),
            metadata: $this->sanitizePayload($metadata) ?? [],
        );

        return $this->assertPersisted($entry);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>  $metadata
     */
    public function recordForSystem(
        string $action,
        CommissionRule|PartnerPerformanceTier|BookingCommissionSnapshot|SupplierEarningLedgerEntry|StripeSettlementObject|FinancialReconciliationException|SettlementStatement|SettlementStatementLine|FinancialAdjustment $target,
        ?array $before = null,
        ?array $after = null,
        array $metadata = [],
    ): GovernanceAuditLog {
        $this->assertValidAction($action);
        $this->assertTargetTypeLength($target);

        $entry = $this->audit->logSystem(
            $action,
            $target,
            before: $this->sanitizePayload($before),
            after: $this->sanitizePayload($after),
            metadata: $this->sanitizePayload($metadata) ?? [],
        );

        return $this->assertPersisted($entry);
    }

    /**
     * Execute a mutation and its audit append atomically. Any audit failure
     * vetoes the mutation with HTTP 503 and rolls the transaction back.
     *
     * @template T
     *
     * @param  callable(): T  $mutation
     * @param  callable(T): mixed  $auditCallback
     * @return T
     */
    public function withAuditedMutation(callable $mutation, callable $auditCallback): mixed
    {
        return DB::transaction(function () use ($mutation, $auditCallback): mixed {
            $result = $mutation();

            try {
                $entry = $auditCallback($result);
            } catch (ServiceUnavailableHttpException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw new ServiceUnavailableHttpException(
                    null,
                    'The finance governance audit entry could not be recorded.',
                    $e,
                );
            }

            if (! $entry instanceof GovernanceAuditLog || ! $entry->exists) {
                throw new ServiceUnavailableHttpException(
                    null,
                    'The finance governance audit entry could not be recorded.',
                );
            }

            return $result;
        });
    }

    /**
     * @param  array<array-key, mixed>|null  $payload
     * @return array<array-key, mixed>|null
     */
    public function sanitizePayload(?array $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        $clean = [];
        foreach ($payload as $key => $value) {
            if (in_array(strtolower((string) $key), self::FORBIDDEN_KEYS, true)) {
                continue;
            }

            $clean[$key] = is_array($value)
                ? $this->sanitizePayload($value)
                : $value;
        }

        return $clean;
    }

    /** @return array<string, mixed> */
    public function ruleSnapshot(CommissionRule $rule): array
    {
        return [
            'rule_code' => $rule->rule_code,
            'version' => (int) $rule->version,
            'scope_type' => $rule->scope_type,
            'partner_id' => $rule->partner_id,
            'tour_id' => $rule->tour_id,
            'tier_code' => $rule->tier_code,
            'rate_bps' => (int) $rule->rate_bps,
            'commission_base_policy' => $rule->commission_base_policy,
            'partial_refund_policy' => $rule->partial_refund_policy,
            'status' => $rule->status,
            'effective_from' => $rule->effective_from->toIso8601String(),
            'effective_until' => $rule->effective_until?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function tierSnapshot(PartnerPerformanceTier $tier): array
    {
        return [
            'partner_id' => (int) $tier->partner_id,
            'tier_code' => $tier->tier_code,
            'status' => $tier->status,
            'evaluation_period_start' => $tier->evaluation_period_start->toIso8601String(),
            'evaluation_period_end' => $tier->evaluation_period_end->toIso8601String(),
            'effective_from' => $tier->effective_from->toIso8601String(),
            'effective_until' => $tier->effective_until?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function ledgerEntrySnapshot(SupplierEarningLedgerEntry $entry): array
    {
        return [
            'partner_id' => (int) $entry->partner_id,
            'booking_id' => $entry->booking_id,
            'entry_type' => $entry->entry_type,
            'direction' => $entry->direction,
            'balance_bucket' => $entry->balance_bucket,
            'amount_minor' => (string) (int) $entry->amount_minor,
            'currency' => $entry->currency,
            'provenance' => $entry->provenance,
            'reverses_entry_id' => $entry->reverses_entry_id,
        ];
    }

    /** @return array<string, mixed> */
    public function settlementObjectSnapshot(StripeSettlementObject $object): array
    {
        return [
            'provider_account' => $object->provider_account,
            'livemode' => (bool) $object->livemode,
            'object_type' => $object->object_type,
            'provider_id' => $object->provider_id,
            'partner_id' => $object->partner_id,
            'booking_id' => $object->booking_id,
            'status' => $object->status,
            'status_rank' => (int) $object->status_rank,
            'amount_minor' => (string) (int) $object->amount_minor,
            'fee_minor' => $object->fee_minor !== null ? (string) (int) $object->fee_minor : null,
            'currency' => $object->currency,
            'is_conflicting' => (bool) $object->is_conflicting,
        ];
    }

    /** @return array<string, mixed> */
    public function reconciliationExceptionSnapshot(FinancialReconciliationException $exception): array
    {
        return [
            'dedupe_key' => $exception->dedupe_key,
            'exception_type' => $exception->exception_type,
            'severity' => $exception->severity,
            'status' => $exception->status,
            'partner_id' => $exception->partner_id,
            'booking_id' => $exception->booking_id,
            'settlement_object_id' => $exception->settlement_object_id,
            'currency' => $exception->currency,
            'expected_amount_minor' => $exception->expected_amount_minor !== null ? (string) (int) $exception->expected_amount_minor : null,
            'observed_amount_minor' => $exception->observed_amount_minor !== null ? (string) (int) $exception->observed_amount_minor : null,
            'delta_minor' => $exception->delta_minor !== null ? (string) (int) $exception->delta_minor : null,
            'occurrence_count' => (int) $exception->occurrence_count,
        ];
    }

    /** @return array<string, mixed> */
    public function statementSnapshot(SettlementStatement $statement): array
    {
        return [
            'statement_number' => $statement->statement_number,
            'partner_id' => (int) $statement->partner_id,
            'currency' => $statement->currency,
            'period_year' => (int) $statement->period_year,
            'period_month' => (int) $statement->period_month,
            'version' => (int) $statement->version,
            'document_type' => $statement->document_type,
            'document_classification' => $statement->document_classification,
            'status' => $statement->status,
            'has_open_discrepancies' => (bool) $statement->has_open_discrepancies,
            'opening_balance_minor' => (string) (int) $statement->opening_balance_minor,
            'closing_balance_minor' => (string) (int) $statement->closing_balance_minor,
            'content_sha256' => $statement->content_sha256,
        ];
    }

    private function assertValidAction(string $action): void
    {
        if (! FinanceAuditActions::isValid($action)) {
            throw new InvalidArgumentException("Unknown or overlong finance audit action [{$action}].");
        }
    }

    private function assertActorTypeLength(User $actor): void
    {
        if (strlen($actor->getMorphClass()) > FinanceAuditActions::MAX_ACTOR_TYPE_LENGTH) {
            throw new InvalidArgumentException('Finance audit actor_type exceeds the maximum length.');
        }
    }

    /** @return array<string, mixed> */
    public function adjustmentSnapshot(FinancialAdjustment $adjustment): array
    {
        return [
            'adjustment_reference' => $adjustment->adjustment_reference,
            'partner_id' => (int) $adjustment->partner_id,
            'booking_id' => $adjustment->booking_id,
            'reconciliation_exception_id' => $adjustment->reconciliation_exception_id,
            'direction' => $adjustment->direction,
            'balance_bucket' => $adjustment->balance_bucket,
            'amount_minor' => (string) (int) $adjustment->amount_minor,
            'currency' => $adjustment->currency,
            'minor_unit_exponent' => (int) $adjustment->minor_unit_exponent,
            'reason_code' => $adjustment->reason_code,
            'status' => $adjustment->status,
            'proposed_by_user_id' => (int) $adjustment->proposed_by_user_id,
            'reviewed_by_user_id' => $adjustment->reviewed_by_user_id,
            'posted_ledger_entry_id' => $adjustment->posted_ledger_entry_id,
        ];
    }

    private function assertTargetTypeLength(CommissionRule|PartnerPerformanceTier|BookingCommissionSnapshot|SupplierEarningLedgerEntry|StripeSettlementObject|FinancialReconciliationException|SettlementStatement|SettlementStatementLine|FinancialAdjustment $target): void
    {
        if (strlen($target->getMorphClass()) > FinanceAuditActions::MAX_TARGET_TYPE_LENGTH) {
            throw new InvalidArgumentException('Finance audit target_type exceeds the maximum length.');
        }
    }

    private function assertPersisted(GovernanceAuditLog $entry): GovernanceAuditLog
    {
        if (! $entry->exists) {
            throw new ServiceUnavailableHttpException(
                null,
                'The finance governance audit entry could not be recorded.',
            );
        }

        return $entry;
    }
}
