<?php

namespace App\Domains\Payment\Services;

use App\Domains\Payment\Exceptions\StatementHasOpenDiscrepanciesException;
use App\Domains\Payment\Exceptions\StatementImmutableException;
use App\Domains\Payment\Exceptions\StatementNotFiscalInvoiceException;
use App\Domains\Payment\Exceptions\UnsupportedCurrencyException;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Models\SettlementStatement;
use App\Domains\Payment\Models\SettlementStatementLine;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Support\CurrencyPrecision;
use App\Domains\Payment\Support\FinanceAuditActions;
use App\Domains\Payment\Support\FinanceAuditWriter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reconciled monthly settlement statement generator and lifecycle manager
 * (Spec 028, F4, OC-F-04, OC-F-07).
 *
 * Guarantees:
 *   - Strictly partitioned by (partner_id, currency, UTC calendar month).
 *   - Reads solely from immutable supplier_earning_ledger_entries (zero mutable aggregates).
 *   - Mandatory document_classification = 'settlement_statement_non_fiscal' (F5 gate).
 *   - UTC day-1 draft generation / UTC day-5 auto-issuance with hold on critical discrepancy.
 *   - Issued statements are locked with SHA-256 hash; corrections create v+1 superseding rows.
 */
final class SettlementStatementService
{
    public function __construct(
        private readonly FinanceAuditWriter $auditWriter,
    ) {}

    public function generateDraft(
        int $partnerId,
        string $currency,
        int $year,
        int $month,
        ?User $actor = null,
        string $documentClassification = SettlementStatement::CLASSIFICATION_NON_FISCAL,
    ): SettlementStatement {
        if ($documentClassification !== SettlementStatement::CLASSIFICATION_NON_FISCAL) {
            throw new StatementNotFiscalInvoiceException;
        }

        if ($year < 2024 || $year > 2100) {
            throw new InvalidArgumentException("Invalid statement period year [{$year}].");
        }

        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException("Invalid statement period month [{$month}].");
        }

        $normalizedCurrency = CurrencyPrecision::normalize($currency);
        $exponent = CurrencyPrecision::minorUnitExponent($currency);
        if ($normalizedCurrency === null || $exponent === null) {
            throw new UnsupportedCurrencyException("Unsupported or invalid currency [{$currency}].");
        }

        // Fast idempotency check for existing v1 statement.
        $existing = SettlementStatement::query()
            ->where('partner_id', $partnerId)
            ->where('currency', $normalizedCurrency)
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->where('version', 1)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $periodStart = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'UTC');
        $periodEndExclusive = $periodStart->addMonth();

        /** @var SettlementStatement $statement */
        $statement = DB::transaction(function () use ($partnerId, $normalizedCurrency, $exponent, $year, $month, $periodStart, $periodEndExclusive, $actor): SettlementStatement {
            $this->acquireAdvisoryLock("stmt:{$partnerId}:{$normalizedCurrency}:{$year}:{$month}");

            $lockedExisting = SettlementStatement::query()
                ->where('partner_id', $partnerId)
                ->where('currency', $normalizedCurrency)
                ->where('period_year', $year)
                ->where('period_month', $month)
                ->where('version', 1)
                ->first();

            if ($lockedExisting !== null) {
                return $lockedExisting;
            }

            return $this->auditWriter->withAuditedMutation(
                function () use ($partnerId, $normalizedCurrency, $exponent, $year, $month, $periodStart, $periodEndExclusive): SettlementStatement {
                    $computed = $this->computePeriodFigures($partnerId, $normalizedCurrency, $periodStart, $periodEndExclusive);
                    $hasCritical = $this->hasOpenCriticalDiscrepancy($partnerId, $normalizedCurrency, $periodEndExclusive);

                    $statement = SettlementStatement::create([
                        'statement_number' => $this->formatStatementNumber($year, $month, $partnerId, $normalizedCurrency, 1),
                        'partner_id' => $partnerId,
                        'currency' => $normalizedCurrency,
                        'minor_unit_exponent' => $exponent,
                        'period_year' => $year,
                        'period_month' => $month,
                        'period_start_utc' => $periodStart,
                        'period_end_exclusive_utc' => $periodEndExclusive,
                        'version' => 1,
                        'document_type' => SettlementStatement::TYPE_MONTHLY,
                        'document_classification' => SettlementStatement::CLASSIFICATION_NON_FISCAL,
                        'status' => SettlementStatement::STATUS_DRAFT,
                        'ledger_watermark_entry_id' => $computed['watermark_entry_id'],
                        'opening_balance_minor' => (int) $computed['opening_balance_minor'],
                        'gross_sales_minor' => (int) $computed['gross_sales_minor'],
                        'supplier_discounts_minor' => (int) $computed['supplier_discounts_minor'],
                        'commission_minor' => (int) $computed['commission_minor'],
                        'tax_withheld_minor' => (int) $computed['tax_withheld_minor'],
                        'refund_principal_minor' => (int) $computed['refund_principal_minor'],
                        'refund_commission_reversal_minor' => (int) $computed['refund_commission_reversal_minor'],
                        'dispute_loss_minor' => (int) $computed['dispute_loss_minor'],
                        'dispute_fee_minor' => (int) $computed['dispute_fee_minor'],
                        'held_dispute_minor' => (int) $computed['held_dispute_minor'],
                        'manual_adjustments_minor' => (int) $computed['manual_adjustments_minor'],
                        'transferred_to_connect_minor' => (int) $computed['transferred_to_connect_minor'],
                        'settled_bank_payout_minor' => (int) $computed['settled_bank_payout_minor'],
                        'closing_balance_minor' => (int) $computed['closing_balance_minor'],
                        'has_open_discrepancies' => $hasCritical,
                    ]);

                    $this->persistStatementLines($statement, $computed['entries']);

                    return $statement;
                },
                function (SettlementStatement $statement) use ($actor) {
                    $after = $this->auditWriter->statementSnapshot($statement);

                    return $actor !== null
                        ? $this->auditWriter->recordForActor($actor, FinanceAuditActions::STATEMENT_DRAFT_GENERATED, $statement, null, $after)
                        : $this->auditWriter->recordForSystem(FinanceAuditActions::STATEMENT_DRAFT_GENERATED, $statement, null, $after);
                },
            );
        });

        return $statement;
    }

    public function issueStatement(
        SettlementStatement $statement,
        ?User $actor = null,
        bool $autoIssue = false,
    ): SettlementStatement {
        if ($statement->status !== SettlementStatement::STATUS_DRAFT) {
            throw new StatementImmutableException("Statement [{$statement->statement_number}] is already [{$statement->status}].");
        }

        $periodEndUtc = CarbonImmutable::instance($statement->period_end_exclusive_utc)->utc();
        $hasCritical = $this->hasOpenCriticalDiscrepancy((int) $statement->partner_id, $statement->currency, $periodEndUtc);

        if ($hasCritical) {
            $before = $this->auditWriter->statementSnapshot($statement);
            $held = $this->auditWriter->withAuditedMutation(
                function () use ($statement): SettlementStatement {
                    $locked = SettlementStatement::query()->whereKey($statement->id)->lockForUpdate()->firstOrFail();
                    if ($locked->status !== SettlementStatement::STATUS_DRAFT) {
                        throw new StatementImmutableException("Statement [{$locked->statement_number}] is already [{$locked->status}].");
                    }
                    $locked->has_open_discrepancies = true;
                    $locked->save();

                    return $locked;
                },
                function (SettlementStatement $updated) use ($actor, $before) {
                    $after = $this->auditWriter->statementSnapshot($updated);

                    return $actor !== null
                        ? $this->auditWriter->recordForActor($actor, FinanceAuditActions::STATEMENT_HELD_DISCREPANCY, $updated, $before, $after)
                        : $this->auditWriter->recordForSystem(FinanceAuditActions::STATEMENT_HELD_DISCREPANCY, $updated, $before, $after);
                },
            );

            if ($autoIssue) {
                return $held;
            }

            throw new StatementHasOpenDiscrepanciesException(
                "Statement [{$held->statement_number}] is held due to open critical reconciliation discrepancies.",
            );
        }

        $before = $this->auditWriter->statementSnapshot($statement);

        return $this->auditWriter->withAuditedMutation(
            function () use ($statement, $actor): SettlementStatement {
                $locked = SettlementStatement::query()->whereKey($statement->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== SettlementStatement::STATUS_DRAFT) {
                    throw new StatementImmutableException("Statement [{$locked->statement_number}] is already [{$locked->status}].");
                }

                $lines = SettlementStatementLine::query()
                    ->where('statement_id', $locked->id)
                    ->orderBy('line_number')
                    ->get();

                $locked->has_open_discrepancies = false;
                $locked->status = SettlementStatement::STATUS_ISSUED;
                $locked->issued_by_user_id = $actor?->id;
                $locked->issued_at = Carbon::now('UTC');
                $locked->content_sha256 = $this->computeContentHash($locked, $lines);
                $locked->save();

                return $locked;
            },
            function (SettlementStatement $updated) use ($actor, $before) {
                $after = $this->auditWriter->statementSnapshot($updated);

                return $actor !== null
                    ? $this->auditWriter->recordForActor($actor, FinanceAuditActions::STATEMENT_ISSUED, $updated, $before, $after)
                    : $this->auditWriter->recordForSystem(FinanceAuditActions::STATEMENT_ISSUED, $updated, $before, $after);
            },
        );
    }

    public function createCorrectionStatement(
        SettlementStatement $issuedStatement,
        string $reason,
        ?User $actor = null,
        string $documentType = SettlementStatement::TYPE_ADJUSTMENT,
    ): SettlementStatement {
        if ($issuedStatement->status !== SettlementStatement::STATUS_ISSUED) {
            throw new StatementImmutableException('Only currently issued statements can be superseded by a correction statement.');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('A non-empty reason is required to issue a correction statement.');
        }

        if (! in_array($documentType, [SettlementStatement::TYPE_ADJUSTMENT, SettlementStatement::TYPE_CREDIT_ADJUSTMENT], true)) {
            throw new InvalidArgumentException("Invalid correction document type [{$documentType}].");
        }

        $periodStart = CarbonImmutable::instance($issuedStatement->period_start_utc)->utc();
        $periodEndExclusive = CarbonImmutable::instance($issuedStatement->period_end_exclusive_utc)->utc();
        $newVersion = (int) $issuedStatement->version + 1;

        return $this->auditWriter->withAuditedMutation(
            function () use ($issuedStatement, $reason, $actor, $documentType, $periodStart, $periodEndExclusive, $newVersion): SettlementStatement {
                $lockedPrev = SettlementStatement::query()->whereKey($issuedStatement->id)->lockForUpdate()->firstOrFail();
                if ($lockedPrev->status !== SettlementStatement::STATUS_ISSUED) {
                    throw new StatementImmutableException('Only currently issued statements can be superseded by a correction statement.');
                }

                $computed = $this->computePeriodFigures((int) $lockedPrev->partner_id, $lockedPrev->currency, $periodStart, $periodEndExclusive);
                $now = Carbon::now('UTC');

                $correction = new SettlementStatement([
                    'statement_number' => $this->formatStatementNumber(
                        (int) $lockedPrev->period_year,
                        (int) $lockedPrev->period_month,
                        (int) $lockedPrev->partner_id,
                        $lockedPrev->currency,
                        $newVersion,
                    ),
                    'partner_id' => $lockedPrev->partner_id,
                    'currency' => $lockedPrev->currency,
                    'minor_unit_exponent' => $lockedPrev->minor_unit_exponent,
                    'period_year' => $lockedPrev->period_year,
                    'period_month' => $lockedPrev->period_month,
                    'period_start_utc' => $periodStart,
                    'period_end_exclusive_utc' => $periodEndExclusive,
                    'version' => $newVersion,
                    'document_type' => $documentType,
                    'document_classification' => SettlementStatement::CLASSIFICATION_NON_FISCAL,
                    'status' => SettlementStatement::STATUS_ISSUED,
                    'supersedes_statement_id' => $lockedPrev->id,
                    'ledger_watermark_entry_id' => $computed['watermark_entry_id'],
                    'opening_balance_minor' => (int) $computed['opening_balance_minor'],
                    'gross_sales_minor' => (int) $computed['gross_sales_minor'],
                    'supplier_discounts_minor' => (int) $computed['supplier_discounts_minor'],
                    'commission_minor' => (int) $computed['commission_minor'],
                    'tax_withheld_minor' => (int) $computed['tax_withheld_minor'],
                    'refund_principal_minor' => (int) $computed['refund_principal_minor'],
                    'refund_commission_reversal_minor' => (int) $computed['refund_commission_reversal_minor'],
                    'dispute_loss_minor' => (int) $computed['dispute_loss_minor'],
                    'dispute_fee_minor' => (int) $computed['dispute_fee_minor'],
                    'held_dispute_minor' => (int) $computed['held_dispute_minor'],
                    'manual_adjustments_minor' => (int) $computed['manual_adjustments_minor'],
                    'transferred_to_connect_minor' => (int) $computed['transferred_to_connect_minor'],
                    'settled_bank_payout_minor' => (int) $computed['settled_bank_payout_minor'],
                    'closing_balance_minor' => (int) $computed['closing_balance_minor'],
                    'has_open_discrepancies' => false,
                    'issued_by_user_id' => $actor?->id,
                    'issued_at' => $now,
                    'notes' => substr($reason, 0, 1000),
                ]);

                // Compute hash from unsaved statement + projected lines before persisting immutable issued row.
                $draftLines = $this->buildLinePayloads($computed['entries']);
                $correction->content_sha256 = hash('sha256', json_encode([
                    'statement_number' => $correction->statement_number,
                    'partner_id' => (int) $correction->partner_id,
                    'currency' => $correction->currency,
                    'period_year' => (int) $correction->period_year,
                    'period_month' => (int) $correction->period_month,
                    'version' => (int) $correction->version,
                    'document_type' => $correction->document_type,
                    'document_classification' => $correction->document_classification,
                    'opening_balance_minor' => (string) (int) $correction->opening_balance_minor,
                    'gross_sales_minor' => (string) (int) $correction->gross_sales_minor,
                    'supplier_discounts_minor' => (string) (int) $correction->supplier_discounts_minor,
                    'commission_minor' => (string) (int) $correction->commission_minor,
                    'tax_withheld_minor' => (string) (int) $correction->tax_withheld_minor,
                    'refund_principal_minor' => (string) (int) $correction->refund_principal_minor,
                    'refund_commission_reversal_minor' => (string) (int) $correction->refund_commission_reversal_minor,
                    'dispute_loss_minor' => (string) (int) $correction->dispute_loss_minor,
                    'dispute_fee_minor' => (string) (int) $correction->dispute_fee_minor,
                    'manual_adjustments_minor' => (string) (int) $correction->manual_adjustments_minor,
                    'settled_bank_payout_minor' => (string) (int) $correction->settled_bank_payout_minor,
                    'closing_balance_minor' => (string) (int) $correction->closing_balance_minor,
                    'lines' => $draftLines,
                ], JSON_THROW_ON_ERROR));
                $correction->save();

                $this->persistStatementLines($correction, $computed['entries']);

                $lockedPrev->status = SettlementStatement::STATUS_SUPERSEDED;
                $lockedPrev->superseded_by_statement_id = $correction->id;
                $lockedPrev->superseded_at = $now;
                $lockedPrev->save();

                return $correction;
            },
            function (SettlementStatement $correction) use ($actor, $issuedStatement, $reason) {
                $after = $this->auditWriter->statementSnapshot($correction);
                $metadata = [
                    'supersedes_statement_id' => $issuedStatement->id,
                    'reason' => $reason,
                ];

                return $actor !== null
                    ? $this->auditWriter->recordForActor($actor, FinanceAuditActions::STATEMENT_CORRECTION_ISSUED, $correction, null, $after, $metadata)
                    : $this->auditWriter->recordForSystem(FinanceAuditActions::STATEMENT_CORRECTION_ISSUED, $correction, null, $after, $metadata);
            },
        );
    }

    /**
     * UTC day-1 schedule orchestrator (OC-F-04).
     *
     * @return list<SettlementStatement>
     */
    public function generateMonthlyDraftsForPreviousMonth(?CarbonInterface $nowUtc = null): array
    {
        $now = ($nowUtc !== null ? CarbonImmutable::instance($nowUtc) : CarbonImmutable::now('UTC'))->utc();
        $prevMonthStart = CarbonImmutable::create($now->year, $now->month, 1, 0, 0, 0, 'UTC')->subMonth();
        $prevMonthEnd = $prevMonthStart->addMonth();

        $pairs = DB::table('supplier_earning_ledger_entries')
            ->select('partner_id', 'currency')
            ->where('effective_at', '>=', $prevMonthStart)
            ->where('effective_at', '<', $prevMonthEnd)
            ->distinct()
            ->orderBy('partner_id')
            ->orderBy('currency')
            ->get();

        $generated = [];
        foreach ($pairs as $pair) {
            $generated[] = $this->generateDraft(
                partnerId: (int) $pair->partner_id,
                currency: (string) $pair->currency,
                year: $prevMonthStart->year,
                month: $prevMonthStart->month,
            );
        }

        return $generated;
    }

    /**
     * UTC day-5 auto-issuance orchestrator (OC-F-04).
     *
     * @return array{issued: list<SettlementStatement>, held_discrepancy: list<SettlementStatement>}
     */
    public function autoIssuePendingDraftsForPreviousMonth(?CarbonInterface $nowUtc = null): array
    {
        $now = ($nowUtc !== null ? CarbonImmutable::instance($nowUtc) : CarbonImmutable::now('UTC'))->utc();
        $prevMonthStart = CarbonImmutable::create($now->year, $now->month, 1, 0, 0, 0, 'UTC')->subMonth();

        $drafts = SettlementStatement::query()
            ->where('period_year', $prevMonthStart->year)
            ->where('period_month', $prevMonthStart->month)
            ->where('status', SettlementStatement::STATUS_DRAFT)
            ->orderBy('id')
            ->get();

        $issued = [];
        $held = [];
        foreach ($drafts as $draft) {
            $result = $this->issueStatement($draft, actor: null, autoIssue: true);
            if ($result->status === SettlementStatement::STATUS_ISSUED) {
                $issued[] = $result;
            } else {
                $held[] = $result;
            }
        }

        return [
            'issued' => $issued,
            'held_discrepancy' => $held,
        ];
    }

    /**
     * @return array{
     *     watermark_entry_id: ?int,
     *     entries: Collection<int, SupplierEarningLedgerEntry>,
     *     opening_balance_minor: string,
     *     gross_sales_minor: string,
     *     supplier_discounts_minor: string,
     *     commission_minor: string,
     *     tax_withheld_minor: string,
     *     refund_principal_minor: string,
     *     refund_commission_reversal_minor: string,
     *     dispute_loss_minor: string,
     *     dispute_fee_minor: string,
     *     held_dispute_minor: string,
     *     manual_adjustments_minor: string,
     *     transferred_to_connect_minor: string,
     *     settled_bank_payout_minor: string,
     *     closing_balance_minor: string
     * }
     */
    private function computePeriodFigures(
        int $partnerId,
        string $currency,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEndExclusive,
    ): array {
        $priorIssued = SettlementStatement::query()
            ->where('partner_id', $partnerId)
            ->where('currency', $currency)
            ->where('status', SettlementStatement::STATUS_ISSUED)
            ->where('period_end_exclusive_utc', '<=', $periodStart)
            ->orderByDesc('period_end_exclusive_utc')
            ->orderByDesc('version')
            ->first();

        $opening = $priorIssued !== null
            ? (string) (int) $priorIssued->closing_balance_minor
            : $this->computeOpeningBalanceFromLedger($partnerId, $currency, $periodStart);

        /** @var Collection<int, SupplierEarningLedgerEntry> $entries */
        $entries = SupplierEarningLedgerEntry::query()
            ->where('partner_id', $partnerId)
            ->where('currency', $currency)
            ->where('effective_at', '>=', $periodStart)
            ->where('effective_at', '<', $periodEndExclusive)
            ->orderBy('effective_at')
            ->orderBy('id')
            ->get();

        $gross = '0';
        $supplierDiscounts = '0';
        $commission = '0';
        $taxWithheld = '0';
        $refundPrincipal = '0';
        $refundCommissionReversal = '0';
        $disputeLoss = '0';
        $disputeFee = '0';
        $heldDispute = '0';
        $manualAdjustments = '0';
        $transferredToConnect = '0';
        $settledBankPayout = '0';

        foreach ($entries as $entry) {
            $amt = (string) (int) $entry->amount_minor;
            $type = $entry->entry_type;
            $dir = $entry->direction;

            match ($type) {
                'booking_gross_earning' => $gross = bcadd($gross, $amt, 0),
                'booking_supplier_discount' => $supplierDiscounts = bcadd($supplierDiscounts, $amt, 0),
                'booking_commission' => $commission = bcadd($commission, $amt, 0),
                'booking_tax_withholding' => $taxWithheld = bcadd($taxWithheld, $amt, 0),
                'refund_principal' => $refundPrincipal = bcadd($refundPrincipal, $amt, 0),
                'refund_commission_reversal' => $refundCommissionReversal = bcadd($refundCommissionReversal, $amt, 0),
                'dispute_hold' => $dir === SupplierEarningLedgerEntry::DIRECTION_CREDIT
                    ? $heldDispute = bcadd($heldDispute, $amt, 0)
                    : null,
                'dispute_release' => $dir === SupplierEarningLedgerEntry::DIRECTION_DEBIT
                    ? $heldDispute = bcsub($heldDispute, $amt, 0)
                    : null,
                'dispute_loss' => [
                    $disputeLoss = bcadd($disputeLoss, $amt, 0),
                    $heldDispute = bcsub($heldDispute, $amt, 0),
                ],
                'dispute_fee' => $disputeFee = bcadd($disputeFee, $amt, 0),
                'manual_adjustment' => $manualAdjustments = $dir === SupplierEarningLedgerEntry::DIRECTION_CREDIT
                    ? bcadd($manualAdjustments, $amt, 0)
                    : bcsub($manualAdjustments, $amt, 0),
                'transfer_to_connect' => $dir === SupplierEarningLedgerEntry::DIRECTION_CREDIT
                    ? $transferredToConnect = bcadd($transferredToConnect, $amt, 0)
                    : null,
                'transfer_reversal' => $transferredToConnect = bcsub($transferredToConnect, $amt, 0),
                'bank_payout_settled' => $settledBankPayout = bcadd($settledBankPayout, $amt, 0),
                default => null,
            };
        }

        if (bccomp($heldDispute, '0', 0) < 0) {
            $heldDispute = '0';
        }

        // Exact FR-F4-03 BCMath accounting identity (zero floats).
        $closing = $opening;
        $closing = bcadd($closing, $gross, 0);
        $closing = bcsub($closing, $supplierDiscounts, 0);
        $closing = bcsub($closing, $commission, 0);
        $closing = bcsub($closing, $taxWithheld, 0);
        $closing = bcsub($closing, $refundPrincipal, 0);
        $closing = bcadd($closing, $refundCommissionReversal, 0);
        $closing = bcsub($closing, $disputeLoss, 0);
        $closing = bcsub($closing, $disputeFee, 0);
        $closing = bcadd($closing, $manualAdjustments, 0);
        $closing = bcsub($closing, $settledBankPayout, 0);

        $lastEntry = $entries->last();

        return [
            'watermark_entry_id' => $lastEntry !== null ? (int) $lastEntry->id : null,
            'entries' => $entries,
            'opening_balance_minor' => $opening,
            'gross_sales_minor' => $gross,
            'supplier_discounts_minor' => $supplierDiscounts,
            'commission_minor' => $commission,
            'tax_withheld_minor' => $taxWithheld,
            'refund_principal_minor' => $refundPrincipal,
            'refund_commission_reversal_minor' => $refundCommissionReversal,
            'dispute_loss_minor' => $disputeLoss,
            'dispute_fee_minor' => $disputeFee,
            'held_dispute_minor' => $heldDispute,
            'manual_adjustments_minor' => $manualAdjustments,
            'transferred_to_connect_minor' => $transferredToConnect,
            'settled_bank_payout_minor' => $settledBankPayout,
            'closing_balance_minor' => $closing,
        ];
    }

    private function computeOpeningBalanceFromLedger(int $partnerId, string $currency, CarbonImmutable $beforeUtc): string
    {
        $entries = SupplierEarningLedgerEntry::query()
            ->where('partner_id', $partnerId)
            ->where('currency', $currency)
            ->where('effective_at', '<', $beforeUtc)
            ->get();

        $balance = '0';
        foreach ($entries as $entry) {
            $amt = (string) (int) $entry->amount_minor;
            $dir = $entry->direction;
            match ($entry->entry_type) {
                'booking_gross_earning', 'refund_commission_reversal' => $balance = bcadd($balance, $amt, 0),
                'booking_supplier_discount', 'booking_commission', 'booking_tax_withholding', 'refund_principal', 'dispute_loss', 'dispute_fee', 'bank_payout_settled' => $balance = bcsub($balance, $amt, 0),
                'manual_adjustment' => $balance = $dir === SupplierEarningLedgerEntry::DIRECTION_CREDIT
                    ? bcadd($balance, $amt, 0)
                    : bcsub($balance, $amt, 0),
                default => null,
            };
        }

        return $balance;
    }

    /** @param Collection<int, SupplierEarningLedgerEntry> $entries */
    private function persistStatementLines(SettlementStatement $statement, Collection $entries): void
    {
        $payloads = $this->buildLinePayloads($entries);
        foreach ($payloads as $payload) {
            SettlementStatementLine::create($payload + ['statement_id' => $statement->id]);
        }
    }

    /**
     * @param  Collection<int, SupplierEarningLedgerEntry>  $entries
     * @return list<array<string, mixed>>
     */
    private function buildLinePayloads(Collection $entries): array
    {
        $bookingIds = $entries->pluck('booking_id')->filter()->unique()->values()->all();
        $references = $bookingIds !== []
            ? DB::table('bookings')->whereIn('id', $bookingIds)->pluck('reference', 'id')->all()
            : [];

        $lines = [];
        $lineNumber = 1;
        foreach ($entries as $entry) {
            $lines[] = [
                'line_number' => $lineNumber++,
                'booking_id' => $entry->booking_id,
                'booking_reference' => $entry->booking_id !== null ? ($references[$entry->booking_id] ?? null) : null,
                'ledger_entry_id' => $entry->id,
                'settlement_object_id' => $entry->settlement_object_id,
                'line_type' => $entry->entry_type,
                'direction' => $entry->direction,
                'amount_minor' => (int) $entry->amount_minor,
                'currency' => $entry->currency,
                'provenance' => $entry->provenance,
                'description' => $entry->description,
                'effective_at' => $entry->effective_at,
            ];
        }

        return $lines;
    }

    /** @param Collection<int, SettlementStatementLine> $lines */
    private function computeContentHash(SettlementStatement $statement, Collection $lines): string
    {
        $linePayload = $lines->map(static fn (SettlementStatementLine $line): array => [
            'line_number' => (int) $line->line_number,
            'booking_id' => $line->booking_id,
            'booking_reference' => $line->booking_reference,
            'ledger_entry_id' => $line->ledger_entry_id,
            'settlement_object_id' => $line->settlement_object_id,
            'line_type' => $line->line_type,
            'direction' => $line->direction,
            'amount_minor' => (int) $line->amount_minor,
            'currency' => $line->currency,
            'provenance' => $line->provenance,
            'description' => $line->description,
            'effective_at' => CarbonImmutable::instance($line->effective_at)->utc()->toIso8601String(),
        ])->all();

        return hash('sha256', json_encode([
            'statement_number' => $statement->statement_number,
            'partner_id' => (int) $statement->partner_id,
            'currency' => $statement->currency,
            'period_year' => (int) $statement->period_year,
            'period_month' => (int) $statement->period_month,
            'version' => (int) $statement->version,
            'document_type' => $statement->document_type,
            'document_classification' => $statement->document_classification,
            'opening_balance_minor' => (string) (int) $statement->opening_balance_minor,
            'gross_sales_minor' => (string) (int) $statement->gross_sales_minor,
            'supplier_discounts_minor' => (string) (int) $statement->supplier_discounts_minor,
            'commission_minor' => (string) (int) $statement->commission_minor,
            'tax_withheld_minor' => (string) (int) $statement->tax_withheld_minor,
            'refund_principal_minor' => (string) (int) $statement->refund_principal_minor,
            'refund_commission_reversal_minor' => (string) (int) $statement->refund_commission_reversal_minor,
            'dispute_loss_minor' => (string) (int) $statement->dispute_loss_minor,
            'dispute_fee_minor' => (string) (int) $statement->dispute_fee_minor,
            'manual_adjustments_minor' => (string) (int) $statement->manual_adjustments_minor,
            'settled_bank_payout_minor' => (string) (int) $statement->settled_bank_payout_minor,
            'closing_balance_minor' => (string) (int) $statement->closing_balance_minor,
            'lines' => $linePayload,
        ], JSON_THROW_ON_ERROR));
    }

    private function hasOpenCriticalDiscrepancy(int $partnerId, string $currency, CarbonImmutable $periodEndExclusive): bool
    {
        return FinancialReconciliationException::query()
            ->where('partner_id', $partnerId)
            ->where('severity', FinancialReconciliationException::SEVERITY_CRITICAL)
            ->whereIn('status', [
                FinancialReconciliationException::STATUS_OPEN,
                FinancialReconciliationException::STATUS_INVESTIGATING,
            ])
            ->where(function ($query) use ($currency): void {
                $query->where('currency', $currency)
                    ->orWhereNull('currency');
            })
            ->where('first_detected_at', '<', $periodEndExclusive)
            ->exists();
    }

    private function formatStatementNumber(int $year, int $month, int $partnerId, string $currency, int $version): string
    {
        return sprintf('STMT-%04d%02d-P%d-%s-V%d', $year, $month, $partnerId, $currency, $version);
    }

    private function acquireAdvisoryLock(string $key): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$key]);
        }
    }
}
