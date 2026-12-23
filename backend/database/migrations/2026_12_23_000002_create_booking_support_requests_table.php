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

        Schema::create('booking_support_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 32)->unique('booking_support_requests_reference_unique');
            $table->foreignId('booking_id')->constrained('bookings')->restrictOnDelete();
            $table->foreignId('accepted_partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('category', 32);
            $table->string('status', 16)->default('open');
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('assigned_at')->nullable();
            $table->foreignId('follow_up_of_request_id')->nullable()->constrained('booking_support_requests')->restrictOnDelete();
            $table->text('request_body');
            $table->text('resolution_body')->nullable();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->string('idempotency_key', 128);
            $table->char('payload_fingerprint', 64);
            $table->timestampsTz();

            $table->unique(['accepted_partner_id', 'created_by_user_id', 'idempotency_key'], 'booking_support_requests_idempotency_unique');
            $table->index(['accepted_partner_id', 'created_at', 'id'], 'booking_support_requests_supplier_chronology_idx');
            $table->index(['booking_id', 'created_at', 'id'], 'booking_support_requests_booking_history_idx');
            $table->index(['status', 'assigned_to_user_id', 'created_at', 'id'], 'booking_support_requests_queue_idx');
            $table->index(['follow_up_of_request_id'], 'booking_support_requests_follow_up_idx');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE booking_support_requests ADD CONSTRAINT booking_support_requests_reference_nonempty_check CHECK (length(btrim(reference)) > 0)');
            DB::statement("ALTER TABLE booking_support_requests ADD CONSTRAINT booking_support_requests_category_check CHECK (category IN ('payment_or_refund', 'booking_or_cancellation', 'other_booking_issue'))");
            DB::statement("ALTER TABLE booking_support_requests ADD CONSTRAINT booking_support_requests_status_check CHECK (status IN ('open', 'resolved'))");
            DB::statement('ALTER TABLE booking_support_requests ADD CONSTRAINT booking_support_requests_request_body_len_check CHECK (char_length(btrim(request_body)) >= 1 AND char_length(request_body) <= 2000)');
            DB::statement("ALTER TABLE booking_support_requests ADD CONSTRAINT booking_support_requests_resolution_state_check CHECK (
                (status = 'open' AND resolution_body IS NULL AND resolved_at IS NULL AND resolved_by_user_id IS NULL)
                OR (status = 'resolved' AND resolution_body IS NOT NULL AND char_length(btrim(resolution_body)) >= 1 AND char_length(resolution_body) <= 2000 AND resolved_at IS NOT NULL AND resolved_by_user_id IS NOT NULL)
            )");
            DB::statement('ALTER TABLE booking_support_requests ADD CONSTRAINT booking_support_requests_assignment_state_check CHECK (
                (assigned_to_user_id IS NULL AND assigned_at IS NULL)
                OR (assigned_to_user_id IS NOT NULL AND assigned_at IS NOT NULL)
            )');
            DB::statement('ALTER TABLE booking_support_requests ADD CONSTRAINT booking_support_requests_no_self_follow_up_check CHECK (follow_up_of_request_id IS NULL OR follow_up_of_request_id <> id)');
            DB::statement('ALTER TABLE booking_support_requests ADD CONSTRAINT booking_support_requests_idempotency_nonempty_check CHECK (length(btrim(idempotency_key)) > 0 AND length(payload_fingerprint) = 64)');
            DB::statement('ALTER TABLE booking_support_requests ADD CONSTRAINT booking_support_requests_version_positive_check CHECK (version >= 1)');
        }
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE booking_support_requests IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('booking_support_requests')->exists()) {
            throw new RuntimeException('Retain booking support request evidence on rollback.');
        }

        Schema::dropIfExists('booking_support_requests');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
