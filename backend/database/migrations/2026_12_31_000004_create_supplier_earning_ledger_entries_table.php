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

        Schema::create('supplier_earning_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('partner_id');
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->unsignedBigInteger('commission_snapshot_id')->nullable();
            $table->unsignedBigInteger('provider_effect_id')->nullable();
            $table->unsignedBigInteger('settlement_object_id')->nullable();
            $table->unsignedBigInteger('adjustment_id')->nullable();
            $table->unsignedBigInteger('reverses_entry_id')->nullable();
            $table->string('entry_type', 40);
            $table->string('direction', 10);
            $table->string('balance_bucket', 32);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->smallInteger('minor_unit_exponent');
            $table->string('provenance', 32);
            $table->string('idempotency_key', 191);
            $table->string('actor_type', 24);
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('description', 500);
            $table->timestampTz('effective_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique('idempotency_key', 'uq_sele_idempotency_key');
            $table->index(['partner_id', 'currency', 'effective_at', 'id'], 'ix_sele_partner_currency_effective');
            $table->index(['partner_id', 'currency', 'balance_bucket'], 'ix_sele_partner_currency_bucket');
            $table->index(['booking_id', 'effective_at'], 'ix_sele_booking_effective');

            $table->foreign('partner_id', 'fk_sele_partner')
                ->references('id')
                ->on('partners')
                ->restrictOnDelete();
            $table->foreign('booking_id', 'fk_sele_booking')
                ->references('id')
                ->on('bookings')
                ->restrictOnDelete();
            $table->foreign('commission_snapshot_id', 'fk_sele_commission_snapshot')
                ->references('id')
                ->on('booking_commission_snapshots')
                ->restrictOnDelete();
            $table->foreign('provider_effect_id', 'fk_sele_provider_effect')
                ->references('id')
                ->on('provider_effects')
                ->restrictOnDelete();
            $table->foreign('reverses_entry_id', 'fk_sele_reverses_entry')
                ->references('id')
                ->on('supplier_earning_ledger_entries')
                ->restrictOnDelete();
            $table->foreign('actor_user_id', 'fk_sele_actor_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX ix_sele_provider_effect ON supplier_earning_ledger_entries (provider_effect_id) WHERE (provider_effect_id IS NOT NULL)');

            DB::statement(<<<'SQL'
ALTER TABLE supplier_earning_ledger_entries ADD CONSTRAINT ck_sele_entry_type CHECK (
    entry_type IN (
        'booking_gross_earning',
        'booking_supplier_discount',
        'booking_commission',
        'booking_tax_withholding',
        'refund_principal',
        'refund_commission_reversal',
        'transfer_to_connect',
        'transfer_reversal',
        'bank_payout_settled',
        'dispute_hold',
        'dispute_release',
        'dispute_loss',
        'dispute_fee',
        'manual_adjustment',
        'reversal'
    )
)
SQL);
            DB::statement("ALTER TABLE supplier_earning_ledger_entries ADD CONSTRAINT ck_sele_direction CHECK (direction IN ('credit', 'debit'))");
            DB::statement("ALTER TABLE supplier_earning_ledger_entries ADD CONSTRAINT ck_sele_balance_bucket CHECK (balance_bucket IN ('pending_earnings', 'available_earnings', 'held_dispute', 'transferred_to_connect', 'settled_bank_payout', 'platform_obligation'))");
            DB::statement('ALTER TABLE supplier_earning_ledger_entries ADD CONSTRAINT ck_sele_amount_positive CHECK (amount_minor > 0)');
            DB::statement("ALTER TABLE supplier_earning_ledger_entries ADD CONSTRAINT ck_sele_currency CHECK (currency ~ '^[A-Z]{3}$')");
            DB::statement('ALTER TABLE supplier_earning_ledger_entries ADD CONSTRAINT ck_sele_exponent CHECK (minor_unit_exponent IN (0, 2, 3))');
            DB::statement("ALTER TABLE supplier_earning_ledger_entries ADD CONSTRAINT ck_sele_provenance CHECK (provenance IN ('verified_provider_effect', 'legacy_recorded', 'approved_manual_adjustment'))");
            DB::statement("ALTER TABLE supplier_earning_ledger_entries ADD CONSTRAINT ck_sele_actor_type CHECK (actor_type IN ('system', 'webhook', 'reconciliation', 'admin'))");
            DB::statement("ALTER TABLE supplier_earning_ledger_entries ADD CONSTRAINT ck_sele_manual_adjustment_link CHECK (entry_type <> 'manual_adjustment' OR (provenance = 'approved_manual_adjustment' AND adjustment_id IS NOT NULL))");
            DB::statement("ALTER TABLE supplier_earning_ledger_entries ADD CONSTRAINT ck_sele_reversal_link CHECK (entry_type <> 'reversal' OR reverses_entry_id IS NOT NULL)");

            DB::statement('CREATE TRIGGER trg_sele_append_only BEFORE UPDATE OR DELETE ON supplier_earning_ledger_entries FOR EACH ROW EXECUTE FUNCTION prevent_financial_record_mutation()');
        }
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE supplier_earning_ledger_entries IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('supplier_earning_ledger_entries')->exists()) {
            throw new RuntimeException('Retain persisted supplier earning ledger entries on rollback.');
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS trg_sele_append_only ON supplier_earning_ledger_entries');
        }

        Schema::dropIfExists('supplier_earning_ledger_entries');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
