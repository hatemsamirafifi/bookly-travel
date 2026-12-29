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

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION prevent_financial_record_mutation()
RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'Table % is append-only; % is prohibited.', TG_TABLE_NAME, TG_OP
        USING ERRCODE = '55000';
END;
$$;
SQL);
        }

        Schema::create('commission_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('rule_code', 64);
            $table->integer('version')->default(1);
            $table->string('scope_type', 24);
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->unsignedBigInteger('tour_id')->nullable();
            $table->string('tier_code', 32)->nullable();
            $table->integer('rate_bps');
            $table->string('commission_base_policy', 40);
            $table->string('partial_refund_policy', 48);
            $table->string('status', 20)->default('draft');
            $table->timestampTz('effective_from');
            $table->timestampTz('effective_until')->nullable();
            $table->string('reason', 500);
            $table->unsignedBigInteger('created_by_user_id');
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('notice_sent_at')->nullable();
            $table->timestampsTz();

            $table->unique(['rule_code', 'version'], 'uq_cr_code_version');
            $table->index(['status', 'scope_type', 'effective_from', 'effective_until'], 'ix_cr_status_scope_window');
            $table->index(['partner_id', 'status', 'effective_from'], 'ix_cr_partner_status_from');
            $table->index(['tour_id', 'status', 'effective_from'], 'ix_cr_tour_status_from');

            $table->foreign('partner_id', 'fk_cr_partner')
                ->references('id')
                ->on('partners')
                ->restrictOnDelete();
            $table->foreign('tour_id', 'fk_cr_tour')
                ->references('id')
                ->on('tours')
                ->restrictOnDelete();
            $table->foreign('created_by_user_id', 'fk_cr_created_by')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('approved_by_user_id', 'fk_cr_approved_by')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE commission_rules ADD CONSTRAINT ck_cr_version CHECK (version >= 1)');
            DB::statement("ALTER TABLE commission_rules ADD CONSTRAINT ck_cr_scope_type CHECK (scope_type IN ('platform_default', 'performance_tier', 'supplier_override', 'product_override'))");
            DB::statement('ALTER TABLE commission_rules ADD CONSTRAINT ck_cr_rate_bps CHECK (rate_bps BETWEEN 0 AND 10000)');
            DB::statement("ALTER TABLE commission_rules ADD CONSTRAINT ck_cr_base_policy CHECK (commission_base_policy IN ('gross_minus_supplier_discount', 'gross_price', 'gross_minus_stripe_fee'))");
            DB::statement("ALTER TABLE commission_rules ADD CONSTRAINT ck_cr_refund_policy CHECK (partial_refund_policy IN ('proportional_commission_refund', 'non_refundable_on_partial_refund_on_full', 'strictly_non_refundable_platform_fee'))");
            DB::statement("ALTER TABLE commission_rules ADD CONSTRAINT ck_cr_status CHECK (status IN ('draft', 'pending_approval', 'active', 'superseded', 'rejected'))");
            DB::statement('ALTER TABLE commission_rules ADD CONSTRAINT ck_cr_window CHECK (effective_until IS NULL OR effective_until > effective_from)');
            DB::statement(<<<'SQL'
ALTER TABLE commission_rules ADD CONSTRAINT ck_cr_scope_consistency CHECK (
    (scope_type = 'platform_default' AND partner_id IS NULL AND tour_id IS NULL AND tier_code IS NULL) OR
    (scope_type = 'performance_tier' AND partner_id IS NULL AND tour_id IS NULL AND tier_code IS NOT NULL AND length(btrim(tier_code)) > 0) OR
    (scope_type = 'supplier_override' AND partner_id IS NOT NULL AND tour_id IS NULL AND tier_code IS NULL) OR
    (scope_type = 'product_override' AND tour_id IS NOT NULL AND partner_id IS NULL AND tier_code IS NULL)
)
SQL);

            DB::statement(<<<'SQL'
ALTER TABLE commission_rules
    ADD CONSTRAINT commission_rules_no_active_overlap
    EXCLUDE USING gist (
        scope_type WITH =,
        COALESCE(partner_id, -1) WITH =,
        COALESCE(tour_id, -1) WITH =,
        COALESCE(tier_code, '') WITH =,
        tstzrange(effective_from, COALESCE(effective_until, 'infinity'::timestamptz), '[)') WITH &&
    )
    WHERE (status = 'active')
SQL);

            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION commission_rules_immutability_guard()
RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Table % is append-only; DELETE is prohibited.', TG_TABLE_NAME
            USING ERRCODE = '55000';
    END IF;

    IF OLD.status = 'superseded' THEN
        RAISE EXCEPTION 'Superseded commission_rules rows are immutable.'
            USING ERRCODE = '55000';
    END IF;

    IF OLD.status = 'active' THEN
        IF NEW.status NOT IN ('active', 'superseded')
           OR NEW.rule_code IS DISTINCT FROM OLD.rule_code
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
           OR NEW.reason IS DISTINCT FROM OLD.reason
           OR NEW.created_by_user_id IS DISTINCT FROM OLD.created_by_user_id
           OR NEW.approved_by_user_id IS DISTINCT FROM OLD.approved_by_user_id
           OR NEW.approved_at IS DISTINCT FROM OLD.approved_at THEN
            RAISE EXCEPTION 'Active commission_rules terms are immutable; only status transition to superseded and notice_sent_at updates are allowed.'
                USING ERRCODE = '55000';
        END IF;
    END IF;

    RETURN NEW;
END;
$$;
SQL);

            DB::statement('CREATE TRIGGER trg_commission_rules_immutability BEFORE UPDATE OR DELETE ON commission_rules FOR EACH ROW EXECUTE FUNCTION commission_rules_immutability_guard()');
        }
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE commission_rules IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('commission_rules')->exists()) {
            throw new RuntimeException('Retain persisted commission rules on rollback.');
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS trg_commission_rules_immutability ON commission_rules');
            DB::statement('DROP FUNCTION IF EXISTS commission_rules_immutability_guard()');
        }

        Schema::dropIfExists('commission_rules');

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS prevent_financial_record_mutation()');
        }
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
