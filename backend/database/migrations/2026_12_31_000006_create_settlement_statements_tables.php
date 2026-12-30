<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->boundPostgresLocks();

        Schema::create('settlement_statements', function (Blueprint $table): void {
            $table->id();
            $table->string('statement_number', 64);
            $table->unsignedBigInteger('partner_id');
            $table->char('currency', 3);
            $table->smallInteger('minor_unit_exponent');
            $table->smallInteger('period_year');
            $table->smallInteger('period_month');
            $table->timestampTz('period_start_utc');
            $table->timestampTz('period_end_exclusive_utc');
            $table->integer('version')->default(1);
            $table->string('document_type', 32)->default('monthly_statement');
            $table->string('document_classification', 40)->default('settlement_statement_non_fiscal');
            $table->string('status', 20)->default('draft');
            $table->unsignedBigInteger('supersedes_statement_id')->nullable();
            $table->unsignedBigInteger('superseded_by_statement_id')->nullable();
            $table->unsignedBigInteger('ledger_watermark_entry_id')->nullable();
            $table->bigInteger('opening_balance_minor')->default(0);
            $table->bigInteger('gross_sales_minor')->default(0);
            $table->bigInteger('supplier_discounts_minor')->default(0);
            $table->bigInteger('commission_minor')->default(0);
            $table->bigInteger('tax_withheld_minor')->default(0);
            $table->bigInteger('refund_principal_minor')->default(0);
            $table->bigInteger('refund_commission_reversal_minor')->default(0);
            $table->bigInteger('dispute_loss_minor')->default(0);
            $table->bigInteger('dispute_fee_minor')->default(0);
            $table->bigInteger('held_dispute_minor')->default(0);
            $table->bigInteger('manual_adjustments_minor')->default(0);
            $table->bigInteger('transferred_to_connect_minor')->default(0);
            $table->bigInteger('settled_bank_payout_minor')->default(0);
            $table->bigInteger('closing_balance_minor')->default(0);
            $table->boolean('has_open_discrepancies')->default(false);
            $table->char('content_sha256', 64)->nullable();
            $table->unsignedBigInteger('issued_by_user_id')->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->timestampTz('superseded_at')->nullable();
            $table->string('notes', 1000)->nullable();
            $table->timestampsTz();

            $table->unique('statement_number', 'uq_ss_statement_number');
            $table->unique(['partner_id', 'currency', 'period_year', 'period_month', 'version'], 'uq_ss_partner_currency_period_version');

            $table->foreign('partner_id', 'fk_ss_partner')
                ->references('id')
                ->on('partners')
                ->restrictOnDelete();
            $table->foreign('supersedes_statement_id', 'fk_ss_supersedes')
                ->references('id')
                ->on('settlement_statements')
                ->restrictOnDelete();
            $table->foreign('superseded_by_statement_id', 'fk_ss_superseded_by')
                ->references('id')
                ->on('settlement_statements')
                ->restrictOnDelete();
            $table->foreign('ledger_watermark_entry_id', 'fk_ss_ledger_watermark')
                ->references('id')
                ->on('supplier_earning_ledger_entries')
                ->restrictOnDelete();
            $table->foreign('issued_by_user_id', 'fk_ss_issued_by')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_currency CHECK (currency ~ '^[A-Z]{3}$')");
            DB::statement('ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_exponent CHECK (minor_unit_exponent IN (0, 2, 3))');
            DB::statement('ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_period_year CHECK (period_year BETWEEN 2024 AND 2100)');
            DB::statement('ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_period_month CHECK (period_month BETWEEN 1 AND 12)');
            DB::statement('ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_period_window CHECK (period_end_exclusive_utc > period_start_utc)');
            DB::statement('ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_version CHECK (version >= 1)');
            DB::statement("ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_document_type CHECK (document_type IN ('monthly_statement', 'adjustment_statement', 'credit_adjustment'))");
            DB::statement("ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_document_classification CHECK (document_classification = 'settlement_statement_non_fiscal')");
            DB::statement("ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_status CHECK (status IN ('draft', 'issued', 'superseded'))");
            DB::statement("ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_content_sha256 CHECK (content_sha256 IS NULL OR content_sha256 ~ '^[0-9a-f]{64}$')");
            DB::statement("ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_issued_fields CHECK (status = 'draft' OR (content_sha256 IS NOT NULL AND issued_at IS NOT NULL))");
            DB::statement('ALTER TABLE settlement_statements ADD CONSTRAINT ck_ss_correction_version CHECK (version = 1 OR (supersedes_statement_id IS NOT NULL AND notes IS NOT NULL AND length(btrim(notes)) > 0))');

            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION settlement_statements_immutability_guard()
RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Table % is append-only; DELETE is prohibited.', TG_TABLE_NAME
            USING ERRCODE = '55000';
    END IF;

    IF OLD.status = 'superseded' THEN
        RAISE EXCEPTION 'Superseded settlement_statements rows are immutable.'
            USING ERRCODE = '55000';
    END IF;

    IF OLD.status = 'issued' THEN
        IF NEW.status <> 'superseded'
           OR NEW.superseded_at IS NULL
           OR NEW.superseded_by_statement_id IS NULL
           OR NEW.statement_number IS DISTINCT FROM OLD.statement_number
           OR NEW.partner_id IS DISTINCT FROM OLD.partner_id
           OR NEW.currency IS DISTINCT FROM OLD.currency
           OR NEW.minor_unit_exponent IS DISTINCT FROM OLD.minor_unit_exponent
           OR NEW.period_year IS DISTINCT FROM OLD.period_year
           OR NEW.period_month IS DISTINCT FROM OLD.period_month
           OR NEW.period_start_utc IS DISTINCT FROM OLD.period_start_utc
           OR NEW.period_end_exclusive_utc IS DISTINCT FROM OLD.period_end_exclusive_utc
           OR NEW.version IS DISTINCT FROM OLD.version
           OR NEW.document_type IS DISTINCT FROM OLD.document_type
           OR NEW.document_classification IS DISTINCT FROM OLD.document_classification
           OR NEW.supersedes_statement_id IS DISTINCT FROM OLD.supersedes_statement_id
           OR NEW.ledger_watermark_entry_id IS DISTINCT FROM OLD.ledger_watermark_entry_id
           OR NEW.opening_balance_minor IS DISTINCT FROM OLD.opening_balance_minor
           OR NEW.gross_sales_minor IS DISTINCT FROM OLD.gross_sales_minor
           OR NEW.supplier_discounts_minor IS DISTINCT FROM OLD.supplier_discounts_minor
           OR NEW.commission_minor IS DISTINCT FROM OLD.commission_minor
           OR NEW.tax_withheld_minor IS DISTINCT FROM OLD.tax_withheld_minor
           OR NEW.refund_principal_minor IS DISTINCT FROM OLD.refund_principal_minor
           OR NEW.refund_commission_reversal_minor IS DISTINCT FROM OLD.refund_commission_reversal_minor
           OR NEW.dispute_loss_minor IS DISTINCT FROM OLD.dispute_loss_minor
           OR NEW.dispute_fee_minor IS DISTINCT FROM OLD.dispute_fee_minor
           OR NEW.held_dispute_minor IS DISTINCT FROM OLD.held_dispute_minor
           OR NEW.manual_adjustments_minor IS DISTINCT FROM OLD.manual_adjustments_minor
           OR NEW.transferred_to_connect_minor IS DISTINCT FROM OLD.transferred_to_connect_minor
           OR NEW.settled_bank_payout_minor IS DISTINCT FROM OLD.settled_bank_payout_minor
           OR NEW.closing_balance_minor IS DISTINCT FROM OLD.closing_balance_minor
           OR NEW.has_open_discrepancies IS DISTINCT FROM OLD.has_open_discrepancies
           OR NEW.content_sha256 IS DISTINCT FROM OLD.content_sha256
           OR NEW.issued_by_user_id IS DISTINCT FROM OLD.issued_by_user_id
           OR NEW.issued_at IS DISTINCT FROM OLD.issued_at
           OR NEW.notes IS DISTINCT FROM OLD.notes THEN
            RAISE EXCEPTION 'Issued settlement_statements rows are immutable; only transition to superseded is allowed.'
                USING ERRCODE = '55000';
        END IF;
    END IF;

    RETURN NEW;
END;
$$;
SQL);

            DB::statement('CREATE TRIGGER trg_ss_immutability BEFORE UPDATE OR DELETE ON settlement_statements FOR EACH ROW EXECUTE FUNCTION settlement_statements_immutability_guard()');
        }

        Schema::create('settlement_statement_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('statement_id');
            $table->integer('line_number');
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->string('booking_reference', 32)->nullable();
            $table->unsignedBigInteger('ledger_entry_id')->nullable();
            $table->unsignedBigInteger('settlement_object_id')->nullable();
            $table->string('line_type', 40);
            $table->string('direction', 10);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('provenance', 32);
            $table->string('description', 500);
            $table->timestampTz('effective_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['statement_id', 'line_number'], 'uq_ssl_statement_line');

            $table->foreign('statement_id', 'fk_ssl_statement')
                ->references('id')
                ->on('settlement_statements')
                ->restrictOnDelete();
            $table->foreign('booking_id', 'fk_ssl_booking')
                ->references('id')
                ->on('bookings')
                ->restrictOnDelete();
            $table->foreign('ledger_entry_id', 'fk_ssl_ledger_entry')
                ->references('id')
                ->on('supplier_earning_ledger_entries')
                ->restrictOnDelete();
            $table->foreign('settlement_object_id', 'fk_ssl_settlement_object')
                ->references('id')
                ->on('stripe_settlement_objects')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE settlement_statement_lines ADD CONSTRAINT ck_ssl_line_number CHECK (line_number >= 1)');
            DB::statement("ALTER TABLE settlement_statement_lines ADD CONSTRAINT ck_ssl_direction CHECK (direction IN ('credit', 'debit'))");
            DB::statement('ALTER TABLE settlement_statement_lines ADD CONSTRAINT ck_ssl_amount_positive CHECK (amount_minor > 0)');
            DB::statement("ALTER TABLE settlement_statement_lines ADD CONSTRAINT ck_ssl_currency CHECK (currency ~ '^[A-Z]{3}$')");
            DB::statement("ALTER TABLE settlement_statement_lines ADD CONSTRAINT ck_ssl_provenance CHECK (provenance IN ('verified_provider_effect', 'legacy_recorded', 'approved_manual_adjustment'))");

            DB::statement('CREATE TRIGGER trg_ssl_append_only BEFORE UPDATE OR DELETE ON settlement_statement_lines FOR EACH ROW EXECUTE FUNCTION prevent_financial_record_mutation()');
        }
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE settlement_statement_lines, settlement_statements IN ACCESS EXCLUSIVE MODE');
        }

        if (
            DB::table('settlement_statement_lines')->exists()
            || DB::table('settlement_statements')->exists()
        ) {
            throw new RuntimeException('Retain persisted settlement statements on rollback.');
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS trg_ssl_append_only ON settlement_statement_lines');
            DB::statement('DROP TRIGGER IF EXISTS trg_ss_immutability ON settlement_statements');
            DB::statement('DROP FUNCTION IF EXISTS settlement_statements_immutability_guard()');
        }

        Schema::dropIfExists('settlement_statement_lines');
        Schema::dropIfExists('settlement_statements');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
