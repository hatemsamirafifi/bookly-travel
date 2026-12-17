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

        Schema::create('provider_effects', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_account');
            $table->boolean('livemode');
            $table->enum('type', ['charge', 'refund']);
            $table->string('provider_id');
            $table->foreignId('booking_id')->constrained();
            $table->foreignId('payment_id')->unique()->constrained();
            $table->foreignId('ledger_entry_id')->unique()->constrained('financial_ledger_entries');
            $table->foreignId('charge_effect_id')->nullable()->index()->constrained('provider_effects');
            $table->integer('amount');
            $table->char('currency', 3);
            $table->timestamps();

            $table->unique(['provider_account', 'livemode', 'type', 'provider_id'], 'provider_effects_identity_unique');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE provider_effects ADD CONSTRAINT provider_effects_positive_amount_check CHECK (amount > 0)');
            DB::statement("ALTER TABLE provider_effects ADD CONSTRAINT provider_effects_charge_link_check CHECK (
                (type = 'charge' AND charge_effect_id IS NULL) OR (type = 'refund' AND charge_effect_id IS NOT NULL)
            )");
        }

        Schema::table('bookings', function (Blueprint $table): void {
            $table->foreignId('confirmed_charge_effect_id')->nullable()->unique()->constrained('provider_effects');
        });

        DB::statement("CREATE UNIQUE INDEX payments_intent_type_unverified_unique ON payments (stripe_payment_intent_id, type)
            WHERE type <> 'refund' OR stripe_refund_id IS NULL");
        Schema::table('payments', fn (Blueprint $table) => $table->dropUnique('payments_intent_type_unique'));
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE bookings, payments, provider_effects IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('provider_effects')->exists() || DB::table('bookings')->whereNotNull('confirmed_charge_effect_id')->exists()) {
            throw new RuntimeException('Verified financial history prevents rolling back provider effects.');
        }

        if (DB::table('payments')->select(['stripe_payment_intent_id', 'type'])
            ->groupBy('stripe_payment_intent_id', 'type')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Multiple refund payments prevent restoring the previous payment index.');
        }

        Schema::table('payments', fn (Blueprint $table) => $table->unique(['stripe_payment_intent_id', 'type'], 'payments_intent_type_unique'));
        DB::statement('DROP INDEX payments_intent_type_unverified_unique');
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropForeign(['confirmed_charge_effect_id']);
            $table->dropUnique(['confirmed_charge_effect_id']);
            $table->dropColumn('confirmed_charge_effect_id');
        });
        Schema::dropIfExists('provider_effects');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
