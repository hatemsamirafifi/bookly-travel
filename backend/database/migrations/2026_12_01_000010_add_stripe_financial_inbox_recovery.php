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
            $table->jsonb('financial_facts')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamp('reconcile_due_at')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->unsignedInteger('reconcile_attempts')->default(0);
            $table->string('unresolved_reason', 64)->nullable();
            $table->index(['reconciled_at', 'reconcile_due_at', 'lease_expires_at'], 'stripe_inbox_recovery_idx');
        });
    }

    public function down(): void
    {
        $this->boundPostgresLocks();
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE stripe_webhook_events IN ACCESS EXCLUSIVE MODE');
        }
        if (DB::table('stripe_webhook_events')->whereNotNull('financial_facts')->orWhere('reconcile_attempts', '>', 0)->exists()) {
            throw new RuntimeException('Retain or restore financial inbox evidence before rolling back reconciliation.');
        }

        Schema::table('stripe_webhook_events', function (Blueprint $table): void {
            $table->dropIndex('stripe_inbox_recovery_idx');
            $table->dropColumn([
                'financial_facts', 'reconciled_at', 'reconcile_due_at', 'lease_expires_at',
                'lease_token', 'reconcile_attempts', 'unresolved_reason',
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
