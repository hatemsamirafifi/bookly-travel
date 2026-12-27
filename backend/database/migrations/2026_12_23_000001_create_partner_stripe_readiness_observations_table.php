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

        Schema::create('partner_stripe_readiness_observations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->string('stripe_account_id', 255);
            $table->boolean('livemode');
            $table->timestampTz('observed_at');
            $table->string('source', 48);
            $table->string('source_event_id', 255)->nullable();
            $table->timestampTz('source_event_created_at')->nullable();
            $table->unsignedBigInteger('source_sequence')->nullable();
            $table->boolean('charges_enabled');
            $table->boolean('payouts_enabled');
            $table->boolean('details_submitted');
            $table->boolean('onboarding_completed');
            $table->boolean('is_conflicting')->default(false);
            $table->timestampsTz();

            $table->unique(['partner_id', 'stripe_account_id', 'livemode'], 'partner_stripe_readiness_partner_account_mode_unique');
            $table->index(['stripe_account_id', 'livemode'], 'partner_stripe_readiness_account_mode_idx');
            $table->index(['partner_id', 'observed_at'], 'partner_stripe_readiness_partner_observed_idx');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE partner_stripe_readiness_observations ADD CONSTRAINT partner_stripe_readiness_account_nonempty_check CHECK (length(btrim(stripe_account_id)) > 0)');
            DB::statement("ALTER TABLE partner_stripe_readiness_observations ADD CONSTRAINT partner_stripe_readiness_source_check CHECK (source IN ('stripe_webhook', 'stripe_account_create', 'stripe_status_sync', 'deterministic_observation'))");
            DB::statement('ALTER TABLE partner_stripe_readiness_observations ADD CONSTRAINT partner_stripe_readiness_event_id_nonempty_check CHECK (source_event_id IS NULL OR length(btrim(source_event_id)) > 0)');
        }
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE partner_stripe_readiness_observations IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('partner_stripe_readiness_observations')->exists()) {
            throw new RuntimeException('Retain persisted Stripe Connect readiness observations on rollback.');
        }

        Schema::dropIfExists('partner_stripe_readiness_observations');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
