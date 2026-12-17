<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_intent_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('booking_id')->constrained();
            $table->string('idempotency_key')->unique();
            $table->unsignedInteger('amount');
            $table->string('currency', 3);
            $table->string('provider_account');
            $table->boolean('livemode');
            $table->string('destination_account_id')->nullable();
            $table->unsignedInteger('application_fee_amount')->nullable();
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->jsonb('metadata');
            $table->string('replaces_payment_intent_id')->nullable();
            $table->string('stripe_payment_intent_id')->nullable()->unique();
            $table->text('client_secret')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->index(['booking_id', 'resolved_at']);
        });

        DB::statement('CREATE UNIQUE INDEX payment_intent_requests_one_open_per_booking
            ON payment_intent_requests (booking_id) WHERE resolved_at IS NULL');
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('LOCK TABLE payment_intent_requests IN ACCESS EXCLUSIVE MODE');
            }
            if (DB::table('payment_intent_requests')->exists()) {
                throw new RuntimeException('Cannot drop retained PaymentIntent request identities.');
            }

            Schema::drop('payment_intent_requests');
        });
    }
};
