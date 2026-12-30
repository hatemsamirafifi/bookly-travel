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

        Schema::create('financial_reconciliation_exceptions', function (Blueprint $table): void {
            $table->id();
            $table->string('dedupe_key', 191);
            $table->string('exception_type', 64);
            $table->string('severity', 16);
            $table->string('status', 24)->default('open');
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->unsignedBigInteger('stripe_webhook_event_id')->nullable();
            $table->unsignedBigInteger('settlement_object_id')->nullable();
            $table->char('currency', 3)->nullable();
            $table->bigInteger('expected_amount_minor')->nullable();
            $table->bigInteger('observed_amount_minor')->nullable();
            $table->bigInteger('delta_minor')->nullable();
            $table->string('summary', 500);
            $table->jsonb('details')->default('{}');
            $table->timestampTz('first_detected_at')->useCurrent();
            $table->timestampTz('last_seen_at')->useCurrent();
            $table->integer('occurrence_count')->default(1);
            $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->unsignedBigInteger('resolved_by_user_id')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->string('resolution_notes', 1000)->nullable();
            $table->timestampsTz();

            $table->unique('dedupe_key', 'uq_fre_dedupe_key');
            $table->index(['status', 'severity', 'first_detected_at'], 'ix_fre_status_severity_detected');
            $table->index(['partner_id', 'status'], 'ix_fre_partner_status');
            $table->index('booking_id', 'ix_fre_booking');

            $table->foreign('partner_id', 'fk_fre_partner')
                ->references('id')
                ->on('partners')
                ->restrictOnDelete();
            $table->foreign('booking_id', 'fk_fre_booking')
                ->references('id')
                ->on('bookings')
                ->restrictOnDelete();
            $table->foreign('stripe_webhook_event_id', 'fk_fre_stripe_webhook_event')
                ->references('id')
                ->on('stripe_webhook_events')
                ->restrictOnDelete();
            $table->foreign('settlement_object_id', 'fk_fre_settlement_object')
                ->references('id')
                ->on('stripe_settlement_objects')
                ->restrictOnDelete();
            $table->foreign('assigned_to_user_id', 'fk_fre_assigned_to')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('resolved_by_user_id', 'fk_fre_resolved_by')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE financial_reconciliation_exceptions ADD CONSTRAINT ck_fre_severity CHECK (severity IN ('info', 'warning', 'critical'))");
            DB::statement("ALTER TABLE financial_reconciliation_exceptions ADD CONSTRAINT ck_fre_status CHECK (status IN ('open', 'investigating', 'resolved', 'waived'))");
            DB::statement("ALTER TABLE financial_reconciliation_exceptions ADD CONSTRAINT ck_fre_currency CHECK (currency IS NULL OR currency ~ '^[A-Z]{3}$')");
            DB::statement('ALTER TABLE financial_reconciliation_exceptions ADD CONSTRAINT ck_fre_occurrence_count CHECK (occurrence_count >= 1)');
        }

        Schema::table('financial_adjustments', function (Blueprint $table): void {
            $table->foreign('reconciliation_exception_id', 'fk_fa_reconciliation_exception')
                ->references('id')
                ->on('financial_reconciliation_exceptions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE financial_reconciliation_exceptions, financial_adjustments IN ACCESS EXCLUSIVE MODE');
        }

        if (
            DB::table('financial_reconciliation_exceptions')->exists()
            || DB::table('financial_adjustments')->whereNotNull('reconciliation_exception_id')->exists()
        ) {
            throw new RuntimeException('Retain persisted financial reconciliation exceptions on rollback.');
        }

        Schema::table('financial_adjustments', function (Blueprint $table): void {
            $table->dropForeign('fk_fa_reconciliation_exception');
        });

        Schema::dropIfExists('financial_reconciliation_exceptions');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
