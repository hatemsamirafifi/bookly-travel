<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            // Retain the accepted identity even if the partner account is later removed.
            $table->unsignedBigInteger('accepted_partner_id')->nullable();
        });

        Schema::create('booking_notification_intents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->string('purpose', 32);
            $table->string('recipient_kind', 16);
            $table->unsignedBigInteger('recipient_user_id')->nullable();
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->string('deduplication_key', 160)->unique();
            $table->string('alert_reason', 48)->nullable();
            $table->string('subject_type', 32)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->useCurrent();
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('skipped_at')->nullable();
            $table->timestamp('ambiguous_at')->nullable();
            $table->string('last_error', 48)->nullable();
            $table->timestamps();

            $table->index(['booking_id', 'purpose']);
            $table->index(['sent_at', 'skipped_at', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE bookings, booking_notification_intents IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('booking_notification_intents')->exists()
            || DB::table('bookings')->whereNotNull('accepted_partner_id')->exists()) {
            throw new RuntimeException('Retain the notification history and accepted booking identities during application rollback.');
        }

        Schema::drop('booking_notification_intents');
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn('accepted_partner_id'));
    }
};
