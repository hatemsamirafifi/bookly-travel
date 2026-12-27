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
        Schema::table('stripe_webhook_events', function (Blueprint $table): void {
            $table->timestamp('quarantined_at')->nullable();
            $table->string('quarantine_reason', 64)->nullable();
            $table->string('quarantine_class', 32)->nullable();
            $table->timestamp('quarantine_released_at')->nullable();
            $table->foreignId('quarantine_released_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->unsignedInteger('quarantine_release_count')->default(0);
            $table->unsignedInteger('quarantine_attempt_floor')->default(0);
            $table->index(['processing_status', 'quarantined_at'], 'stripe_inbox_quarantine_idx');
        });
    }

    public function down(): void
    {
        $this->boundPostgresLocks();
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE stripe_webhook_events IN ACCESS EXCLUSIVE MODE');
        }
        if (
            DB::table('stripe_webhook_events')
                ->whereNotNull('quarantined_at')
                ->orWhereNotNull('quarantine_reason')
                ->orWhere('quarantine_release_count', '>', 0)
                ->exists()
        ) {
            throw new RuntimeException('Retain or restore financial inbox quarantine evidence before rolling back.');
        }

        Schema::table('stripe_webhook_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('quarantine_released_by_user_id');
            $table->dropIndex('stripe_inbox_quarantine_idx');
            $table->dropColumn([
                'quarantined_at',
                'quarantine_reason',
                'quarantine_class',
                'quarantine_released_at',
                'quarantine_release_count',
                'quarantine_attempt_floor',
            ]);
        });
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
