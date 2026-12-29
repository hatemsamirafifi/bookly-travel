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

        Schema::create('booking_commission_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('partner_id');
            $table->unsignedBigInteger('tour_id');
            $table->unsignedBigInteger('commission_rule_id');
            $table->string('rule_code', 64);
            $table->integer('rule_version');
            $table->string('rule_scope', 24);
            $table->integer('rate_bps');
            $table->string('commission_base_policy', 40);
            $table->string('partial_refund_policy', 48);
            $table->string('settlement_channel', 40);
            $table->string('destination_account_id', 255)->nullable();
            $table->char('currency', 3);
            $table->smallInteger('minor_unit_exponent');
            $table->bigInteger('gross_amount_minor');
            $table->bigInteger('supplier_discount_minor')->default(0);
            $table->bigInteger('platform_discount_minor')->default(0);
            $table->bigInteger('tax_amount_minor')->default(0);
            $table->bigInteger('commission_base_minor');
            $table->bigInteger('commission_amount_minor');
            $table->bigInteger('net_supplier_obligation_minor');
            $table->timestampTz('calculated_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique('booking_id', 'uq_bcs_booking');
            $table->index(['partner_id', 'calculated_at'], 'ix_bcs_partner_calculated');
            $table->index(['settlement_channel', 'currency'], 'ix_bcs_channel_currency');

            $table->foreign('booking_id', 'fk_bcs_booking')
                ->references('id')
                ->on('bookings')
                ->restrictOnDelete();
            $table->foreign('partner_id', 'fk_bcs_partner')
                ->references('id')
                ->on('partners')
                ->restrictOnDelete();
            $table->foreign('tour_id', 'fk_bcs_tour')
                ->references('id')
                ->on('tours')
                ->restrictOnDelete();
            $table->foreign('commission_rule_id', 'fk_bcs_commission_rule')
                ->references('id')
                ->on('commission_rules')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE booking_commission_snapshots ADD CONSTRAINT ck_bcs_rule_version CHECK (rule_version >= 1)');
            DB::statement("ALTER TABLE booking_commission_snapshots ADD CONSTRAINT ck_bcs_rule_scope CHECK (rule_scope IN ('platform_default', 'performance_tier', 'supplier_override', 'product_override'))");
            DB::statement('ALTER TABLE booking_commission_snapshots ADD CONSTRAINT ck_bcs_rate_bps CHECK (rate_bps BETWEEN 0 AND 10000)');
            DB::statement("ALTER TABLE booking_commission_snapshots ADD CONSTRAINT ck_bcs_base_policy CHECK (commission_base_policy IN ('gross_minus_supplier_discount', 'gross_price', 'gross_minus_stripe_fee'))");
            DB::statement("ALTER TABLE booking_commission_snapshots ADD CONSTRAINT ck_bcs_refund_policy CHECK (partial_refund_policy IN ('proportional_commission_refund', 'non_refundable_on_partial_refund_on_full', 'strictly_non_refundable_platform_fee'))");
            DB::statement("ALTER TABLE booking_commission_snapshots ADD CONSTRAINT ck_bcs_settlement_channel CHECK (settlement_channel IN ('stripe_destination_charge', 'platform_held_untransferred'))");
            DB::statement(<<<'SQL'
ALTER TABLE booking_commission_snapshots ADD CONSTRAINT ck_bcs_destination_channel CHECK (
    (settlement_channel = 'stripe_destination_charge' AND destination_account_id IS NOT NULL) OR
    (settlement_channel = 'platform_held_untransferred' AND destination_account_id IS NULL)
)
SQL);
            DB::statement("ALTER TABLE booking_commission_snapshots ADD CONSTRAINT ck_bcs_currency CHECK (currency ~ '^[A-Z]{3}$')");
            DB::statement('ALTER TABLE booking_commission_snapshots ADD CONSTRAINT ck_bcs_exponent CHECK (minor_unit_exponent IN (0, 2, 3))');
            DB::statement(<<<'SQL'
ALTER TABLE booking_commission_snapshots ADD CONSTRAINT ck_bcs_amounts_non_negative CHECK (
    gross_amount_minor >= 0 AND
    supplier_discount_minor >= 0 AND
    platform_discount_minor >= 0 AND
    tax_amount_minor >= 0 AND
    commission_base_minor >= 0 AND
    commission_amount_minor >= 0 AND
    commission_amount_minor <= gross_amount_minor AND
    net_supplier_obligation_minor >= 0
)
SQL);

            DB::statement('CREATE TRIGGER trg_bcs_append_only BEFORE UPDATE OR DELETE ON booking_commission_snapshots FOR EACH ROW EXECUTE FUNCTION prevent_financial_record_mutation()');

            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION commission_rules_snapshot_reference_guard()
RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    IF EXISTS (
        SELECT 1
        FROM booking_commission_snapshots
        WHERE commission_rule_id = OLD.id
    ) AND (
        NEW.rule_code IS DISTINCT FROM OLD.rule_code
        OR NEW.version IS DISTINCT FROM OLD.version
        OR NEW.scope_type IS DISTINCT FROM OLD.scope_type
        OR NEW.partner_id IS DISTINCT FROM OLD.partner_id
        OR NEW.tour_id IS DISTINCT FROM OLD.tour_id
        OR NEW.tier_code IS DISTINCT FROM OLD.tier_code
        OR NEW.rate_bps IS DISTINCT FROM OLD.rate_bps
        OR NEW.commission_base_policy IS DISTINCT FROM OLD.commission_base_policy
        OR NEW.partial_refund_policy IS DISTINCT FROM OLD.partial_refund_policy
        OR NEW.effective_from IS DISTINCT FROM OLD.effective_from
        OR NEW.effective_until IS DISTINCT FROM OLD.effective_until
    ) THEN
        RAISE EXCEPTION 'commission_rules row referenced by booking_commission_snapshots is immutable.'
            USING ERRCODE = '55000';
    END IF;

    RETURN NEW;
END;
$$;
SQL);

            DB::statement('CREATE TRIGGER trg_commission_rules_snapshot_guard BEFORE UPDATE ON commission_rules FOR EACH ROW EXECUTE FUNCTION commission_rules_snapshot_reference_guard()');
        }
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE booking_commission_snapshots IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('booking_commission_snapshots')->exists()) {
            throw new RuntimeException('Retain persisted booking commission snapshots on rollback.');
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS trg_commission_rules_snapshot_guard ON commission_rules');
            DB::statement('DROP FUNCTION IF EXISTS commission_rules_snapshot_reference_guard()');
            DB::statement('DROP TRIGGER IF EXISTS trg_bcs_append_only ON booking_commission_snapshots');
        }

        Schema::dropIfExists('booking_commission_snapshots');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
