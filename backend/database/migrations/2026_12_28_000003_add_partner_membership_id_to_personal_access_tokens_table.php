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

        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->unsignedBigInteger('partner_membership_id')->nullable();
            $table->foreign('partner_membership_id', 'fk_pat_membership')
                ->references('id')
                ->on('partner_memberships')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX ix_pat_membership ON personal_access_tokens (partner_membership_id) WHERE partner_membership_id IS NOT NULL');
        }
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE personal_access_tokens IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('personal_access_tokens')->whereNotNull('partner_membership_id')->exists()) {
            throw new RuntimeException('Retain membership-bound personal access tokens on rollback.');
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS ix_pat_membership');
            DB::statement('ALTER TABLE personal_access_tokens DROP CONSTRAINT IF EXISTS fk_pat_membership');
            DB::statement('ALTER TABLE personal_access_tokens DROP COLUMN IF EXISTS partner_membership_id');
        } else {
            Schema::table('personal_access_tokens', function (Blueprint $table): void {
                $table->dropForeign('fk_pat_membership');
                $table->dropColumn('partner_membership_id');
            });
        }
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
