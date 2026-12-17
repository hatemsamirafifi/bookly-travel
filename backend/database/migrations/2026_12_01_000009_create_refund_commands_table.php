<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refund_commands', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->constrained();
            $table->foreignId('charge_effect_id')->nullable()->unique()->constrained('provider_effects');
            $table->string('command_key', 64)->unique();
            $table->string('status', 24)->default('pending');
            $table->string('idempotency_key', 255)->nullable();
            $table->unsignedInteger('requested_amount')->nullable();
            $table->boolean('reverse_transfer')->default(false);
            $table->boolean('refund_application_fee')->default(false);
            $table->boolean('legacy_intent_request')->default(false);
            $table->string('provider_refund_id')->nullable();
            $table->timestampTz('first_attempted_at')->nullable();
            $table->timestampTz('next_attempt_at');
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_result', 64)->nullable();
            $table->timestampsTz();

            $table->index(['status', 'next_attempt_at']);
            $table->index(['booking_id', 'status']);
        });

        Schema::create('refund_observations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('charge_effect_id')->constrained('provider_effects');
            $table->string('provider_refund_id');
            $table->unsignedInteger('amount');
            $table->string('status', 24);
            $table->unique(['charge_effect_id', 'provider_refund_id']);
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE refund_commands, refund_observations IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('refund_commands')->exists() || DB::table('refund_observations')->exists()) {
            throw new RuntimeException('Refund commands or observations exist. Preserve them before attempting a compatible rollback.');
        }

        Schema::dropIfExists('refund_observations');
        Schema::dropIfExists('refund_commands');
    }
};
