<?php

namespace Tests\Feature\Payment;

use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\FinancialAdjustment;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Models\PartnerPerformanceTier;
use App\Domains\Payment\Models\SettlementStatement;
use App\Domains\Payment\Models\SettlementStatementLine;
use App\Domains\Payment\Models\StripeSettlementObject;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * PostgreSQL schema invariants for the eight additive Phase F migrations (Spec 028).
 *
 * Manages schema state directly against the disposable `bookly_test` database
 * rather than wrapping DDL inside RefreshDatabase transactions. Every test
 * leaves a clean, empty, fully migrated schema in place.
 */
class PhaseFMigrationInvariantsTest extends TestCase
{
    private const PHASE_F_MIGRATIONS = [
        '2026_12_31_000001_create_commission_rules_table',
        '2026_12_31_000002_create_partner_performance_tiers_table',
        '2026_12_31_000003_create_booking_commission_snapshots_table',
        '2026_12_31_000004_create_supplier_earning_ledger_entries_table',
        '2026_12_31_000005_create_stripe_settlement_objects_table',
        '2026_12_31_000006_create_settlement_statements_tables',
        '2026_12_31_000007_create_financial_adjustments_table',
        '2026_12_31_000008_create_financial_reconciliation_exceptions_table',
    ];

    private const BASELINE_CUTOFF = '2026_12_28_000004_backfill_partner_owner_memberships';

    protected function setUp(): void
    {
        parent::setUp();

        $exit = Artisan::call('migrate:fresh', ['--force' => true]);
        if ($exit !== 0) {
            throw new RuntimeException('migrate:fresh failed: ' . Artisan::output());
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->app)) {
                $exit = Artisan::call('migrate:fresh', ['--force' => true]);
                if ($exit !== 0) {
                    throw new RuntimeException('tearDown migrate:fresh failed: ' . Artisan::output());
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_fresh_install_exposes_all_nine_tables_constraints_indexes_and_triggers(): void
    {
        $tables = [
            'commission_rules',
            'partner_performance_tiers',
            'booking_commission_snapshots',
            'supplier_earning_ledger_entries',
            'stripe_settlement_objects',
            'settlement_statements',
            'settlement_statement_lines',
            'financial_adjustments',
            'financial_reconciliation_exceptions',
        ];

        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), "Expected table [{$table}] to exist.");
        }

        // Unique constraints.
        $this->assertConstraintExists('uq_cr_code_version', 'u');
        $this->assertConstraintExists('uq_bcs_booking', 'u');
        $this->assertConstraintExists('uq_sele_idempotency_key', 'u');
        $this->assertConstraintExists('stripe_settlement_identity_unique', 'u');
        $this->assertConstraintExists('uq_ss_statement_number', 'u');
        $this->assertConstraintExists('uq_ss_partner_currency_period_version', 'u');
        $this->assertConstraintExists('uq_ssl_statement_line', 'u');
        $this->assertConstraintExists('uq_fa_reference', 'u');
        $this->assertConstraintExists('uq_fa_idempotency_key', 'u');
        $this->assertConstraintExists('uq_fa_posted_ledger_entry', 'u');
        $this->assertConstraintExists('uq_fre_dedupe_key', 'u');

        // Exclusion constraints (btree_gist).
        $this->assertConstraintExists('commission_rules_no_active_overlap', 'x');
        $this->assertConstraintExists('partner_performance_tiers_no_active_overlap', 'x');

        // Key check constraints.
        $this->assertConstraintExists('ck_cr_scope_consistency', 'c');
        $this->assertConstraintExists('ck_cr_rate_bps', 'c');
        $this->assertConstraintExists('ck_ppt_prospective', 'c');
        $this->assertConstraintExists('ck_bcs_destination_channel', 'c');
        $this->assertConstraintExists('ck_bcs_amounts_non_negative', 'c');
        $this->assertConstraintExists('ck_sele_manual_adjustment_link', 'c');
        $this->assertConstraintExists('ck_sele_reversal_link', 'c');
        $this->assertConstraintExists('ck_ss_document_classification', 'c');
        $this->assertConstraintExists('ck_ss_issued_fields', 'c');
        $this->assertConstraintExists('ck_ss_correction_version', 'c');
        $this->assertConstraintExists('ck_fa_maker_checker', 'c');
        $this->assertConstraintExists('ck_fa_approved_posting', 'c');
        $this->assertConstraintExists('ck_fre_occurrence_count', 'c');

        // Cross-table FKs added in later migrations.
        $this->assertConstraintExists('fk_sele_settlement_object', 'f');
        $this->assertConstraintExists('fk_sele_adjustment', 'f');
        $this->assertConstraintExists('fk_fa_reconciliation_exception', 'f');

        // Secondary & partial indexes.
        $this->assertIndexExists('ix_cr_status_scope_window');
        $this->assertIndexExists('ix_ppt_partner_status_window');
        $this->assertIndexExists('ix_bcs_partner_calculated');
        $this->assertIndexExists('ix_sele_partner_currency_effective');
        $this->assertIndexExists('ix_sele_provider_effect');
        $this->assertIndexExists('ix_sso_partner_type_currency_created');
        $this->assertIndexExists('ix_fre_status_severity_detected');

        // Enabled PostgreSQL immutability triggers.
        foreach ([
            'trg_commission_rules_immutability',
            'trg_commission_rules_snapshot_guard',
            'trg_bcs_append_only',
            'trg_sele_append_only',
            'trg_ss_immutability',
            'trg_ssl_append_only',
        ] as $trigger) {
            $this->assertTriggerEnabled($trigger);
        }
    }

    public function test_unique_check_exclusion_fk_and_maker_checker_sqlstates(): void
    {
        $f = $this->seedFixtureGraph();

        // 23505 — Unique violations.
        $this->assertSqlState('23505', function () use ($f): void {
            DB::table('commission_rules')->insert($this->commissionRuleRow($f['maker_id'], [
                'rule_code' => 'DEFAULT',
                'version' => 1,
                'status' => 'draft',
            ]));
        }, 'duplicate commission_rules (rule_code, version)');

        $this->assertSqlState('23505', function () use ($f): void {
            DB::table('booking_commission_snapshots')->insert($this->snapshotRow(
                $f['booking_id'],
                $f['partner_id'],
                $f['tour_id'],
                $f['active_rule_id'],
            ));
        }, 'duplicate booking_commission_snapshots.booking_id');

        $this->assertSqlState('23505', function () use ($f): void {
            DB::table('supplier_earning_ledger_entries')->insert($this->ledgerRow(
                $f['partner_id'],
                $f['booking_id'],
                $f['snapshot_id'],
                ['idempotency_key' => $f['ledger_idem']],
            ));
        }, 'duplicate supplier_earning_ledger_entries.idempotency_key');

        $this->assertSqlState('23505', function () use ($f): void {
            DB::table('stripe_settlement_objects')->insert($this->settlementObjectRow(
                $f['partner_id'],
                $f['booking_id'],
                ['provider_id' => $f['transfer_provider_id']],
            ));
        }, 'duplicate stripe_settlement_objects identity');

        $this->assertSqlState('23505', function () use ($f): void {
            DB::table('settlement_statements')->insert($this->statementRow($f['partner_id'], [
                'statement_number' => 'STMT-DUP-' . Str::random(6),
                'period_year' => 2026,
                'period_month' => 12,
                'version' => 1,
            ]));
        }, 'duplicate settlement_statements partition/version');

        $this->assertSqlState('23505', function () use ($f): void {
            DB::table('financial_adjustments')->insert($this->adjustmentRow(
                $f['partner_id'],
                $f['maker_id'],
                ['idempotency_key' => $f['adjustment_idem']],
            ));
        }, 'duplicate financial_adjustments.idempotency_key');

        $this->assertSqlState('23505', function () use ($f): void {
            DB::table('financial_reconciliation_exceptions')->insert($this->exceptionRow([
                'dedupe_key' => $f['exception_dedupe'],
            ]));
        }, 'duplicate financial_reconciliation_exceptions.dedupe_key');

        // 23514 — Check violations.
        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('commission_rules')->insert($this->commissionRuleRow($f['maker_id'], [
                'rule_code' => 'BAD-RATE-LOW',
                'rate_bps' => -1,
            ]));
        }, 'negative rate_bps');

        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('commission_rules')->insert($this->commissionRuleRow($f['maker_id'], [
                'rule_code' => 'BAD-RATE-HIGH',
                'rate_bps' => 10001,
            ]));
        }, 'rate_bps above 10000');

        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('commission_rules')->insert($this->commissionRuleRow($f['maker_id'], [
                'rule_code' => 'BAD-SCOPE',
                'scope_type' => 'platform_default',
                'partner_id' => $f['partner_id'],
            ]));
        }, 'invalid commission_rules scope consistency');

        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('partner_performance_tiers')->insert([
                'partner_id' => $f['partner_id'],
                'tier_code' => 'GOLD',
                'evaluation_period_start' => '2026-10-01T00:00:00Z',
                'evaluation_period_end' => '2026-12-01T00:00:00Z',
                'metrics_snapshot' => json_encode(['completed' => 10]),
                'effective_from' => '2026-11-15T00:00:00Z',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 'retroactive partner_performance_tiers');

        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('booking_commission_snapshots')->insert($this->snapshotRow(
                $f['booking_2_id'],
                $f['partner_id'],
                $f['tour_id'],
                $f['active_rule_id'],
                [
                    'settlement_channel' => 'stripe_destination_charge',
                    'destination_account_id' => null,
                ],
            ));
        }, 'destination charge missing destination_account_id');

        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('supplier_earning_ledger_entries')->insert($this->ledgerRow(
                $f['partner_id'],
                $f['booking_id'],
                $f['snapshot_id'],
                ['amount_minor' => 0],
            ));
        }, 'non-positive ledger amount_minor');

        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('supplier_earning_ledger_entries')->insert($this->ledgerRow(
                $f['partner_id'],
                $f['booking_id'],
                $f['snapshot_id'],
                ['currency' => 'eur'],
            ));
        }, 'lowercase invalid currency');

        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('supplier_earning_ledger_entries')->insert($this->ledgerRow(
                $f['partner_id'],
                $f['booking_id'],
                $f['snapshot_id'],
                [
                    'entry_type' => 'manual_adjustment',
                    'provenance' => 'verified_provider_effect',
                    'adjustment_id' => null,
                ],
            ));
        }, 'manual_adjustment without adjustment_id/provenance');

        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('supplier_earning_ledger_entries')->insert($this->ledgerRow(
                $f['partner_id'],
                $f['booking_id'],
                $f['snapshot_id'],
                [
                    'entry_type' => 'reversal',
                    'reverses_entry_id' => null,
                ],
            ));
        }, 'reversal without reverses_entry_id');

        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('settlement_statements')->insert($this->statementRow($f['partner_id'], [
                'statement_number' => 'STMT-FISCAL-' . Str::random(6),
                'period_month' => 11,
                'document_classification' => 'tax_invoice',
            ]));
        }, 'non-fiscal classification F5 gate');

        // Maker/Checker DB CHECK enforcement (self-review forbidden).
        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('financial_adjustments')->insert($this->adjustmentRow(
                $f['partner_id'],
                $f['maker_id'],
                [
                    'reviewed_by_user_id' => $f['maker_id'],
                    'reviewed_at' => now()->toIso8601String(),
                ],
            ));
        }, 'Maker/Checker self-review on financial_adjustments');

        $this->assertSqlState('23514', function () use ($f): void {
            DB::table('financial_adjustments')
                ->where('id', $f['adjustment_id'])
                ->update([
                    'status' => 'approved',
                    'reviewed_by_user_id' => $f['checker_id'],
                    'reviewed_at' => now()->toIso8601String(),
                    'posted_ledger_entry_id' => null,
                ]);
        }, 'approved adjustment without posted_ledger_entry_id');

        // 23P01 — EXCLUDE USING gist overlap rejection on active commission rules and tiers.
        $this->assertSqlState('23P01', function () use ($f): void {
            DB::table('commission_rules')->insert($this->commissionRuleRow($f['maker_id'], [
                'rule_code' => 'DEFAULT-OVERLAP',
                'scope_type' => 'platform_default',
                'status' => 'active',
                'effective_from' => '2026-12-15T00:00:00Z',
                'effective_until' => '2027-02-01T00:00:00Z',
            ]));
        }, 'overlapping active platform_default commission rule');

        // Adjacent non-overlapping window [end, next) and different scope MUST succeed.
        DB::table('commission_rules')->insert($this->commissionRuleRow($f['maker_id'], [
            'rule_code' => 'DEFAULT-ADJACENT',
            'scope_type' => 'platform_default',
            'status' => 'active',
            'effective_from' => '2027-01-01T00:00:00Z',
            'effective_until' => '2027-02-01T00:00:00Z',
        ]));

        DB::table('commission_rules')->insert($this->commissionRuleRow($f['maker_id'], [
            'rule_code' => 'SUP-OVERRIDE',
            'scope_type' => 'supplier_override',
            'partner_id' => $f['partner_id'],
            'rate_bps' => 1000,
            'status' => 'active',
            'effective_from' => '2026-12-01T00:00:00Z',
            'effective_until' => '2027-01-01T00:00:00Z',
        ]));

        $this->assertSqlState('23P01', function () use ($f): void {
            DB::table('partner_performance_tiers')->insert([
                'partner_id' => $f['partner_id'],
                'tier_code' => 'PLATINUM',
                'evaluation_period_start' => '2026-09-01T00:00:00Z',
                'evaluation_period_end' => '2026-11-30T00:00:00Z',
                'metrics_snapshot' => json_encode(['completed' => 50]),
                'effective_from' => '2026-12-15T00:00:00Z',
                'effective_until' => '2027-03-01T00:00:00Z',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 'overlapping active partner_performance_tiers');

        // 23503 — ON DELETE RESTRICT FK violations.
        $this->assertSqlState('23503', function () use ($f): void {
            DB::table('partners')->where('id', $f['partner_id'])->delete();
        }, 'RESTRICT delete referenced partner');

        $this->assertSqlState('23503', function () use ($f): void {
            DB::table('tours')->where('id', $f['tour_id'])->delete();
        }, 'RESTRICT delete referenced tour');

        $this->assertSqlState('23503', function () use ($f): void {
            DB::table('bookings')->where('id', $f['booking_id'])->delete();
        }, 'RESTRICT delete referenced booking');

        $this->assertSqlState('23503', function () use ($f): void {
            DB::table('stripe_settlement_objects')->where('id', $f['transfer_id'])->delete();
        }, 'RESTRICT delete referenced stripe_settlement_object');

        // Insert a ledger entry referencing adjustment_id so RESTRICT FK is exercised.
        DB::table('supplier_earning_ledger_entries')->insert($this->ledgerRow(
            $f['partner_id'],
            $f['booking_id'],
            $f['snapshot_id'],
            [
                'entry_type' => 'manual_adjustment',
                'provenance' => 'approved_manual_adjustment',
                'adjustment_id' => $f['adjustment_id'],
            ],
        ));

        $this->assertSqlState('23503', function () use ($f): void {
            DB::table('financial_adjustments')->where('id', $f['adjustment_id'])->delete();
        }, 'RESTRICT delete referenced financial_adjustment');

        $this->assertSqlState('23503', function () use ($f): void {
            DB::table('financial_reconciliation_exceptions')->where('id', $f['exception_id'])->delete();
        }, 'RESTRICT delete referenced financial_reconciliation_exception');
    }

    public function test_append_only_and_conditional_immutability_triggers_veto_with_55000(): void
    {
        $f = $this->seedFixtureGraph();

        // booking_commission_snapshots — UPDATE and DELETE vetoed (55000).
        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('booking_commission_snapshots')->where('id', $f['snapshot_id'])->update(['rate_bps' => 500]);
        }, 'UPDATE booking_commission_snapshots');

        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('booking_commission_snapshots')->where('id', $f['snapshot_id'])->delete();
        }, 'DELETE booking_commission_snapshots');

        // supplier_earning_ledger_entries — UPDATE and DELETE vetoed (55000).
        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('supplier_earning_ledger_entries')->where('id', $f['ledger_id'])->update(['amount_minor' => 99999]);
        }, 'UPDATE supplier_earning_ledger_entries');

        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('supplier_earning_ledger_entries')->where('id', $f['ledger_id'])->delete();
        }, 'DELETE supplier_earning_ledger_entries');

        // settlement_statement_lines — UPDATE and DELETE vetoed (55000).
        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('settlement_statement_lines')->where('id', $f['statement_line_id'])->update(['amount_minor' => 1]);
        }, 'UPDATE settlement_statement_lines');

        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('settlement_statement_lines')->where('id', $f['statement_line_id'])->delete();
        }, 'DELETE settlement_statement_lines');

        // active commission_rules — core mutation and DELETE vetoed (55000).
        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('commission_rules')->where('id', $f['active_rule_id'])->update(['rate_bps' => 2500]);
        }, 'UPDATE active commission_rules rate_bps');

        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('commission_rules')->where('id', $f['active_rule_id'])->delete();
        }, 'DELETE commission_rules');

        // snapshot-referenced draft commission_rules — core mutation vetoed by snapshot guard (55000).
        $draftRuleId = DB::table('commission_rules')->insertGetId($this->commissionRuleRow($f['maker_id'], [
            'rule_code' => 'REF-DRAFT',
            'status' => 'draft',
        ]));
        DB::table('booking_commission_snapshots')->insert($this->snapshotRow(
            $f['booking_2_id'],
            $f['partner_id'],
            $f['tour_id'],
            $draftRuleId,
        ));
        $this->assertSqlState('55000', function () use ($draftRuleId): void {
            DB::table('commission_rules')->where('id', $draftRuleId)->update(['rate_bps' => 1234]);
        }, 'UPDATE snapshot-referenced commission_rules rate_bps');

        // Allowed active -> superseded transition on commission_rules; then superseded is locked.
        DB::table('commission_rules')->where('id', $f['active_rule_id'])->update([
            'status' => 'superseded',
            'notice_sent_at' => now()->toIso8601String(),
        ]);
        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('commission_rules')->where('id', $f['active_rule_id'])->update(['notice_sent_at' => now()->addDay()->toIso8601String()]);
        }, 'UPDATE superseded commission_rules');

        // issued settlement_statements — monetary mutation and DELETE vetoed (55000).
        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('settlement_statements')->where('id', $f['statement_id'])->update(['gross_sales_minor' => 999999]);
        }, 'UPDATE issued settlement_statements gross_sales_minor');

        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('settlement_statements')->where('id', $f['statement_id'])->delete();
        }, 'DELETE issued settlement_statements');

        // Allowed issued -> superseded transition on settlement_statements; then superseded is locked.
        $v2Id = DB::table('settlement_statements')->insertGetId($this->statementRow($f['partner_id'], [
            'statement_number' => 'STMT-202612-V2',
            'period_year' => 2026,
            'period_month' => 12,
            'version' => 2,
            'document_type' => 'adjustment_statement',
            'status' => 'issued',
            'supersedes_statement_id' => $f['statement_id'],
            'content_sha256' => hash('sha256', 'v2-body'),
            'issued_by_user_id' => $f['checker_id'],
            'issued_at' => now()->toIso8601String(),
            'notes' => 'Late reconciliation adjustment',
        ]));

        DB::table('settlement_statements')->where('id', $f['statement_id'])->update([
            'status' => 'superseded',
            'superseded_by_statement_id' => $v2Id,
            'superseded_at' => now()->toIso8601String(),
        ]);

        $this->assertSqlState('55000', function () use ($f): void {
            DB::table('settlement_statements')->where('id', $f['statement_id'])->update(['notes' => 'tamper']);
        }, 'UPDATE superseded settlement_statements');
    }

    public function test_eloquent_models_enforce_append_only_guards_and_relationships(): void
    {
        $f = $this->seedFixtureGraph();

        $rule = CommissionRule::findOrFail($f['active_rule_id']);
        $rule->rate_bps = 2000;
        $this->assertFalse($rule->save());
        $this->assertFalse($rule->delete());

        $snapshot = BookingCommissionSnapshot::findOrFail($f['snapshot_id']);
        $snapshot->rate_bps = 999;
        $this->assertFalse($snapshot->save());
        $this->assertFalse($snapshot->delete());
        $this->assertSame($f['active_rule_id'], $snapshot->commissionRule?->id);
        $this->assertSame($f['booking_id'], $snapshot->booking?->id);
        $this->assertCount(1, $snapshot->ledgerEntries);

        $ledger = SupplierEarningLedgerEntry::findOrFail($f['ledger_id']);
        $ledger->amount_minor = 1;
        $this->assertFalse($ledger->save());
        $this->assertFalse($ledger->delete());
        $this->assertSame($f['transfer_id'], $ledger->settlementObject?->id);

        $tier = PartnerPerformanceTier::findOrFail($f['tier_id']);
        $this->assertFalse($tier->delete());
        $this->assertIsArray($tier->metrics_snapshot);

        $transfer = StripeSettlementObject::findOrFail($f['transfer_id']);
        $this->assertFalse($transfer->delete());
        $this->assertIsBool($transfer->livemode);

        $statement = SettlementStatement::findOrFail($f['statement_id']);
        $statement->gross_sales_minor = 99999;
        $this->assertFalse($statement->save());
        $this->assertFalse($statement->delete());
        $this->assertCount(1, $statement->lines);

        $line = SettlementStatementLine::findOrFail($f['statement_line_id']);
        $line->amount_minor = 1;
        $this->assertFalse($line->save());
        $this->assertFalse($line->delete());

        $adjustment = FinancialAdjustment::findOrFail($f['adjustment_id']);
        $this->assertFalse($adjustment->delete());
        $this->assertSame($f['exception_id'], $adjustment->reconciliationException?->id);

        $exception = FinancialReconciliationException::findOrFail($f['exception_id']);
        $this->assertFalse($exception->delete());
        $this->assertCount(1, $exception->adjustments);
    }

    public function test_upgrade_empty_rollback_reapply_and_populated_fail_closed_down(): void
    {
        // Roll back to pre-Phase-F baseline (empty Phase F tables).
        $exit = Artisan::call('migrate:rollback', ['--step' => count(self::PHASE_F_MIGRATIONS), '--force' => true]);
        $this->assertSame(0, $exit, Artisan::output());

        $this->assertTrue(DB::table('migrations')->where('migration', self::BASELINE_CUTOFF)->exists());
        $this->assertFalse(Schema::hasTable('commission_rules'));
        $this->assertFalse(Schema::hasTable('financial_reconciliation_exceptions'));

        // Reapply cleanly.
        $exit = Artisan::call('migrate', ['--force' => true]);
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertTrue(Schema::hasTable('commission_rules'));
        $this->assertTrue(Schema::hasTable('financial_reconciliation_exceptions'));

        // Populated fail-closed refusal on EVERY Phase F migration in reverse order.
        $f = $this->seedFixtureGraph();

        $cases = [
            ['2026_12_31_000008_create_financial_reconciliation_exceptions_table', 'Retain persisted financial reconciliation exceptions on rollback.'],
            ['2026_12_31_000007_create_financial_adjustments_table', 'Retain persisted financial adjustments on rollback.'],
            ['2026_12_31_000006_create_settlement_statements_tables', 'Retain persisted settlement statements on rollback.'],
            ['2026_12_31_000005_create_stripe_settlement_objects_table', 'Retain persisted stripe settlement objects on rollback.'],
            ['2026_12_31_000004_create_supplier_earning_ledger_entries_table', 'Retain persisted supplier earning ledger entries on rollback.'],
            ['2026_12_31_000003_create_booking_commission_snapshots_table', 'Retain persisted booking commission snapshots on rollback.'],
            ['2026_12_31_000002_create_partner_performance_tiers_table', 'Retain persisted partner performance tiers on rollback.'],
            ['2026_12_31_000001_create_commission_rules_table', 'Retain persisted commission rules on rollback.'],
        ];

        foreach ($cases as [$migrationName, $expectedMessage]) {
            $migration = require database_path("migrations/{$migrationName}.php");
            $this->assertDownRefused($expectedMessage, fn () => DB::transaction(fn () => $migration->down()));
        }

        // Data remains intact after all refused rollbacks.
        $this->assertSame(1, DB::table('booking_commission_snapshots')->where('id', $f['snapshot_id'])->count());
        $this->assertSame(1, DB::table('supplier_earning_ledger_entries')->where('id', $f['ledger_id'])->count());
        $this->assertSame(1, DB::table('settlement_statements')->where('id', $f['statement_id'])->count());
        $this->assertSame(1, DB::table('financial_adjustments')->where('id', $f['adjustment_id'])->count());
        $this->assertSame(1, DB::table('financial_reconciliation_exceptions')->where('id', $f['exception_id'])->count());
    }

    /** @return array<string, mixed> */
    private function seedFixtureGraph(): array
    {
        $now = now()->toDateTimeString();
        $makerId = $this->insertUser('admin');
        $checkerId = $this->insertUser('admin');
        $partnerUserId = $this->insertUser('partner');
        $travelerId = $this->insertUser('traveler');
        $partnerId = $this->insertPartner($partnerUserId);
        $categoryId = DB::table('categories')->insertGetId([
            'slug' => 'cat-' . Str::lower(Str::random(8)),
            'name' => 'Test Category',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $tourId = DB::table('tours')->insertGetId([
            'partner_id' => $partnerId,
            'category_id' => $categoryId,
            'slug' => 'tour-' . Str::lower(Str::random(8)),
            'location' => 'Cairo, Egypt',
            'duration_minutes' => 120,
            'duration_label' => '2 hours',
            'group_size_min' => 1,
            'group_size_max' => 10,
            'price_amount' => 20000,
            'status' => 'published',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $bookingId = $this->insertBooking($travelerId, $tourId, 'BF1-' . Str::upper(Str::random(6)));
        $booking2Id = $this->insertBooking($travelerId, $tourId, 'BF2-' . Str::upper(Str::random(6)));

        $activeRuleId = DB::table('commission_rules')->insertGetId($this->commissionRuleRow($makerId, [
            'rule_code' => 'DEFAULT',
            'version' => 1,
            'status' => 'active',
        ]));

        $tierId = DB::table('partner_performance_tiers')->insertGetId([
            'partner_id' => $partnerId,
            'tier_code' => 'SILVER',
            'evaluation_period_start' => '2026-09-01T00:00:00Z',
            'evaluation_period_end' => '2026-12-01T00:00:00Z',
            'metrics_snapshot' => json_encode(['completed_bookings' => 25, 'dispute_rate_bps' => 0]),
            'effective_from' => '2026-12-01T00:00:00Z',
            'effective_until' => '2027-03-01T00:00:00Z',
            'status' => 'active',
            'evaluated_by_user_id' => $makerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $snapshotId = DB::table('booking_commission_snapshots')->insertGetId(
            $this->snapshotRow($bookingId, $partnerId, $tourId, $activeRuleId),
        );

        $transferProviderId = 'tr_' . Str::lower(Str::random(12));
        $transferId = DB::table('stripe_settlement_objects')->insertGetId(
            $this->settlementObjectRow($partnerId, $bookingId, ['provider_id' => $transferProviderId]),
        );

        $ledgerIdem = 'idem-ledger-' . Str::lower(Str::random(12));
        $ledgerId = DB::table('supplier_earning_ledger_entries')->insertGetId(
            $this->ledgerRow($partnerId, $bookingId, $snapshotId, [
                'settlement_object_id' => $transferId,
                'idempotency_key' => $ledgerIdem,
            ]),
        );

        $statementId = DB::table('settlement_statements')->insertGetId(
            $this->statementRow($partnerId, [
                'statement_number' => 'STMT-202612-V1',
                'period_year' => 2026,
                'period_month' => 12,
                'version' => 1,
                'status' => 'issued',
                'ledger_watermark_entry_id' => $ledgerId,
                'content_sha256' => hash('sha256', 'v1-body'),
                'issued_by_user_id' => $checkerId,
                'issued_at' => now()->toIso8601String(),
            ]),
        );

        $statementLineId = DB::table('settlement_statement_lines')->insertGetId([
            'statement_id' => $statementId,
            'line_number' => 1,
            'booking_id' => $bookingId,
            'booking_reference' => 'BKO-F1',
            'ledger_entry_id' => $ledgerId,
            'settlement_object_id' => $transferId,
            'line_type' => 'booking_gross_earning',
            'direction' => 'credit',
            'amount_minor' => 20000,
            'currency' => 'EUR',
            'provenance' => 'verified_provider_effect',
            'description' => 'Booking gross earning',
            'effective_at' => '2026-12-15T10:00:00Z',
            'created_at' => $now,
        ]);

        $exceptionDedupe = 'dedupe-' . Str::lower(Str::random(12));
        $exceptionId = DB::table('financial_reconciliation_exceptions')->insertGetId(
            $this->exceptionRow([
                'dedupe_key' => $exceptionDedupe,
                'partner_id' => $partnerId,
                'booking_id' => $bookingId,
                'settlement_object_id' => $transferId,
            ]),
        );

        $adjustmentIdem = 'idem-adj-' . Str::lower(Str::random(12));
        $adjustmentId = DB::table('financial_adjustments')->insertGetId(
            $this->adjustmentRow($partnerId, $makerId, [
                'booking_id' => $bookingId,
                'reconciliation_exception_id' => $exceptionId,
                'idempotency_key' => $adjustmentIdem,
            ]),
        );

        return compact(
            'makerId',
            'checkerId',
            'partnerId',
            'tourId',
            'bookingId',
            'booking2Id',
            'activeRuleId',
            'tierId',
            'snapshotId',
            'transferId',
            'transferProviderId',
            'ledgerId',
            'ledgerIdem',
            'statementId',
            'statementLineId',
            'exceptionId',
            'exceptionDedupe',
            'adjustmentId',
            'adjustmentIdem',
        ) + [
            'maker_id' => $makerId,
            'checker_id' => $checkerId,
            'partner_id' => $partnerId,
            'tour_id' => $tourId,
            'booking_id' => $bookingId,
            'booking_2_id' => $booking2Id,
            'active_rule_id' => $activeRuleId,
            'tier_id' => $tierId,
            'snapshot_id' => $snapshotId,
            'transfer_id' => $transferId,
            'transfer_provider_id' => $transferProviderId,
            'ledger_id' => $ledgerId,
            'ledger_idem' => $ledgerIdem,
            'statement_id' => $statementId,
            'statement_line_id' => $statementLineId,
            'exception_id' => $exceptionId,
            'exception_dedupe' => $exceptionDedupe,
            'adjustment_id' => $adjustmentId,
            'adjustment_idem' => $adjustmentIdem,
        ];
    }

    private function insertUser(string $role): int
    {
        $now = now()->toDateTimeString();

        return DB::table('users')->insertGetId([
            'name' => 'PhaseF ' . ucfirst($role),
            'email' => 'phasef-' . Str::lower(Str::random(12)) . '@example.test',
            'password' => bcrypt('Password123!'),
            'role' => $role,
            'locale' => 'en',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function insertPartner(int $userId): int
    {
        $now = now()->toDateTimeString();

        return DB::table('partners')->insertGetId([
            'user_id' => $userId,
            'role' => 'partner',
            'onboarding_status' => 'approved',
            'is_active' => true,
            'stripe_account_id' => 'acct_f_' . Str::lower(Str::random(10)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function insertBooking(int $travelerId, int $tourId, string $reference): int
    {
        $now = now()->toDateTimeString();

        return DB::table('bookings')->insertGetId([
            'reference' => $reference,
            'traveler_id' => $travelerId,
            'tour_id' => $tourId,
            'tour_date' => now()->addDays(10)->toDateString(),
            'participant_count' => 1,
            'price_per_person' => 20000,
            'total_price' => 20000,
            'currency' => 'EUR',
            'status' => 'confirmed',
            'idempotency_key' => Str::uuid()->toString(),
            'locale' => 'en',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function commissionRuleRow(int $creatorId, array $overrides = []): array
    {
        $now = now()->toDateTimeString();

        return array_merge([
            'rule_code' => 'RULE-' . Str::upper(Str::random(6)),
            'version' => 1,
            'scope_type' => 'platform_default',
            'partner_id' => null,
            'tour_id' => null,
            'tier_code' => null,
            'rate_bps' => 1500,
            'commission_base_policy' => 'gross_minus_supplier_discount',
            'partial_refund_policy' => 'proportional_commission_refund',
            'status' => 'draft',
            'effective_from' => '2026-12-01T00:00:00Z',
            'effective_until' => '2027-01-01T00:00:00Z',
            'reason' => 'OC-F-01 default baseline',
            'created_by_user_id' => $creatorId,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function snapshotRow(int $bookingId, int $partnerId, int $tourId, int $ruleId, array $overrides = []): array
    {
        return array_merge([
            'booking_id' => $bookingId,
            'partner_id' => $partnerId,
            'tour_id' => $tourId,
            'commission_rule_id' => $ruleId,
            'rule_code' => 'DEFAULT',
            'rule_version' => 1,
            'rule_scope' => 'platform_default',
            'rate_bps' => 1500,
            'commission_base_policy' => 'gross_minus_supplier_discount',
            'partial_refund_policy' => 'proportional_commission_refund',
            'settlement_channel' => 'stripe_destination_charge',
            'destination_account_id' => 'acct_dest_test_123',
            'currency' => 'EUR',
            'minor_unit_exponent' => 2,
            'gross_amount_minor' => 20000,
            'supplier_discount_minor' => 0,
            'platform_discount_minor' => 0,
            'tax_amount_minor' => 0,
            'commission_base_minor' => 20000,
            'commission_amount_minor' => 3000,
            'net_supplier_obligation_minor' => 17000,
            'calculated_at' => '2026-12-15T10:00:00Z',
            'created_at' => now()->toDateTimeString(),
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function ledgerRow(int $partnerId, int $bookingId, int $snapshotId, array $overrides = []): array
    {
        return array_merge([
            'partner_id' => $partnerId,
            'booking_id' => $bookingId,
            'commission_snapshot_id' => $snapshotId,
            'entry_type' => 'booking_gross_earning',
            'direction' => 'credit',
            'balance_bucket' => 'pending_earnings',
            'amount_minor' => 20000,
            'currency' => 'EUR',
            'minor_unit_exponent' => 2,
            'provenance' => 'verified_provider_effect',
            'idempotency_key' => 'idem-' . Str::lower(Str::random(16)),
            'actor_type' => 'system',
            'description' => 'Gross booking earning',
            'effective_at' => '2026-12-15T10:00:00Z',
            'created_at' => now()->toDateTimeString(),
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function settlementObjectRow(int $partnerId, int $bookingId, array $overrides = []): array
    {
        $now = now()->toDateTimeString();

        return array_merge([
            'provider_account' => 'platform',
            'livemode' => false,
            'object_type' => 'transfer',
            'provider_id' => 'tr_' . Str::lower(Str::random(14)),
            'partner_id' => $partnerId,
            'booking_id' => $bookingId,
            'status' => 'succeeded',
            'status_rank' => 10,
            'amount_minor' => 17000,
            'currency' => 'EUR',
            'provider_event_created_at' => '2026-12-15T10:05:00Z',
            'is_conflicting' => false,
            'sanitized_facts' => json_encode([]),
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function statementRow(int $partnerId, array $overrides = []): array
    {
        $now = now()->toDateTimeString();

        return array_merge([
            'statement_number' => 'STMT-' . Str::upper(Str::random(10)),
            'partner_id' => $partnerId,
            'currency' => 'EUR',
            'minor_unit_exponent' => 2,
            'period_year' => 2026,
            'period_month' => 12,
            'period_start_utc' => '2026-12-01T00:00:00Z',
            'period_end_exclusive_utc' => '2027-01-01T00:00:00Z',
            'version' => 1,
            'document_type' => 'monthly_statement',
            'document_classification' => 'settlement_statement_non_fiscal',
            'status' => 'draft',
            'opening_balance_minor' => 0,
            'gross_sales_minor' => 20000,
            'supplier_discounts_minor' => 0,
            'commission_minor' => 3000,
            'tax_withheld_minor' => 0,
            'refund_principal_minor' => 0,
            'refund_commission_reversal_minor' => 0,
            'dispute_loss_minor' => 0,
            'dispute_fee_minor' => 0,
            'held_dispute_minor' => 0,
            'manual_adjustments_minor' => 0,
            'transferred_to_connect_minor' => 17000,
            'settled_bank_payout_minor' => 0,
            'closing_balance_minor' => 17000,
            'has_open_discrepancies' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function adjustmentRow(int $partnerId, int $makerId, array $overrides = []): array
    {
        $now = now()->toDateTimeString();

        return array_merge([
            'adjustment_reference' => 'ADJ-' . Str::upper(Str::random(10)),
            'partner_id' => $partnerId,
            'direction' => 'credit',
            'balance_bucket' => 'available_earnings',
            'amount_minor' => 500,
            'currency' => 'EUR',
            'minor_unit_exponent' => 2,
            'reason_code' => 'rounding_reconciliation',
            'rationale' => 'Rounding reconciliation test',
            'idempotency_key' => 'idem-adj-' . Str::lower(Str::random(12)),
            'status' => 'pending_approval',
            'proposed_by_user_id' => $makerId,
            'proposed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function exceptionRow(array $overrides = []): array
    {
        $now = now()->toDateTimeString();

        return array_merge([
            'dedupe_key' => 'exc-' . Str::lower(Str::random(12)),
            'exception_type' => 'transfer_amount_mismatch',
            'severity' => 'warning',
            'status' => 'open',
            'currency' => 'EUR',
            'expected_amount_minor' => 17000,
            'observed_amount_minor' => 16999,
            'delta_minor' => -1,
            'summary' => 'Transfer mismatch detected',
            'details' => json_encode([]),
            'first_detected_at' => $now,
            'last_seen_at' => $now,
            'occurrence_count' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);
    }

    private function assertTriggerEnabled(string $name): void
    {
        $trigger = DB::selectOne(
            'SELECT tgenabled FROM pg_trigger WHERE tgname = ? AND NOT tgisinternal',
            [$name],
        );
        $this->assertNotNull($trigger, "Expected PostgreSQL trigger [{$name}] to exist.");
        $this->assertSame('O', $trigger->tgenabled, "Expected PostgreSQL trigger [{$name}] to be enabled.");
    }

    private function assertConstraintExists(string $name, string $type): void
    {
        $constraint = DB::selectOne(
            'SELECT conname FROM pg_constraint WHERE conname = ? AND contype = ?',
            [$name, $type],
        );
        $this->assertNotNull($constraint, "Expected PostgreSQL constraint [{$name}] of type [{$type}].");
    }

    private function assertIndexExists(string $name): void
    {
        $index = DB::selectOne('SELECT indexname FROM pg_indexes WHERE indexname = ?', [$name]);
        $this->assertNotNull($index, "Expected PostgreSQL index [{$name}].");
    }

    private function assertSqlState(string $expectedState, callable $fn, string $label): void
    {
        try {
            $fn();
            $this->fail("Expected SQLSTATE [{$expectedState}] for [{$label}], but query succeeded.");
        } catch (QueryException $e) {
            $actualState = $e->errorInfo[0] ?? $e->getCode();
            $this->assertSame($expectedState, $actualState, "Unexpected SQLSTATE for [{$label}]: {$e->getMessage()}");
        }
    }

    private function assertDownRefused(string $expectedMessage, callable $fn): void
    {
        try {
            $fn();
            $this->fail("Expected rollback refusal [{$expectedMessage}].");
        } catch (RuntimeException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
        }
    }
}
