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

        Schema::create('financial_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->string('adjustment_reference', 64);
            $table->unsignedBigInteger('partner_id');
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->unsignedBigInteger('reconciliation_exception_id')->nullable();
            $table->string('direction', 10);
            $table->string('balance_bucket', 32)->default('available_earnings');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->smallInteger('minor_unit_exponent');
            $table->string('reason_code', 48);
            $table->string('rationale', 1000);
            $table->string('supporting_reference', 255)->nullable();
            $table->string('idempotency_key', 191);
            $table->string('status', 24)->default('pending_approval');
            $table->unsignedBigInteger('proposed_by_user_id');
            $table->timestampTz('proposed_at')->useCurrent();
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->string('review_notes', 1000)->nullable();
            $table->unsignedBigInteger('posted_ledger_entry_id')->nullable();
            $table->timestampsTz();

            $table->unique('adjustment_reference', 'uq_fa_reference');
            $table->unique('idempotency_key', 'uq_fa_idempotency_key');
            $table->unique('posted_ledger_entry_id', 'uq_fa_posted_ledger_entry');

            $table->foreign('partner_id', 'fk_fa_partner')
                ->references('id')
                ->on('partners')
                ->restrictOnDelete();
            $table->foreign('booking_id', 'fk_fa_booking')
                ->references('id')
                ->on('bookings')
                ->restrictOnDelete();
            $table->foreign('proposed_by_user_id', 'fk_fa_proposed_by')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('reviewed_by_user_id', 'fk_fa_reviewed_by')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('posted_ledger_entry_id', 'fk_fa_posted_ledger_entry')
                ->references('id')
                ->on('supplier_earning_ledger_entries')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE financial_adjustments ADD CONSTRAINT ck_fa_direction CHECK (direction IN ('credit', 'debit'))");
            DB::statement("ALTER TABLE financial_adjustments ADD CONSTRAINT ck_fa_balance_bucket CHECK (balance_bucket IN ('pending_earnings', 'available_earnings', 'held_dispute', 'transferred_to_connect', 'settled_bank_payout', 'platform_obligation'))");
            DB::statement('ALTER TABLE financial_adjustments ADD CONSTRAINT ck_fa_amount_positive CHECK (amount_minor > 0)');
            DB::statement("ALTER TABLE financial_adjustments ADD CONSTRAINT ck_fa_currency CHECK (currency ~ '^[A-Z]{3}$')");
            DB::statement('ALTER TABLE financial_adjustments ADD CONSTRAINT ck_fa_exponent CHECK (minor_unit_exponent IN (0, 2, 3))');
            DB::statement("ALTER TABLE financial_adjustments ADD CONSTRAINT ck_fa_status CHECK (status IN ('pending_approval', 'approved', 'rejected', 'cancelled'))");
            DB::statement('ALTER TABLE financial_adjustments ADD CONSTRAINT ck_fa_maker_checker CHECK (reviewed_by_user_id IS NULL OR reviewed_by_user_id <> proposed_by_user_id)');
            DB::statement(<<<'SQL'
ALTER TABLE financial_adjustments ADD CONSTRAINT ck_fa_approved_posting CHECK (
    (status = 'approved' AND reviewed_by_user_id IS NOT NULL AND reviewed_at IS NOT NULL AND posted_ledger_entry_id IS NOT NULL) OR
    (status <> 'approved' AND posted_ledger_entry_id IS NULL)
)
SQL);
        }

        Schema::table('supplier_earning_ledger_entries', function (Blueprint $table): void {
            $table->foreign('adjustment_id', 'fk_sele_adjustment')
                ->references('id')
                ->on('financial_adjustments')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE financial_adjustments, supplier_earning_ledger_entries IN ACCESS EXCLUSIVE MODE');
        }

        if (
            DB::table('financial_adjustments')->exists()
            || DB::table('supplier_earning_ledger_entries')->whereNotNull('adjustment_id')->exists()
        ) {
            throw new RuntimeException('Retain persisted financial adjustments on rollback.');
        }

        Schema::table('supplier_earning_ledger_entries', function (Blueprint $table): void {
            $table->dropForeign('fk_sele_adjustment');
        });

        Schema::dropIfExists('financial_adjustments');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
