<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->boundPostgresLocks();

        $inserted = DB::select(<<<'SQL'
INSERT INTO partner_memberships (partner_id, user_id, role, status, created_at, updated_at)
SELECT p.id, p.user_id, 'owner', 'active', COALESCE(p.created_at, now()), now()
FROM partners p
WHERE NOT EXISTS (
    SELECT 1
    FROM partner_memberships m
    WHERE m.partner_id = p.id AND m.user_id = p.user_id
)
RETURNING id, partner_id
SQL);

        foreach ($inserted as $row) {
            DB::table('governance_audit_logs')->insert([
                'actor_type' => 'system',
                'actor_id' => null,
                'action' => 'partner.member.owner_backfill',
                'target_type' => 'membership',
                'target_id' => (int) $row->id,
                'before_state' => null,
                'after_state' => json_encode(['role' => 'owner', 'status' => 'active'], JSON_THROW_ON_ERROR),
                'metadata' => json_encode([
                    'partner_id' => (int) $row->partner_id,
                    'source' => 'partners.user_id',
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $this->boundPostgresLocks();

            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('LOCK TABLE partner_memberships IN ACCESS EXCLUSIVE MODE');
            }

            $nonMirrorExists = DB::selectOne(<<<'SQL'
SELECT 1
FROM partner_memberships m
WHERE NOT (
    m.role = 'owner'
    AND m.status = 'active'
    AND EXISTS (
        SELECT 1
        FROM partners p
        WHERE p.id = m.partner_id AND p.user_id = m.user_id
    )
)
LIMIT 1
SQL);

            if ($nonMirrorExists !== null) {
                throw new RuntimeException('Refuse to roll back partner owner backfill while non-mirror memberships exist.');
            }

            if (DB::table('partner_member_invitations')->exists()) {
                throw new RuntimeException('Refuse to roll back partner owner backfill while partner member invitations exist.');
            }

            if (DB::table('personal_access_tokens')->whereNotNull('partner_membership_id')->exists()) {
                throw new RuntimeException('Refuse to roll back partner owner backfill while membership-bound tokens exist.');
            }

            if (DB::connection()->getDriverName() !== 'pgsql') {
                DB::table('partner_memberships')->delete();

                return;
            }

            DB::statement('ALTER TABLE partner_memberships DISABLE TRIGGER trg_partner_memberships_owner_guard');

            try {
                DB::statement(<<<'SQL'
DELETE FROM partner_memberships m
WHERE m.role = 'owner'
  AND m.status = 'active'
  AND EXISTS (
      SELECT 1
      FROM partners p
      WHERE p.id = m.partner_id AND p.user_id = m.user_id
  )
SQL);
            } finally {
                DB::statement('ALTER TABLE partner_memberships ENABLE TRIGGER trg_partner_memberships_owner_guard');
            }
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
