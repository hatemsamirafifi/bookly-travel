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

        Schema::create('partner_memberships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('partner_id');
            $table->unsignedBigInteger('user_id');
            $table->string('role', 20);
            $table->string('status', 20)->default('active');
            $table->unsignedBigInteger('invited_by_user_id')->nullable();
            $table->timestampTz('suspended_at')->nullable();
            $table->string('suspend_reason', 255)->nullable();
            $table->timestampsTz();

            $table->unique(['partner_id', 'user_id'], 'uq_pm_partner_user');
            $table->unique('user_id', 'uq_pm_user');
            $table->index('partner_id', 'ix_pm_partner');
            $table->index('user_id', 'ix_pm_user');

            $table->foreign('partner_id', 'fk_pm_partner')
                ->references('id')
                ->on('partners')
                ->restrictOnDelete();
            $table->foreign('user_id', 'fk_pm_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('invited_by_user_id', 'fk_pm_inviter')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE partner_memberships ADD CONSTRAINT ck_pm_role CHECK (role IN ('owner', 'catalog', 'booking', 'finance', 'marketing', 'read_only'))");
            DB::statement("ALTER TABLE partner_memberships ADD CONSTRAINT ck_pm_status CHECK (status IN ('active', 'suspended'))");
            DB::statement("ALTER TABLE partner_memberships ADD CONSTRAINT ck_pm_owner_active CHECK (role <> 'owner' OR status = 'active')");
            DB::statement("ALTER TABLE partner_memberships ADD CONSTRAINT ck_pm_suspended_fields CHECK ((status = 'active' AND suspended_at IS NULL AND suspend_reason IS NULL) OR (status = 'suspended' AND suspended_at IS NOT NULL))");

            DB::statement("CREATE UNIQUE INDEX uq_pm_partner_active_owner ON partner_memberships (partner_id) WHERE (role = 'owner' AND status = 'active')");

            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION partner_memberships_owner_guard()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' AND OLD.role = 'owner' THEN
        RAISE EXCEPTION 'partner_memberships_owner_guard: last-owner removal'
            USING ERRCODE = 'P0001';
    ELSIF TG_OP = 'UPDATE' AND OLD.role = 'owner'
          AND (NEW.role IS DISTINCT FROM OLD.role
               OR NEW.status IS DISTINCT FROM OLD.status
               OR NEW.partner_id IS DISTINCT FROM OLD.partner_id
               OR NEW.user_id IS DISTINCT FROM OLD.user_id) THEN
        RAISE EXCEPTION 'partner_memberships_owner_guard: last-owner mutation'
            USING ERRCODE = 'P0001';
    END IF;
    RETURN COALESCE(NEW, OLD);
END;
$$;
SQL);

            DB::statement('CREATE TRIGGER trg_partner_memberships_owner_guard BEFORE UPDATE OR DELETE ON partner_memberships FOR EACH ROW EXECUTE FUNCTION partner_memberships_owner_guard()');
        }
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE partner_memberships IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('partner_memberships')->exists()) {
            throw new RuntimeException('Retain persisted partner memberships on rollback.');
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS trg_partner_memberships_owner_guard ON partner_memberships');
            DB::statement('DROP FUNCTION IF EXISTS partner_memberships_owner_guard()');
        }

        Schema::dropIfExists('partner_memberships');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
