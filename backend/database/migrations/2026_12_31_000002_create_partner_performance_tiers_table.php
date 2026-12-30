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

        Schema::create('partner_performance_tiers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('partner_id');
            $table->string('tier_code', 32);
            $table->timestampTz('evaluation_period_start');
            $table->timestampTz('evaluation_period_end');
            $table->jsonb('metrics_snapshot')->default('{}');
            $table->timestampTz('effective_from');
            $table->timestampTz('effective_until')->nullable();
            $table->string('status', 20)->default('active');
            $table->unsignedBigInteger('evaluated_by_user_id')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestampsTz();

            $table->index(['partner_id', 'status', 'effective_from', 'effective_until'], 'ix_ppt_partner_status_window');

            $table->foreign('partner_id', 'fk_ppt_partner')
                ->references('id')
                ->on('partners')
                ->restrictOnDelete();
            $table->foreign('evaluated_by_user_id', 'fk_ppt_evaluated_by')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE partner_performance_tiers ADD CONSTRAINT ck_ppt_tier_code CHECK (length(btrim(tier_code)) > 0)');
            DB::statement('ALTER TABLE partner_performance_tiers ADD CONSTRAINT ck_ppt_eval_period CHECK (evaluation_period_end > evaluation_period_start)');
            DB::statement('ALTER TABLE partner_performance_tiers ADD CONSTRAINT ck_ppt_prospective CHECK (effective_from >= evaluation_period_end)');
            DB::statement('ALTER TABLE partner_performance_tiers ADD CONSTRAINT ck_ppt_window CHECK (effective_until IS NULL OR effective_until > effective_from)');
            DB::statement("ALTER TABLE partner_performance_tiers ADD CONSTRAINT ck_ppt_status CHECK (status IN ('active', 'superseded', 'revoked'))");

            DB::statement(<<<'SQL'
ALTER TABLE partner_performance_tiers
    ADD CONSTRAINT partner_performance_tiers_no_active_overlap
    EXCLUDE USING gist (
        partner_id WITH =,
        tstzrange(effective_from, COALESCE(effective_until, 'infinity'::timestamptz), '[)') WITH &&
    )
    WHERE (status = 'active')
SQL);
        }
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE partner_performance_tiers IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('partner_performance_tiers')->exists()) {
            throw new RuntimeException('Retain persisted partner performance tiers on rollback.');
        }

        Schema::dropIfExists('partner_performance_tiers');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
