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

        Schema::create('stripe_settlement_objects', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_account', 255);
            $table->boolean('livemode');
            $table->string('object_type', 32);
            $table->string('provider_id', 255);
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->unsignedBigInteger('charge_effect_id')->nullable();
            $table->unsignedBigInteger('parent_object_id')->nullable();
            $table->string('status', 40);
            $table->smallInteger('status_rank')->default(0);
            $table->bigInteger('amount_minor');
            $table->bigInteger('fee_minor')->nullable();
            $table->char('currency', 3);
            $table->string('failure_code', 64)->nullable();
            $table->string('failure_message', 255)->nullable();
            $table->date('arrival_date')->nullable();
            $table->timestampTz('evidence_due_at')->nullable();
            $table->string('source_event_id', 255)->nullable();
            $table->timestampTz('provider_event_created_at');
            $table->boolean('is_conflicting')->default(false);
            $table->jsonb('sanitized_facts')->default('{}');
            $table->timestampsTz();

            $table->unique(['provider_account', 'livemode', 'object_type', 'provider_id'], 'stripe_settlement_identity_unique');
            $table->index(['partner_id', 'object_type', 'currency', 'provider_event_created_at'], 'ix_sso_partner_type_currency_created');
            $table->index(['booking_id', 'object_type'], 'ix_sso_booking_type');
            $table->index(['object_type', 'status', 'arrival_date'], 'ix_sso_type_status_arrival');

            $table->foreign('partner_id', 'fk_sso_partner')
                ->references('id')
                ->on('partners')
                ->restrictOnDelete();
            $table->foreign('booking_id', 'fk_sso_booking')
                ->references('id')
                ->on('bookings')
                ->restrictOnDelete();
            $table->foreign('charge_effect_id', 'fk_sso_charge_effect')
                ->references('id')
                ->on('provider_effects')
                ->restrictOnDelete();
            $table->foreign('parent_object_id', 'fk_sso_parent_object')
                ->references('id')
                ->on('stripe_settlement_objects')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE stripe_settlement_objects ADD CONSTRAINT ck_sso_object_type CHECK (object_type IN ('transfer', 'transfer_reversal', 'application_fee', 'application_fee_refund', 'payout', 'dispute'))");
            DB::statement('ALTER TABLE stripe_settlement_objects ADD CONSTRAINT ck_sso_amount_positive CHECK (amount_minor > 0)');
            DB::statement('ALTER TABLE stripe_settlement_objects ADD CONSTRAINT ck_sso_fee_non_negative CHECK (fee_minor IS NULL OR fee_minor >= 0)');
            DB::statement("ALTER TABLE stripe_settlement_objects ADD CONSTRAINT ck_sso_currency CHECK (currency ~ '^[A-Z]{3}$')");
            DB::statement('ALTER TABLE stripe_settlement_objects ADD CONSTRAINT ck_sso_status_rank CHECK (status_rank >= 0)');
        }

        Schema::table('supplier_earning_ledger_entries', function (Blueprint $table): void {
            $table->foreign('settlement_object_id', 'fk_sele_settlement_object')
                ->references('id')
                ->on('stripe_settlement_objects')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE stripe_settlement_objects, supplier_earning_ledger_entries IN ACCESS EXCLUSIVE MODE');
        }

        if (
            DB::table('stripe_settlement_objects')->exists()
            || DB::table('supplier_earning_ledger_entries')->whereNotNull('settlement_object_id')->exists()
        ) {
            throw new RuntimeException('Retain persisted stripe settlement objects on rollback.');
        }

        Schema::table('supplier_earning_ledger_entries', function (Blueprint $table): void {
            $table->dropForeign('fk_sele_settlement_object');
        });

        Schema::dropIfExists('stripe_settlement_objects');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
