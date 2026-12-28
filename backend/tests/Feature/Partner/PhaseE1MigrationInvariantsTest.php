<?php

namespace Tests\Feature\Partner;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * PostgreSQL schema invariants for the four additive E1 migrations.
 *
 * Manages schema state directly against the disposable `bookly_test` database
 * rather than wrapping DDL inside RefreshDatabase transactions. Every test
 * leaves a clean, empty, fully migrated schema in place.
 */
class PhaseE1MigrationInvariantsTest extends TestCase
{
    private const E1_MIGRATIONS = [
        '2026_12_28_000001_create_partner_memberships_table',
        '2026_12_28_000002_create_partner_member_invitations_table',
        '2026_12_28_000003_add_partner_membership_id_to_personal_access_tokens_table',
        '2026_12_28_000004_backfill_partner_owner_memberships',
    ];

    private const BASELINE_CUTOFF = '2026_12_27_000001_add_stripe_financial_inbox_quarantine';

    protected function setUp(): void
    {
        parent::setUp();

        $exit = Artisan::call('migrate:fresh', ['--force' => true]);
        if ($exit !== 0) {
            throw new RuntimeException('migrate:fresh failed: ' . Artisan::output());
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->app)) {
                $exit = Artisan::call('migrate:fresh', ['--force' => true]);
                if ($exit !== 0) {
                    throw new RuntimeException('tearDown migrate:fresh failed: ' . Artisan::output());
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_fresh_install_enforces_constraints_indexes_fks_and_owner_guard(): void
    {
        $this->assertTrue(Schema::hasTable('partner_memberships'));
        $this->assertTrue(Schema::hasTable('partner_member_invitations'));
        $this->assertTrue(Schema::hasColumn('personal_access_tokens', 'partner_membership_id'));

        // Unique constraints and named checks/FKs.
        $this->assertConstraintExists('uq_pm_partner_user', 'u');
        $this->assertConstraintExists('uq_pm_user', 'u');
        $this->assertConstraintExists('ck_pm_role', 'c');
        $this->assertConstraintExists('ck_pm_status', 'c');
        $this->assertConstraintExists('ck_pm_owner_active', 'c');
        $this->assertConstraintExists('ck_pm_suspended_fields', 'c');
        $this->assertConstraintExists('fk_pm_partner', 'f');
        $this->assertConstraintExists('fk_pm_user', 'f');
        $this->assertConstraintExists('fk_pm_inviter', 'f');

        $this->assertConstraintExists('uq_pmi_token_hash', 'u');
        $this->assertConstraintExists('ck_pmi_role', 'c');
        $this->assertConstraintExists('ck_pmi_status', 'c');
        $this->assertConstraintExists('ck_pmi_token', 'c');
        $this->assertConstraintExists('ck_pmi_expiry', 'c');
        $this->assertConstraintExists('ck_pmi_email_norm', 'c');
        $this->assertConstraintExists('ck_pmi_resend', 'c');
        $this->assertConstraintExists('fk_pmi_partner', 'f');
        $this->assertConstraintExists('fk_pmi_inviter', 'f');
        $this->assertConstraintExists('fk_pmi_cancelledby', 'f');
        $this->assertConstraintExists('fk_pmi_membership', 'f');
        $this->assertConstraintExists('fk_pat_membership', 'f');

        // Secondary and partial indexes.
        $this->assertIndexExists('ix_pm_partner');
        $this->assertIndexExists('ix_pm_user');
        $this->assertIndexExists('uq_pm_partner_active_owner');
        $this->assertIndexExists('ix_pmi_partner');
        $this->assertIndexExists('ix_pmi_partner_pending');
        $this->assertIndexExists('uq_pmi_partner_email_pending');
        $this->assertIndexExists('ix_pat_membership');

        // The pending-email uniqueness index is expression-based on lower(email).
        $pendingEmailIndex = DB::selectOne(
            'SELECT indexdef FROM pg_indexes WHERE indexname = ?',
            ['uq_pmi_partner_email_pending'],
        );
        $this->assertNotNull($pendingEmailIndex);
        $this->assertNotFalse(stripos((string) $pendingEmailIndex->indexdef, 'lower('));

        $now = now()->toDateTimeString();
        $ownerUserId = $this->insertUser();
        $staffUserId = $this->insertUser();
        $extraUserId = $this->insertUser();
        $otherOwnerUserId = $this->insertUser();
        $partnerId = $this->insertPartner($ownerUserId);
        $otherPartnerId = $this->insertPartner($otherOwnerUserId);

        $ownerMembershipId = $this->insertMembership($partnerId, $ownerUserId, 'owner', 'active');
        $staffMembershipId = $this->insertMembership($partnerId, $staffUserId, 'catalog', 'active');

        $this->assertTriggerEnabled();

        // uq_pm_partner_user / uq_pm_user.
        $this->assertSqlState(
            '23505',
            fn () => DB::table('partner_memberships')->insert(
                $this->membershipRow($partnerId, $ownerUserId, 'catalog', 'active')
            ),
            'membership partner/user pair unique',
        );
        $this->assertSqlState(
            '23505',
            fn () => DB::table('partner_memberships')->insert(
                $this->membershipRow($otherPartnerId, $staffUserId, 'catalog', 'active')
            ),
            'one membership per user',
        );

        // Partial unique active owner index.
        $this->assertSqlState(
            '23505',
            fn () => DB::table('partner_memberships')->insert(
                $this->membershipRow($partnerId, $extraUserId, 'owner', 'active')
            ),
            'one active owner per partner',
        );

        // Membership CHECK constraints.
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_memberships')->insert(
                $this->membershipRow($partnerId, $extraUserId, 'manager', 'active')
            ),
            'ck_pm_role',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_memberships')->insert(
                $this->membershipRow($partnerId, $extraUserId, 'catalog', 'removed')
            ),
            'ck_pm_status',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_memberships')->insert(
                $this->membershipRow($partnerId, $extraUserId, 'owner', 'suspended', [
                    'suspended_at' => $now,
                    'suspend_reason' => 'Owner cannot be suspended',
                ])
            ),
            'ck_pm_owner_active',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_memberships')->insert(
                $this->membershipRow($partnerId, $extraUserId, 'catalog', 'active', [
                    'suspended_at' => $now,
                ])
            ),
            'ck_pm_suspended_fields active with suspended_at',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_memberships')->insert(
                $this->membershipRow($partnerId, $extraUserId, 'catalog', 'active', [
                    'suspend_reason' => 'Unexpected reason',
                ])
            ),
            'ck_pm_suspended_fields active with suspend_reason',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_memberships')->insert(
                $this->membershipRow($partnerId, $extraUserId, 'catalog', 'suspended')
            ),
            'ck_pm_suspended_fields suspended without suspended_at',
        );

        // Owner guard trigger refuses DELETE and protected UPDATE columns.
        $this->assertSqlState(
            'P0001',
            fn () => DB::table('partner_memberships')->where('id', $ownerMembershipId)->delete(),
            'owner delete guard',
        );
        $this->assertSqlState(
            'P0001',
            fn () => DB::table('partner_memberships')->where('id', $ownerMembershipId)->update([
                'role' => 'catalog',
            ]),
            'owner role guard',
        );
        $this->assertSqlState(
            'P0001',
            fn () => DB::table('partner_memberships')->where('id', $ownerMembershipId)->update([
                'status' => 'suspended',
                'suspended_at' => $now,
            ]),
            'owner status guard',
        );
        $this->assertSqlState(
            'P0001',
            fn () => DB::table('partner_memberships')->where('id', $ownerMembershipId)->update([
                'user_id' => $staffUserId,
            ]),
            'owner user_id guard',
        );
        $this->assertSqlState(
            'P0001',
            fn () => DB::table('partner_memberships')->where('id', $ownerMembershipId)->update([
                'partner_id' => $otherPartnerId,
            ]),
            'owner partner_id guard',
        );

        $ownerRow = DB::table('partner_memberships')->where('id', $ownerMembershipId)->first();
        $this->assertNotNull($ownerRow);
        $this->assertSame('owner', $ownerRow->role);
        $this->assertSame('active', $ownerRow->status);
        $this->assertSame($partnerId, (int) $ownerRow->partner_id);
        $this->assertSame($ownerUserId, (int) $ownerRow->user_id);

        // Invitation constraints, token hash uniqueness, and pending uniqueness.
        $pendingEmail = 'staff@example.test';
        $pendingHash = hash('sha256', 'e1-pending-invite');
        $invitationId = DB::table('partner_member_invitations')->insertGetId(
            $this->invitationRow($partnerId, $ownerUserId, [
                'email' => $pendingEmail,
                'token_hash' => $pendingHash,
            ])
        );

        $this->assertSqlState(
            '23505',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, [
                    'token_hash' => $pendingHash,
                ])
            ),
            'uq_pmi_token_hash',
        );
        // ck_pmi_email_norm stores only lowercase emails, so the lower(email)
        // expression index manifests as an exact duplicate for valid rows.
        $this->assertSqlState(
            '23505',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, [
                    'email' => $pendingEmail,
                ])
            ),
            'uq_pmi_partner_email_pending',
        );

        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, ['proposed_role' => 'owner'])
            ),
            'ck_pmi_role rejects owner',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, ['status' => 'revoked'])
            ),
            'ck_pmi_status',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, ['token_hash' => str_repeat('a', 63)])
            ),
            'ck_pmi_token short hash',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, ['token_hash' => str_repeat('b', 40)])
            ),
            'ck_pmi_token exact length',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, [
                    'created_at' => $now,
                    'expires_at' => $now,
                ])
            ),
            'ck_pmi_expiry',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, ['email' => 'Staff@Example.test'])
            ),
            'ck_pmi_email_norm uppercase',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, ['email' => '   '])
            ),
            'ck_pmi_email_norm blank',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, ['email' => 'a..b@example.test'])
            ),
            'ck_pmi_email_norm double dot',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, ['resend_count' => -1])
            ),
            'ck_pmi_resend negative',
        );
        $this->assertSqlState(
            '23514',
            fn () => DB::table('partner_member_invitations')->insert(
                $this->invitationRow($partnerId, $ownerUserId, ['resend_count' => 26])
            ),
            'ck_pmi_resend above cap',
        );

        // Re-invite after cancelling the previous pending row succeeds.
        DB::table('partner_member_invitations')->where('id', $invitationId)->update([
            'status' => 'cancelled',
            'cancelled_at' => $now,
            'cancelled_by_user_id' => $ownerUserId,
            'updated_at' => $now,
        ]);
        $reinviteId = DB::table('partner_member_invitations')->insertGetId(
            $this->invitationRow($partnerId, $ownerUserId, ['email' => $pendingEmail])
        );
        $this->assertGreaterThan($invitationId, $reinviteId);

        // Sanity anchor for existing fixtures.
        $this->assertTrue(DB::table('partner_memberships')->where('id', $staffMembershipId)->exists());
    }

    public function test_restrict_fks_refuse_deleting_referenced_partners_users_and_memberships(): void
    {
        $ownerUserId = $this->insertUser();
        $partnerId = $this->insertPartner($ownerUserId);
        $ownerMembershipId = $this->insertMembership($partnerId, $ownerUserId, 'owner', 'active');

        $staffUserId = $this->insertUser();
        $staffMembershipId = $this->insertMembership($partnerId, $staffUserId, 'catalog', 'active');

        $tokenId = $this->insertToken($staffUserId, $staffMembershipId);

        $this->assertSqlState(
            '23503',
            fn () => DB::table('partners')->where('id', $partnerId)->delete(),
            'restrict partner delete while memberships exist',
        );
        $this->assertTrue(DB::table('partners')->where('id', $partnerId)->exists());

        $this->assertSqlState(
            '23503',
            fn () => DB::table('users')->where('id', $staffUserId)->delete(),
            'restrict user delete while membership exists',
        );
        $this->assertTrue(DB::table('users')->where('id', $staffUserId)->exists());

        $this->assertSqlState(
            '23503',
            fn () => DB::table('partner_memberships')->where('id', $staffMembershipId)->delete(),
            'restrict membership delete while bound token exists',
        );
        $this->assertTrue(DB::table('partner_memberships')->where('id', $staffMembershipId)->exists());
        $this->assertTrue(DB::table('personal_access_tokens')->where('id', $tokenId)->exists());
    }

    public function test_upgrade_from_pre_e1_backfills_only_owner_mirrors_and_preserves_recovery_baseline(): void
    {
        [$baselinePaths, $e1Paths] = $this->migrationPaths();

        $this->assertSame(0, Artisan::call('db:wipe', ['--force' => true]));
        $this->assertSame(0, Artisan::call('migrate', [
            '--force' => true,
            '--realpath' => true,
            '--path' => $baselinePaths,
        ]));

        $this->assertFalse(Schema::hasTable('partner_memberships'));
        $this->assertFalse(Schema::hasTable('partner_member_invitations'));
        $this->assertFalse(Schema::hasColumn('personal_access_tokens', 'partner_membership_id'));

        $now = now()->toDateTimeString();

        $ownerAUserId = $this->insertUser('partner', ['email' => 'e1-owner-a@example.test']);
        $ownerBUserId = $this->insertUser('partner', ['email' => 'e1-owner-b@example.test']);
        $partnerAId = $this->insertPartner($ownerAUserId, [
            'onboarding_status' => 'approved',
            'stripe_account_id' => 'acct_e1_upgrade_a',
        ]);
        $partnerBId = $this->insertPartner($ownerBUserId, [
            'onboarding_status' => 'complete',
            'stripe_account_id' => 'acct_e1_upgrade_b',
        ]);

        $legacyTokenId = DB::table('personal_access_tokens')->insertGetId([
            'tokenable_type' => User::class,
            'tokenable_id' => $ownerAUserId,
            'name' => 'legacy-owner-token',
            'token' => hash('sha256', 'e1-upgrade-legacy-owner'),
            'abilities' => json_encode(['*']),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        for ($i = 0; $i < 8; $i++) {
            DB::table('stripe_webhook_events')->insert([
                'stripe_event_id' => 'evt_e1_unresolved_' . $i,
                'event_type' => 'charge.succeeded',
                'processing_status' => 'received',
                'payload_hash' => hash('sha256', 'e1-unresolved-' . $i),
                'reconcile_attempts' => 1,
                'unresolved_reason' => 'legacy_gap',
                'created_at' => $now,
            ]);
        }

        $captureRecovery = static function (): array {
            return DB::table('stripe_webhook_events')
                ->orderBy('id')
                ->get(['stripe_event_id', 'event_type', 'processing_status', 'reconcile_attempts', 'unresolved_reason'])
                ->map(static fn ($row): array => (array) $row)
                ->all();
        };

        $beforeRecovery = $captureRecovery();
        $this->assertCount(8, $beforeRecovery);

        $this->assertSame(0, Artisan::call('migrate', [
            '--force' => true,
            '--realpath' => true,
            '--path' => $e1Paths,
        ]));

        $this->assertTrue(Schema::hasTable('partner_memberships'));
        $this->assertTrue(Schema::hasTable('partner_member_invitations'));
        $this->assertTrue(Schema::hasColumn('personal_access_tokens', 'partner_membership_id'));

        $memberships = DB::table('partner_memberships')->orderBy('partner_id')->get();
        $this->assertCount(2, $memberships);
        $this->assertSame($partnerAId, (int) $memberships[0]->partner_id);
        $this->assertSame($ownerAUserId, (int) $memberships[0]->user_id);
        $this->assertSame('owner', $memberships[0]->role);
        $this->assertSame('active', $memberships[0]->status);
        $this->assertSame($partnerBId, (int) $memberships[1]->partner_id);
        $this->assertSame($ownerBUserId, (int) $memberships[1]->user_id);
        $this->assertSame('owner', $memberships[1]->role);
        $this->assertSame('active', $memberships[1]->status);
        $this->assertSame(0, DB::table('partner_member_invitations')->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->whereNotNull('partner_membership_id')->count());

        $auditRows = DB::table('governance_audit_logs')
            ->where('action', 'partner.member.owner_backfill')
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $auditRows);
        foreach ($auditRows as $auditRow) {
            $this->assertSame('system', $auditRow->actor_type);
            $this->assertSame('membership', $auditRow->target_type);
            $metadata = json_decode((string) $auditRow->metadata, true);
            $this->assertIsArray($metadata);
            $this->assertContains((int) $metadata['partner_id'], [$partnerAId, $partnerBId]);
            $this->assertSame('partners.user_id', $metadata['source']);
        }

        // Existing wildcard owner tokens must not be rebound or re-stamped.
        $legacyToken = DB::table('personal_access_tokens')->where('id', $legacyTokenId)->first();
        $this->assertNotNull($legacyToken);
        $this->assertNull($legacyToken->partner_membership_id);
        $this->assertSame(['*'], json_decode((string) $legacyToken->abilities, true));

        // Recovery baseline is untouched by E1.
        $this->assertSame($beforeRecovery, $captureRecovery());

        // Re-running the backfill is idempotent: zero new rows, zero audit deltas.
        $membershipCount = DB::table('partner_memberships')->count();
        $auditCount = DB::table('governance_audit_logs')
            ->where('action', 'partner.member.owner_backfill')
            ->count();

        $backfill = require base_path('database/migrations/2026_12_28_000004_backfill_partner_owner_memberships.php');
        DB::transaction(static fn () => $backfill->up());

        $this->assertSame($membershipCount, DB::table('partner_memberships')->count());
        $this->assertSame(
            $auditCount,
            DB::table('governance_audit_logs')->where('action', 'partner.member.owner_backfill')->count(),
        );
        $legacyToken = DB::table('personal_access_tokens')->where('id', $legacyTokenId)->first();
        $this->assertNotNull($legacyToken);
        $this->assertNull($legacyToken->partner_membership_id);
        $this->assertSame(['*'], json_decode((string) $legacyToken->abilities, true));
    }

    public function test_clean_rollback_and_reapply_preserve_owner_mirrors_and_trigger_enabled(): void
    {
        [$baselinePaths, $e1Paths] = $this->migrationPaths();

        $this->assertSame(0, Artisan::call('db:wipe', ['--force' => true]));
        $this->assertSame(0, Artisan::call('migrate', [
            '--force' => true,
            '--realpath' => true,
            '--path' => $baselinePaths,
        ]));

        $ownerUserId = $this->insertUser();
        $partnerId = $this->insertPartner($ownerUserId);

        $this->assertSame(0, Artisan::call('migrate', [
            '--force' => true,
            '--realpath' => true,
            '--path' => $e1Paths,
        ]));

        $this->assertSame(1, DB::table('partner_memberships')->count());
        $this->assertTriggerEnabled();

        $backfill = require base_path('database/migrations/2026_12_28_000004_backfill_partner_owner_memberships.php');

        // Clean backfill rollback removes only owner mirrors, leaves audit rows,
        // and leaves the owner guard enabled.
        DB::transaction(static fn () => $backfill->down());
        $this->assertSame(0, DB::table('partner_memberships')->count());
        $this->assertSame(
            1,
            DB::table('governance_audit_logs')->where('action', 'partner.member.owner_backfill')->count(),
        );
        $this->assertTriggerEnabled();

        DB::transaction(static fn () => $backfill->up());
        $this->assertSame(1, DB::table('partner_memberships')->count());
        $this->assertTriggerEnabled();

        // Full clean batch rollback (4 -> 3 -> 2 -> 1), then reapply.
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--force' => true]));
        $this->assertFalse(Schema::hasTable('partner_memberships'));
        $this->assertFalse(Schema::hasTable('partner_member_invitations'));
        $this->assertFalse(Schema::hasColumn('personal_access_tokens', 'partner_membership_id'));
        $this->assertTrue(DB::table('partners')->where('id', $partnerId)->exists());
        $this->assertTrue(DB::table('users')->where('id', $ownerUserId)->exists());

        $this->assertSame(0, Artisan::call('migrate', [
            '--force' => true,
            '--realpath' => true,
            '--path' => $e1Paths,
        ]));
        $this->assertTrue(Schema::hasTable('partner_memberships'));
        $this->assertTrue(Schema::hasTable('partner_member_invitations'));
        $this->assertTrue(Schema::hasColumn('personal_access_tokens', 'partner_membership_id'));
        $this->assertSame(1, DB::table('partner_memberships')->count());
        $this->assertTriggerEnabled();
    }

    public function test_populated_rollback_refuses_all_guards_and_preserves_evidence(): void
    {
        $ownerUserId = $this->insertUser();
        $partnerId = $this->insertPartner($ownerUserId);
        $ownerMembershipId = $this->insertMembership($partnerId, $ownerUserId, 'owner', 'active');

        $backfill = require base_path('database/migrations/2026_12_28_000004_backfill_partner_owner_memberships.php');
        $tokenMigration = require base_path('database/migrations/2026_12_28_000003_add_partner_membership_id_to_personal_access_tokens_table.php');
        $invitationMigration = require base_path('database/migrations/2026_12_28_000002_create_partner_member_invitations_table.php');
        $membershipMigration = require base_path('database/migrations/2026_12_28_000001_create_partner_memberships_table.php');

        // 000004 refuses when any non-mirror membership exists.
        $staffUserId = $this->insertUser();
        $staffMembershipId = $this->insertMembership($partnerId, $staffUserId, 'catalog', 'active');

        $this->assertDownRefused(
            'Refuse to roll back partner owner backfill while non-mirror memberships exist.',
            static fn () => DB::transaction(static fn () => $backfill->down()),
        );
        $this->assertTrue(DB::table('partner_memberships')->where('id', $ownerMembershipId)->exists());
        $this->assertTrue(DB::table('partner_memberships')->where('id', $staffMembershipId)->exists());
        DB::table('partner_memberships')->where('id', $staffMembershipId)->delete();

        // 000004 refuses when any invitation exists.
        $invitationId = DB::table('partner_member_invitations')->insertGetId(
            $this->invitationRow($partnerId, $ownerUserId)
        );
        $this->assertDownRefused(
            'Refuse to roll back partner owner backfill while partner member invitations exist.',
            static fn () => DB::transaction(static fn () => $backfill->down()),
        );
        $this->assertTrue(DB::table('partner_member_invitations')->where('id', $invitationId)->exists());
        DB::table('partner_member_invitations')->where('id', $invitationId)->delete();

        // 000004 refuses when any membership-bound token exists.
        $ownerBoundTokenId = $this->insertToken($ownerUserId, $ownerMembershipId);
        $this->assertDownRefused(
            'Refuse to roll back partner owner backfill while membership-bound tokens exist.',
            static fn () => DB::transaction(static fn () => $backfill->down()),
        );
        $this->assertTrue(DB::table('personal_access_tokens')->where('id', $ownerBoundTokenId)->exists());
        $this->assertTrue(DB::table('partner_memberships')->where('id', $ownerMembershipId)->exists());
        DB::table('personal_access_tokens')->where('id', $ownerBoundTokenId)->delete();

        // Clean 000004 rollback succeeds only after all blockers are removed.
        DB::transaction(static fn () => $backfill->down());
        $this->assertSame(0, DB::table('partner_memberships')->count());
        $this->assertTriggerEnabled();

        // 000003 refuses while a non-null partner_membership_id exists.
        $newStaffUserId = $this->insertUser();
        $newStaffMembershipId = $this->insertMembership($partnerId, $newStaffUserId, 'catalog', 'active');
        $staffBoundTokenId = $this->insertToken($newStaffUserId, $newStaffMembershipId);

        $this->assertDownRefused(
            'Retain membership-bound personal access tokens on rollback.',
            static fn () => DB::transaction(static fn () => $tokenMigration->down()),
        );
        $this->assertTrue(Schema::hasColumn('personal_access_tokens', 'partner_membership_id'));
        $this->assertTrue(DB::table('personal_access_tokens')->where('id', $staffBoundTokenId)->exists());
        DB::table('personal_access_tokens')->where('id', $staffBoundTokenId)->delete();

        // 000002 refuses while any invitation row exists.
        $populatedInvitationId = DB::table('partner_member_invitations')->insertGetId(
            $this->invitationRow($partnerId, $ownerUserId)
        );
        $this->assertDownRefused(
            'Retain persisted partner member invitations on rollback.',
            static fn () => DB::transaction(static fn () => $invitationMigration->down()),
        );
        $this->assertTrue(Schema::hasTable('partner_member_invitations'));
        $this->assertTrue(DB::table('partner_member_invitations')->where('id', $populatedInvitationId)->exists());
        DB::table('partner_member_invitations')->where('id', $populatedInvitationId)->delete();

        // 000001 refuses while any membership row exists.
        $this->assertDownRefused(
            'Retain persisted partner memberships on rollback.',
            static fn () => DB::transaction(static fn () => $membershipMigration->down()),
        );
        $this->assertTrue(Schema::hasTable('partner_memberships'));
        $this->assertTrue(DB::table('partner_memberships')->where('id', $newStaffMembershipId)->exists());
    }

    /** @return array{0: array<int, string>, 1: array<int, string>} */
    private function migrationPaths(): array
    {
        $migrator = app('migrator');
        $migrationFiles = $migrator->getMigrationFiles([...$migrator->paths(), app()->databasePath('migrations')]);

        $baselinePaths = array_values(array_filter(
            $migrationFiles,
            static fn (string $name): bool => strcmp($name, self::BASELINE_CUTOFF) <= 0,
            ARRAY_FILTER_USE_KEY,
        ));
        $e1Paths = array_map(
            static fn (string $name): string => $migrationFiles[$name],
            self::E1_MIGRATIONS,
        );

        return [$baselinePaths, $e1Paths];
    }

    /** @param array<string, mixed> $overrides */
    private function insertUser(string $role = 'partner', array $overrides = []): int
    {
        $now = now()->toDateTimeString();

        return DB::table('users')->insertGetId(array_merge([
            'name' => 'E1 ' . ucfirst($role) . ' ' . Str::random(4),
            'email' => 'e1-' . Str::lower(Str::random(12)) . '@example.test',
            'password' => bcrypt('Password123!'),
            'role' => $role,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    /** @param array<string, mixed> $overrides */
    private function insertPartner(int $userId, array $overrides = []): int
    {
        $now = now()->toDateTimeString();

        return DB::table('partners')->insertGetId(array_merge([
            'user_id' => $userId,
            'role' => 'partner',
            'onboarding_status' => 'approved',
            'is_active' => true,
            'stripe_account_id' => 'acct_e1_' . Str::lower(Str::random(10)),
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    /** @param array<string, mixed> $overrides */
    private function membershipRow(
        int $partnerId,
        int $userId,
        string $role = 'catalog',
        string $status = 'active',
        array $overrides = [],
    ): array {
        $now = now()->toDateTimeString();

        return array_merge([
            'partner_id' => $partnerId,
            'user_id' => $userId,
            'role' => $role,
            'status' => $status,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides */
    private function insertMembership(
        int $partnerId,
        int $userId,
        string $role = 'catalog',
        string $status = 'active',
        array $overrides = [],
    ): int {
        return DB::table('partner_memberships')->insertGetId(
            $this->membershipRow($partnerId, $userId, $role, $status, $overrides)
        );
    }

    /** @param array<string, mixed> $overrides */
    private function invitationRow(int $partnerId, int $inviterUserId, array $overrides = []): array
    {
        $now = now();

        return array_merge([
            'partner_id' => $partnerId,
            'inviter_user_id' => $inviterUserId,
            'email' => 'e1-invite-' . Str::lower(Str::random(10)) . '@example.test',
            'proposed_role' => 'catalog',
            'token_hash' => hash('sha256', Str::random(32)),
            'status' => 'pending',
            'expires_at' => $now->copy()->addDays(7)->toDateTimeString(),
            'resend_count' => 0,
            'created_at' => $now->toDateTimeString(),
            'updated_at' => $now->toDateTimeString(),
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides */
    private function insertToken(int $userId, ?int $membershipId = null, array $overrides = []): int
    {
        $now = now()->toDateTimeString();
        $row = array_merge([
            'tokenable_type' => User::class,
            'tokenable_id' => $userId,
            'name' => 'e1-test-token',
            'token' => hash('sha256', Str::random(32)),
            'abilities' => json_encode(['partner']),
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);

        if ($membershipId !== null) {
            $row['partner_membership_id'] = $membershipId;
        }

        return DB::table('personal_access_tokens')->insertGetId($row);
    }

    private function assertTriggerEnabled(): void
    {
        $trigger = DB::selectOne(
            'SELECT tgenabled FROM pg_trigger WHERE tgname = ? AND NOT tgisinternal',
            ['trg_partner_memberships_owner_guard'],
        );
        $this->assertNotNull($trigger, 'Expected partner owner guard trigger to exist.');
        $this->assertSame('O', $trigger->tgenabled, 'Expected partner owner guard trigger to be enabled.');
    }

    private function assertConstraintExists(string $name, string $type): void
    {
        $constraint = DB::selectOne(
            'SELECT conname FROM pg_constraint WHERE conname = ? AND contype = ?',
            [$name, $type],
        );
        $this->assertNotNull($constraint, "Expected PostgreSQL constraint [{$name}] of type [{$type}].");
    }

    private function assertIndexExists(string $name): void
    {
        $index = DB::selectOne('SELECT indexname FROM pg_indexes WHERE indexname = ?', [$name]);
        $this->assertNotNull($index, "Expected PostgreSQL index [{$name}].");
    }

    private function assertSqlState(string $expectedState, callable $fn, string $label): void
    {
        try {
            $fn();
            $this->fail("Expected SQLSTATE [{$expectedState}] for [{$label}], but query succeeded.");
        } catch (QueryException $e) {
            $actualState = $e->errorInfo[0] ?? $e->getCode();
            $this->assertSame($expectedState, $actualState, "Unexpected SQLSTATE for [{$label}]: {$e->getMessage()}");
        }
    }

    private function assertDownRefused(string $expectedMessage, callable $fn): void
    {
        try {
            $fn();
            $this->fail("Expected rollback refusal [{$expectedMessage}].");
        } catch (RuntimeException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
        }
    }
}
