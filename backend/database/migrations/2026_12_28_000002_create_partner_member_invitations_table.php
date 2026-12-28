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

        Schema::create('partner_member_invitations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('partner_id');
            $table->unsignedBigInteger('inviter_user_id');
            $table->string('email', 255);
            $table->string('proposed_role', 20);
            $table->string('token_hash', 64);
            $table->string('status', 20)->default('pending');
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->unsignedBigInteger('accepted_membership_id')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->smallInteger('resend_count')->default(0);
            $table->timestampTz('last_sent_at')->nullable();
            $table->timestampsTz();

            $table->unique('token_hash', 'uq_pmi_token_hash');
            $table->index('partner_id', 'ix_pmi_partner');

            $table->foreign('partner_id', 'fk_pmi_partner')
                ->references('id')
                ->on('partners')
                ->restrictOnDelete();
            $table->foreign('inviter_user_id', 'fk_pmi_inviter')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('cancelled_by_user_id', 'fk_pmi_cancelledby')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('accepted_membership_id', 'fk_pmi_membership')
                ->references('id')
                ->on('partner_memberships')
                ->restrictOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE partner_member_invitations ADD CONSTRAINT ck_pmi_role CHECK (proposed_role IN ('catalog', 'booking', 'finance', 'marketing', 'read_only'))");
            DB::statement("ALTER TABLE partner_member_invitations ADD CONSTRAINT ck_pmi_status CHECK (status IN ('pending', 'accepted', 'cancelled', 'expired'))");
            DB::statement('ALTER TABLE partner_member_invitations ADD CONSTRAINT ck_pmi_token CHECK (length(btrim(token_hash)) = 64)');
            DB::statement('ALTER TABLE partner_member_invitations ADD CONSTRAINT ck_pmi_expiry CHECK (expires_at > created_at)');
            DB::statement("ALTER TABLE partner_member_invitations ADD CONSTRAINT ck_pmi_email_norm CHECK (email = lower(email) AND btrim(email) <> '' AND position('..' IN email) = 0)");
            DB::statement('ALTER TABLE partner_member_invitations ADD CONSTRAINT ck_pmi_resend CHECK (resend_count >= 0 AND resend_count <= 25)');

            DB::statement("CREATE INDEX ix_pmi_partner_pending ON partner_member_invitations (partner_id) WHERE (status = 'pending')");
            DB::statement("CREATE UNIQUE INDEX uq_pmi_partner_email_pending ON partner_member_invitations (partner_id, lower(email)) WHERE (status = 'pending')");
        }
    }

    public function down(): void
    {
        $this->boundPostgresLocks();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE partner_member_invitations IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('partner_member_invitations')->exists()) {
            throw new RuntimeException('Retain persisted partner member invitations on rollback.');
        }

        Schema::dropIfExists('partner_member_invitations');
    }

    private function boundPostgresLocks(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
        }
    }
};
