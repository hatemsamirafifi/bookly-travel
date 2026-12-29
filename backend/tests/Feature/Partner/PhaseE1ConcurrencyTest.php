<?php

namespace Tests\Feature\Partner;

use App\Domains\Partner\Models\PartnerMemberInvitation;
use App\Domains\Partner\Models\PartnerMembership;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Tests\TestCase;

/**
 * Real-DB PostgreSQL 15 concurrency race verification for Spec 031 Phase E1 (AC-E1-11 / OC-E1-04).
 *
 * Uses committed rows over a direct PDO connection (outside RefreshDatabase) and
 * parallel PHP worker processes launched via proc_open behind a shared start-gate
 * file. Cross-process idempotency cache races use the disposable Redis server
 * (`bookly-test-redis`). Every scenario executes at least 3 repetitions.
 */
class PhaseE1ConcurrencyTest extends TestCase
{
    private const REPETITIONS = 3;

    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('partner_memberships') || ! Schema::hasTable('partner_member_invitations')) {
            $exit = Artisan::call('migrate:fresh', ['--force' => true]);
            if ($exit !== 0) {
                throw new RuntimeException('migrate:fresh failed: ' . Artisan::output());
            }
        }

        $this->pdo = $this->openPdo();
    }

    public function test_concurrent_same_token_public_accept_admits_exactly_one_membership(): void
    {
        for ($rep = 0; $rep < self::REPETITIONS; $rep++) {
            $f = $this->createPartnerFixture('pub-acc');
            $invite = $this->insertPendingInvitation($f['partner_id'], $f['owner_id'], 'race-pub-' . Str::lower(Str::random(8)) . '@example.test', 'catalog');

            try {
                $outcomes = $this->runParallelWorkers([
                    ['action' => 'accept_public', 'token' => $invite['plain_token'], 'name' => 'Winner One'],
                    ['action' => 'accept_public', 'token' => $invite['plain_token'], 'name' => 'Winner Two'],
                ]);

                $statuses = array_map(static fn (array $o): int => (int) ($o['json']['status'] ?? 0), $outcomes);
                sort($statuses);
                $this->assertSame([201, 409], $statuses, "Rep {$rep}: " . json_encode($outcomes));

                $loser = collect($outcomes)->firstWhere('json.status', 409);
                $this->assertSame('TEAM_INVITATION_NOT_PENDING', $loser['json']['error_code'] ?? null);

                $membershipCount = (int) $this->pdoValue('SELECT count(*) FROM partner_memberships WHERE partner_id = ? AND role != ?', [$f['partner_id'], 'owner']);
                $this->assertSame(1, $membershipCount);

                $membershipId = (int) $this->pdoValue('SELECT id FROM partner_memberships WHERE partner_id = ? AND role != ?', [$f['partner_id'], 'owner']);
                $boundTokenCount = (int) $this->pdoValue('SELECT count(*) FROM personal_access_tokens WHERE partner_membership_id = ?', [$membershipId]);
                $this->assertSame(1, $boundTokenCount);

                $auditCount = (int) $this->pdoValue(
                    "SELECT count(*) FROM governance_audit_logs WHERE target_type = 'membership' AND target_id = ? AND action = 'partner.member.invite_accepted'",
                    [$membershipId],
                );
                $this->assertSame(1, $auditCount);

                $inviteStatus = (string) $this->pdoValue('SELECT status FROM partner_member_invitations WHERE id = ?', [$invite['id']]);
                $this->assertSame('accepted', $inviteStatus);
            } finally {
                $this->cleanupPartners([$f['partner_id']], [$f['owner_id']]);
            }
        }
    }

    public function test_concurrent_same_token_authenticated_accept_and_uq_pm_user_races(): void
    {
        for ($rep = 0; $rep < self::REPETITIONS; $rep++) {
            // (1b) Same token, authenticated existing eligible partner user.
            $f1 = $this->createPartnerFixture('auth-acc');
            $candidate1Email = 'race-auth-' . Str::lower(Str::random(8)) . '@example.test';
            $candidate1Id = $this->insertUser($candidate1Email, 'partner');
            $invite1 = $this->insertPendingInvitation($f1['partner_id'], $f1['owner_id'], $candidate1Email, 'booking');

            try {
                $outcomes = $this->runParallelWorkers([
                    ['action' => 'accept_auth', 'user_id' => $candidate1Id, 'token' => $invite1['plain_token']],
                    ['action' => 'accept_auth', 'user_id' => $candidate1Id, 'token' => $invite1['plain_token']],
                ]);

                $statuses = array_map(static fn (array $o): int => (int) ($o['json']['status'] ?? 0), $outcomes);
                sort($statuses);
                $this->assertSame([201, 409], $statuses, "1b Rep {$rep}: " . json_encode($outcomes));

                $membershipCount = (int) $this->pdoValue('SELECT count(*) FROM partner_memberships WHERE user_id = ?', [$candidate1Id]);
                $this->assertSame(1, $membershipCount);

                $membershipId = (int) $this->pdoValue('SELECT id FROM partner_memberships WHERE user_id = ?', [$candidate1Id]);
                $this->assertSame(1, (int) $this->pdoValue('SELECT count(*) FROM personal_access_tokens WHERE partner_membership_id = ?', [$membershipId]));
                $this->assertSame(
                    1,
                    (int) $this->pdoValue(
                        "SELECT count(*) FROM governance_audit_logs WHERE target_type = 'membership' AND target_id = ? AND action = 'partner.member.invite_accepted'",
                        [$membershipId],
                    ),
                );
            } finally {
                $this->cleanupPartners([$f1['partner_id']], [$f1['owner_id'], $candidate1Id]);
            }

            // (1c) Same user_id invited by TWO partners concurrently -> uq_pm_user (SQLSTATE 23505) admits exactly one.
            $pa = $this->createPartnerFixture('uquser-a');
            $pb = $this->createPartnerFixture('uquser-b');
            $sharedEmail = 'race-shared-' . Str::lower(Str::random(8)) . '@example.test';
            $sharedUserId = $this->insertUser($sharedEmail, 'partner');
            $invA = $this->insertPendingInvitation($pa['partner_id'], $pa['owner_id'], $sharedEmail, 'catalog');
            $invB = $this->insertPendingInvitation($pb['partner_id'], $pb['owner_id'], $sharedEmail, 'finance');

            try {
                $outcomes = $this->runParallelWorkers([
                    ['action' => 'accept_auth', 'user_id' => $sharedUserId, 'token' => $invA['plain_token']],
                    ['action' => 'accept_auth', 'user_id' => $sharedUserId, 'token' => $invB['plain_token']],
                ]);

                $statuses = array_map(static fn (array $o): int => (int) ($o['json']['status'] ?? 0), $outcomes);
                sort($statuses);
                $this->assertSame([201, 409], $statuses, "1c Rep {$rep}: " . json_encode($outcomes));

                $loser = collect($outcomes)->firstWhere('json.status', 409);
                $this->assertSame('TEAM_CANDIDATE_INELIGIBLE', $loser['json']['error_code'] ?? null);

                $this->assertSame(1, (int) $this->pdoValue('SELECT count(*) FROM partner_memberships WHERE user_id = ?', [$sharedUserId]));
                $statusesInv = [
                    (string) $this->pdoValue('SELECT status FROM partner_member_invitations WHERE id = ?', [$invA['id']]),
                    (string) $this->pdoValue('SELECT status FROM partner_member_invitations WHERE id = ?', [$invB['id']]),
                ];
                sort($statusesInv);
                $this->assertSame(['accepted', 'pending'], $statusesInv);
            } finally {
                $this->cleanupPartners([$pa['partner_id'], $pb['partner_id']], [$pa['owner_id'], $pb['owner_id'], $sharedUserId]);
            }
        }
    }

    public function test_concurrent_pending_and_active_staff_caps_enforced_without_overflow(): void
    {
        for ($rep = 0; $rep < self::REPETITIONS; $rep++) {
            // (2a) 24 pending invitations seeded -> 3 concurrent createInvitation calls => [201, 409, 409], total = 25.
            $f1 = $this->createPartnerFixture('cap-pend');
            try {
                for ($i = 0; $i < 24; $i++) {
                    $this->insertPendingInvitation($f1['partner_id'], $f1['owner_id'], "seed-p-{$rep}-{$i}-" . Str::lower(Str::random(6)) . '@example.test', 'read_only');
                }

                $outcomes = $this->runParallelWorkers([
                    ['action' => 'create_invite', 'partner_id' => $f1['partner_id'], 'actor_id' => $f1['owner_id'], 'key' => 'cap-k1-' . Str::random(10), 'email' => 'cap-w1-' . Str::lower(Str::random(6)) . '@example.test', 'role' => 'catalog'],
                    ['action' => 'create_invite', 'partner_id' => $f1['partner_id'], 'actor_id' => $f1['owner_id'], 'key' => 'cap-k2-' . Str::random(10), 'email' => 'cap-w2-' . Str::lower(Str::random(6)) . '@example.test', 'role' => 'booking'],
                    ['action' => 'create_invite', 'partner_id' => $f1['partner_id'], 'actor_id' => $f1['owner_id'], 'key' => 'cap-k3-' . Str::random(10), 'email' => 'cap-w3-' . Str::lower(Str::random(6)) . '@example.test', 'role' => 'finance'],
                ]);

                $statuses = array_map(static fn (array $o): int => (int) ($o['json']['status'] ?? 0), $outcomes);
                sort($statuses);
                $this->assertSame([201, 409, 409], $statuses, "2a Rep {$rep}: " . json_encode($outcomes));

                foreach ($outcomes as $o) {
                    if (($o['json']['status'] ?? 0) === 409) {
                        $this->assertSame('TEAM_PENDING_LIMIT', $o['json']['error_code'] ?? null);
                    }
                }

                $pendingCount = (int) $this->pdoValue(
                    "SELECT count(*) FROM partner_member_invitations WHERE partner_id = ? AND status = 'pending'",
                    [$f1['partner_id']],
                );
                $this->assertSame(PartnerMemberInvitation::MAX_PENDING_PER_PARTNER, $pendingCount);
            } finally {
                $this->cleanupPartners([$f1['partner_id']], [$f1['owner_id']]);
            }

            // (2b) 24 active staff seeded + 3 pending invites -> 3 concurrent accepts => [201, 409, 409], total active staff = 25.
            $f2 = $this->createPartnerFixture('cap-act');
            $extraUserIds = [$f2['owner_id']];
            try {
                for ($i = 0; $i < 24; $i++) {
                    $staffUid = $this->insertUser("seed-s-{$rep}-{$i}-" . Str::lower(Str::random(6)) . '@example.test', 'partner');
                    $extraUserIds[] = $staffUid;
                    $this->insertMembership($f2['partner_id'], $staffUid, 'read_only', 'active', $f2['owner_id']);
                }

                $inv1 = $this->insertPendingInvitation($f2['partner_id'], $f2['owner_id'], 'act-w1-' . Str::lower(Str::random(6)) . '@example.test', 'catalog');
                $inv2 = $this->insertPendingInvitation($f2['partner_id'], $f2['owner_id'], 'act-w2-' . Str::lower(Str::random(6)) . '@example.test', 'booking');
                $inv3 = $this->insertPendingInvitation($f2['partner_id'], $f2['owner_id'], 'act-w3-' . Str::lower(Str::random(6)) . '@example.test', 'finance');

                $outcomes = $this->runParallelWorkers([
                    ['action' => 'accept_public', 'token' => $inv1['plain_token'], 'name' => 'Staff Race 1'],
                    ['action' => 'accept_public', 'token' => $inv2['plain_token'], 'name' => 'Staff Race 2'],
                    ['action' => 'accept_public', 'token' => $inv3['plain_token'], 'name' => 'Staff Race 3'],
                ]);

                $statuses = array_map(static fn (array $o): int => (int) ($o['json']['status'] ?? 0), $outcomes);
                sort($statuses);
                $this->assertSame([201, 409, 409], $statuses, "2b Rep {$rep}: " . json_encode($outcomes));

                foreach ($outcomes as $o) {
                    if (($o['json']['status'] ?? 0) === 409) {
                        $this->assertSame('TEAM_MEMBER_LIMIT', $o['json']['error_code'] ?? null);
                    }
                }

                $activeStaff = (int) $this->pdoValue(
                    "SELECT count(*) FROM partner_memberships WHERE partner_id = ? AND role != 'owner' AND status = 'active'",
                    [$f2['partner_id']],
                );
                $this->assertSame(PartnerMembership::MAX_ACTIVE_STAFF, $activeStaff);
            } finally {
                $this->cleanupPartners([$f2['partner_id']], $extraUserIds);
            }
        }
    }

    public function test_concurrent_revocation_vs_in_flight_staff_requests_fails_closed(): void
    {
        $triggers = ['downgrade', 'suspend', 'remove'];

        foreach ($triggers as $trigger) {
            for ($rep = 0; $rep < self::REPETITIONS; $rep++) {
                $f = $this->createPartnerFixture("rev-{$trigger}");
                $staffUserId = $this->insertUser("staff-{$trigger}-{$rep}-" . Str::lower(Str::random(6)) . '@example.test', 'partner');
                $staffMembershipId = $this->insertMembership($f['partner_id'], $staffUserId, 'booking', 'active', $f['owner_id']);

                $ownerToken = $this->mintSanctumToken($f['owner_id'], ['*'], null, 'owner-token');
                $staffToken = $this->mintSanctumToken(
                    $staffUserId,
                    ['partner', 'partner:bookings:list', 'partner:bookings:read'],
                    $staffMembershipId,
                    'partner-staff-token',
                );

                try {
                    $outcomes = $this->runParallelWorkers([
                        ['action' => 'mutate_member', 'mutation' => $trigger, 'partner_id' => $f['partner_id'], 'actor_id' => $f['owner_id'], 'membership_id' => $staffMembershipId],
                        ['action' => 'http_burst', 'bearer' => $staffToken['plain'], 'path' => '/api/partner/bookings', 'count' => 3],
                    ]);

                    $mutOutcome = collect($outcomes)->firstWhere('json.action', 'mutate_member');
                    $httpOutcome = collect($outcomes)->firstWhere('json.action', 'http_burst');

                    $this->assertSame(200, $mutOutcome['json']['status'] ?? null, "{$trigger} Rep {$rep}: " . json_encode($outcomes));
                    $this->assertNotEmpty($httpOutcome['json']['statuses'] ?? []);

                    $allowedInFlight = $trigger === 'remove' ? [200, 401, 403, 404] : [200, 401, 403];
                    foreach ($httpOutcome['json']['statuses'] as $httpStatus) {
                        $this->assertContains(
                            $httpStatus,
                            $allowedInFlight,
                            "Unexpected in-flight status {$httpStatus} for {$trigger}: " . json_encode($httpOutcome['json']),
                        );
                    }

                    // All bound tokens for the downgraded/suspended/removed staff membership must be gone.
                    $remainingStaffTokens = (int) $this->pdoValue(
                        'SELECT count(*) FROM personal_access_tokens WHERE partner_membership_id = ?',
                        [$staffMembershipId],
                    );
                    $this->assertSame(0, $remainingStaffTokens);

                    // Owner token must remain untouched.
                    $remainingOwnerTokens = (int) $this->pdoValue(
                        'SELECT count(*) FROM personal_access_tokens WHERE id = ?',
                        [$ownerToken['id']],
                    );
                    $this->assertSame(1, $remainingOwnerTokens);

                    // Any subsequent request using the revoked staff bearer token returns 401 immediately.
                    app('auth')->forgetGuards();
                    $afterStatus = $this->flushHeaders()
                        ->getJson('/api/partner/bookings', ['Authorization' => 'Bearer ' . $staffToken['plain']])
                        ->getStatusCode();
                    $this->assertSame(401, $afterStatus);
                } finally {
                    $this->cleanupPartners([$f['partner_id']], [$f['owner_id'], $staffUserId]);
                }
            }
        }
    }

    public function test_concurrent_last_owner_removal_and_demotion_blocked_at_service_and_trigger_layers(): void
    {
        for ($rep = 0; $rep < self::REPETITIONS; $rep++) {
            $f = $this->createPartnerFixture('owner-guard');

            try {
                // (4a) Service layer: remove, demote, and suspend concurrently -> all 409 TEAM_MEMBERSHIP_OWNER_INVARIANT.
                $serviceOutcomes = $this->runParallelWorkers([
                    ['action' => 'mutate_member', 'mutation' => 'remove', 'partner_id' => $f['partner_id'], 'actor_id' => $f['owner_id'], 'membership_id' => $f['owner_membership_id']],
                    ['action' => 'mutate_member', 'mutation' => 'downgrade', 'partner_id' => $f['partner_id'], 'actor_id' => $f['owner_id'], 'membership_id' => $f['owner_membership_id']],
                    ['action' => 'mutate_member', 'mutation' => 'suspend', 'partner_id' => $f['partner_id'], 'actor_id' => $f['owner_id'], 'membership_id' => $f['owner_membership_id']],
                ]);

                foreach ($serviceOutcomes as $o) {
                    $this->assertSame(409, $o['json']['status'] ?? null, "4a Rep {$rep}: " . json_encode($serviceOutcomes));
                    $this->assertSame('TEAM_MEMBERSHIP_OWNER_INVARIANT', $o['json']['error_code'] ?? null);
                }

                // (4b) Raw PostgreSQL trigger race: direct DELETE & UPDATE role='catalog' -> both SQLSTATE P0001.
                $triggerOutcomes = $this->runParallelWorkers([
                    ['action' => 'raw_owner_sql', 'op' => 'delete', 'membership_id' => $f['owner_membership_id']],
                    ['action' => 'raw_owner_sql', 'op' => 'demote', 'membership_id' => $f['owner_membership_id']],
                ]);

                foreach ($triggerOutcomes as $o) {
                    $this->assertSame('P0001', $o['json']['sqlstate'] ?? null, "4b Rep {$rep}: " . json_encode($triggerOutcomes));
                }

                $row = $this->pdoRow('SELECT role, status FROM partner_memberships WHERE id = ?', [$f['owner_membership_id']]);
                $this->assertSame('owner', $row['role'] ?? null);
                $this->assertSame('active', $row['status'] ?? null);
            } finally {
                $this->cleanupPartners([$f['partner_id']], [$f['owner_id']]);
            }
        }
    }

    public function test_concurrent_idempotency_key_and_duplicate_email_invite_races(): void
    {
        for ($rep = 0; $rep < self::REPETITIONS; $rep++) {
            // (5a) Same Idempotency-Key + identical payload (shared Redis cache) -> [200, 201], single row + single audit.
            $f1 = $this->createPartnerFixture('idem-same');
            $sharedKey = 'race-idem-same-' . Str::random(12);
            $email1 = 'idem-same-' . Str::lower(Str::random(8)) . '@example.test';
            try {
                $outcomes = $this->runParallelWorkers([
                    ['action' => 'create_invite', 'partner_id' => $f1['partner_id'], 'actor_id' => $f1['owner_id'], 'key' => $sharedKey, 'email' => $email1, 'role' => 'catalog'],
                    ['action' => 'create_invite', 'partner_id' => $f1['partner_id'], 'actor_id' => $f1['owner_id'], 'key' => $sharedKey, 'email' => $email1, 'role' => 'catalog'],
                ]);

                $statuses = array_map(static fn (array $o): int => (int) ($o['json']['status'] ?? 0), $outcomes);
                sort($statuses);
                $this->assertSame([200, 201], $statuses, "5a Rep {$rep}: " . json_encode($outcomes));

                $creator = collect($outcomes)->firstWhere('json.status', 201);
                $replayer = collect($outcomes)->firstWhere('json.status', 200);
                $this->assertNotEmpty($creator['json']['accept_url'] ?? null);
                $this->assertNull($replayer['json']['accept_url'] ?? null);

                $this->assertSame(1, (int) $this->pdoValue('SELECT count(*) FROM partner_member_invitations WHERE partner_id = ?', [$f1['partner_id']]));
                $this->assertSame(
                    1,
                    (int) $this->pdoValue(
                        "SELECT count(*) FROM governance_audit_logs WHERE action = 'partner.member.invited' AND metadata->>'partner_id' = ?",
                        [(string) $f1['partner_id']],
                    ),
                );
            } finally {
                $this->cleanupPartners([$f1['partner_id']], [$f1['owner_id']]);
            }

            // (5b) Same Idempotency-Key + different email payload -> [201, 409 TEAM_IDEMPOTENCY_CONFLICT], single row.
            $f2 = $this->createPartnerFixture('idem-diff');
            $conflictKey = 'race-idem-diff-' . Str::random(12);
            try {
                $outcomes = $this->runParallelWorkers([
                    ['action' => 'create_invite', 'partner_id' => $f2['partner_id'], 'actor_id' => $f2['owner_id'], 'key' => $conflictKey, 'email' => 'idem-a-' . Str::lower(Str::random(8)) . '@example.test', 'role' => 'catalog'],
                    ['action' => 'create_invite', 'partner_id' => $f2['partner_id'], 'actor_id' => $f2['owner_id'], 'key' => $conflictKey, 'email' => 'idem-b-' . Str::lower(Str::random(8)) . '@example.test', 'role' => 'catalog'],
                ]);

                $statuses = array_map(static fn (array $o): int => (int) ($o['json']['status'] ?? 0), $outcomes);
                sort($statuses);
                $this->assertSame([201, 409], $statuses, "5b Rep {$rep}: " . json_encode($outcomes));

                $loser = collect($outcomes)->firstWhere('json.status', 409);
                $this->assertSame('TEAM_IDEMPOTENCY_CONFLICT', $loser['json']['error_code'] ?? null);
                $this->assertSame(1, (int) $this->pdoValue('SELECT count(*) FROM partner_member_invitations WHERE partner_id = ?', [$f2['partner_id']]));
            } finally {
                $this->cleanupPartners([$f2['partner_id']], [$f2['owner_id']]);
            }

            // (5c) Duplicate lower(email) with distinct Idempotency-Keys -> [201, 409 TEAM_INVITATION_DUPLICATE], single pending row.
            $f3 = $this->createPartnerFixture('dup-email');
            $emailBase = 'DupEmail-' . Str::random(8) . '@Example.test';
            try {
                $outcomes = $this->runParallelWorkers([
                    ['action' => 'create_invite', 'partner_id' => $f3['partner_id'], 'actor_id' => $f3['owner_id'], 'key' => 'dup-k1-' . Str::random(10), 'email' => $emailBase, 'role' => 'catalog'],
                    ['action' => 'create_invite', 'partner_id' => $f3['partner_id'], 'actor_id' => $f3['owner_id'], 'key' => 'dup-k2-' . Str::random(10), 'email' => strtolower($emailBase), 'role' => 'booking'],
                ]);

                $statuses = array_map(static fn (array $o): int => (int) ($o['json']['status'] ?? 0), $outcomes);
                sort($statuses);
                $this->assertSame([201, 409], $statuses, "5c Rep {$rep}: " . json_encode($outcomes));

                $loser = collect($outcomes)->firstWhere('json.status', 409);
                $this->assertSame('TEAM_INVITATION_DUPLICATE', $loser['json']['error_code'] ?? null);
                $this->assertSame(1, (int) $this->pdoValue("SELECT count(*) FROM partner_member_invitations WHERE partner_id = ? AND status = 'pending'", [$f3['partner_id']]));
            } finally {
                $this->cleanupPartners([$f3['partner_id']], [$f3['owner_id']]);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @return list<array{code: int, stdout: string, stderr: string, json: array<string, mixed>}>
     */
    private function runParallelWorkers(array $specs): array
    {
        $suffix = Str::lower(Str::random(10));
        $dir = sys_get_temp_dir() . '/e1-race-' . $suffix;
        mkdir($dir, 0700);
        $gate = $dir . '/go';
        $workerFile = base_path('bootstrap/cache/e1-race-worker-' . $suffix . '.php');

        file_put_contents($workerFile, $this->workerScript());

        $env = array_merge($_ENV, [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) config('database.connections.pgsql.host'),
            'DB_PORT' => (string) config('database.connections.pgsql.port'),
            'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
            'DB_USERNAME' => (string) config('database.connections.pgsql.username'),
            'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
            'CACHE_STORE' => 'redis',
            'REDIS_CLIENT' => 'phpredis',
            'REDIS_HOST' => (string) (getenv('REDIS_HOST') ?: 'bookly-test-redis'),
            'REDIS_PORT' => (string) (getenv('REDIS_PORT') ?: '6379'),
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SCOUT_DRIVER' => 'collection',
            'SESSION_DRIVER' => 'array',
        ]);

        $procs = [];
        $pipesList = [];
        $readyFiles = [];

        try {
            foreach ($specs as $idx => $spec) {
                $readyFile = $dir . "/ready-{$idx}";
                $readyFiles[] = $readyFile;
                $payload = base64_encode(json_encode($spec, JSON_THROW_ON_ERROR));
                $pipes = [];
                $procs[$idx] = proc_open(
                    [PHP_BINARY, $workerFile, $readyFile, $gate, $payload],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    base_path(),
                    $env,
                );
                $pipesList[$idx] = $pipes;
            }

            // Wait for every worker to finish bootstrapping before releasing the gate.
            $deadline = microtime(true) + 15.0;
            while (microtime(true) < $deadline) {
                $allReady = true;
                foreach ($readyFiles as $rf) {
                    if (! file_exists($rf)) {
                        $allReady = false;
                        break;
                    }
                }
                if ($allReady) {
                    break;
                }
                usleep(5000);
            }

            file_put_contents($gate, 'go');

            $outcomes = [];
            foreach ($procs as $idx => $proc) {
                $stdout = trim((string) stream_get_contents($pipesList[$idx][1]));
                $stderr = trim((string) stream_get_contents($pipesList[$idx][2]));
                fclose($pipesList[$idx][1]);
                fclose($pipesList[$idx][2]);
                $code = proc_close($proc);

                $decoded = json_decode($stdout, true);
                if (! is_array($decoded)) {
                    throw new RuntimeException("Worker {$idx} failed (exit {$code}): stdout=[{$stdout}] stderr=[{$stderr}]");
                }

                $outcomes[] = [
                    'code' => $code,
                    'stdout' => $stdout,
                    'stderr' => $stderr,
                    'json' => $decoded,
                ];
            }

            return $outcomes;
        } finally {
            @unlink($workerFile);
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function workerScript(): string
    {
        return <<<'PHP'
<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$readyFile = $argv[1];
$gateFile = $argv[2];
$spec = json_decode((string) base64_decode($argv[3], true), true, 512, JSON_THROW_ON_ERROR);
$action = (string) ($spec['action'] ?? '');

// Warm DB connection & signal readiness before spinning at the barrier.
Illuminate\Support\Facades\DB::connection()->getPdo();
file_put_contents($readyFile, '1');

$deadline = microtime(true) + 15.0;
while (! file_exists($gateFile) && microtime(true) < $deadline) {
    usleep(1000);
}

try {
    $service = app(App\Domains\Partner\Services\PartnerTeamService::class);

    if ($action === 'accept_public') {
        $result = $service->acceptPublicInvitation((string) $spec['token'], (string) $spec['name'], 'StrongPass123!', 'en');
        echo json_encode(['action' => $action, 'status' => 201, 'membership_id' => (int) $result['membership']->id]);
        exit(0);
    }

    if ($action === 'accept_auth') {
        $user = App\Models\User::query()->findOrFail((int) $spec['user_id']);
        $result = $service->acceptAuthenticatedInvitation($user, (string) $spec['token']);
        echo json_encode(['action' => $action, 'status' => 201, 'membership_id' => (int) $result['membership']->id]);
        exit(0);
    }

    if ($action === 'create_invite') {
        $partner = App\Domains\Partner\Models\Partner::query()->findOrFail((int) $spec['partner_id']);
        $actor = App\Models\User::query()->findOrFail((int) $spec['actor_id']);
        $result = $service->createInvitation(
            $partner,
            $actor,
            (string) $spec['key'],
            (string) $spec['email'],
            (string) $spec['role'],
        );
        echo json_encode([
            'action' => $action,
            'status' => $result['created'] ? 201 : 200,
            'invitation_id' => (int) $result['invitation']->id,
            'accept_url' => $result['accept_url'],
        ]);
        exit(0);
    }

    if ($action === 'mutate_member') {
        $partner = App\Domains\Partner\Models\Partner::query()->findOrFail((int) $spec['partner_id']);
        $actor = App\Models\User::query()->findOrFail((int) $spec['actor_id']);
        $membershipId = (int) $spec['membership_id'];
        $mutation = (string) $spec['mutation'];

        if ($mutation === 'downgrade') {
            $service->updateMemberRole($partner, $actor, $membershipId, 'read_only');
        } elseif ($mutation === 'suspend') {
            $service->suspendMember($partner, $actor, $membershipId, 'Concurrent hold');
        } elseif ($mutation === 'remove') {
            $service->removeMember($partner, $actor, $membershipId);
        }
        echo json_encode(['action' => $action, 'mutation' => $mutation, 'status' => 200]);
        exit(0);
    }

    if ($action === 'http_burst') {
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $statuses = [];
        $errors = [];
        $count = (int) ($spec['count'] ?? 3);
        for ($i = 0; $i < $count; $i++) {
            app('auth')->forgetGuards();
            $req = Illuminate\Http\Request::create((string) $spec['path'], 'GET', server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer ' . (string) $spec['bearer'],
            ]);
            $res = $kernel->handle($req);
            $statuses[] = $res->getStatusCode();
            if ($res->getStatusCode() >= 500) {
                $errors[] = substr((string) $res->getContent(), 0, 500);
            }
            $kernel->terminate($req, $res);
            usleep(2000);
        }
        echo json_encode(['action' => $action, 'statuses' => $statuses, 'errors' => $errors]);
        exit(0);
    }

    if ($action === 'raw_owner_sql') {
        $pdo = Illuminate\Support\Facades\DB::connection()->getPdo();
        $id = (int) $spec['membership_id'];
        try {
            if ($spec['op'] === 'delete') {
                $stmt = $pdo->prepare('DELETE FROM partner_memberships WHERE id = ?');
                $stmt->execute([$id]);
            } else {
                $stmt = $pdo->prepare("UPDATE partner_memberships SET role = 'catalog' WHERE id = ?");
                $stmt->execute([$id]);
            }
            echo json_encode(['action' => $action, 'op' => $spec['op'], 'sqlstate' => null]);
        } catch (PDOException $e) {
            echo json_encode(['action' => $action, 'op' => $spec['op'], 'sqlstate' => $e->getCode()]);
        }
        exit(0);
    }

    echo json_encode(['error' => 'unknown_action']);
    exit(2);
} catch (App\Domains\Partner\Exceptions\TeamApiException $e) {
    echo json_encode([
        'action' => $action,
        'status' => $e->getStatusCode(),
        'error_code' => $e->errorCode,
        'message' => $e->getMessage(),
    ]);
    exit(0);
} catch (Throwable $e) {
    echo json_encode([
        'action' => $action,
        'status' => 500,
        'exception' => $e::class,
        'message' => $e->getMessage(),
    ]);
    exit(1);
}
PHP;
    }

    private function openPdo(): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            config('database.connections.pgsql.host'),
            config('database.connections.pgsql.port'),
            config('database.connections.pgsql.database'),
        );

        return new PDO(
            $dsn,
            (string) config('database.connections.pgsql.username'),
            (string) config('database.connections.pgsql.password'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * @return array{owner_id: int, partner_id: int, owner_membership_id: int}
     */
    private function createPartnerFixture(string $prefix): array
    {
        $suffix = Str::lower(Str::random(8));
        $ownerId = $this->insertUser("{$prefix}-owner-{$suffix}@example.test", 'partner');

        $stmt = $this->pdo->prepare(
            "INSERT INTO partners (user_id, role, onboarding_status, is_active, created_at, updated_at) VALUES (?, 'partner', 'approved', true, now(), now()) RETURNING id",
        );
        $stmt->execute([$ownerId]);
        $partnerId = (int) $stmt->fetchColumn();

        $ownerMembershipId = $this->insertMembership($partnerId, $ownerId, 'owner', 'active', null);

        return [
            'owner_id' => $ownerId,
            'partner_id' => $partnerId,
            'owner_membership_id' => $ownerMembershipId,
        ];
    }

    private function insertUser(string $email, string $role): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO users (name, email, password, role, status, locale, created_at, updated_at) VALUES (?, ?, ?, ?, 'active', 'en', now(), now()) RETURNING id",
        );
        $stmt->execute(['Race User', strtolower($email), Hash::make('StrongPass123!'), $role]);

        return (int) $stmt->fetchColumn();
    }

    private function insertMembership(int $partnerId, int $userId, string $role, string $status, ?int $inviterId): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO partner_memberships (partner_id, user_id, role, status, invited_by_user_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now()) RETURNING id',
        );
        $stmt->execute([$partnerId, $userId, $role, $status, $inviterId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array{id: int, plain_token: string, email: string}
     */
    private function insertPendingInvitation(int $partnerId, int $inviterId, string $email, string $role): array
    {
        $plain = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $hash = hash('sha256', $plain);
        $normEmail = strtolower($email);

        $stmt = $this->pdo->prepare(
            "INSERT INTO partner_member_invitations (partner_id, inviter_user_id, email, proposed_role, token_hash, status, expires_at, resend_count, last_sent_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'pending', now() + interval '7 days', 0, now(), now(), now()) RETURNING id",
        );
        $stmt->execute([$partnerId, $inviterId, $normEmail, $role, $hash]);

        return [
            'id' => (int) $stmt->fetchColumn(),
            'plain_token' => $plain,
            'email' => $normEmail,
        ];
    }

    /**
     * @param  list<string>  $abilities
     * @return array{id: int, plain: string}
     */
    private function mintSanctumToken(int $userId, array $abilities, ?int $membershipId, string $name): array
    {
        $plainSecret = Str::random(40);
        $stmt = $this->pdo->prepare(
            'INSERT INTO personal_access_tokens (tokenable_type, tokenable_id, name, token, abilities, partner_membership_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, now(), now()) RETURNING id',
        );
        $stmt->execute([
            (new User)->getMorphClass(),
            $userId,
            $name,
            hash('sha256', $plainSecret),
            json_encode($abilities, JSON_THROW_ON_ERROR),
            $membershipId,
        ]);
        $id = (int) $stmt->fetchColumn();

        return [
            'id' => $id,
            'plain' => "{$id}|{$plainSecret}",
        ];
    }

    /**
     * @param  list<int>  $partnerIds
     * @param  list<int>  $userIds
     */
    private function cleanupPartners(array $partnerIds, array $userIds): void
    {
        $allUserIds = $userIds;
        if ($partnerIds !== []) {
            $ph = implode(',', array_fill(0, count($partnerIds), '?'));
            $stmt = $this->pdo->prepare("SELECT user_id FROM partner_memberships WHERE partner_id IN ({$ph})");
            $stmt->execute($partnerIds);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
                $allUserIds[] = (int) $uid;
            }
            $allUserIds = array_values(array_unique($allUserIds));

            $stmt = $this->pdo->prepare("SELECT id FROM partner_memberships WHERE partner_id IN ({$ph})");
            $stmt->execute($partnerIds);
            $membershipIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            if ($membershipIds !== []) {
                $mph = implode(',', array_fill(0, count($membershipIds), '?'));
                $this->pdo->prepare("DELETE FROM personal_access_tokens WHERE partner_membership_id IN ({$mph})")->execute($membershipIds);
                $this->pdo->prepare("DELETE FROM governance_audit_logs WHERE target_type = 'membership' AND target_id IN ({$mph})")->execute($membershipIds);
            }

            $stmt = $this->pdo->prepare("SELECT id FROM partner_member_invitations WHERE partner_id IN ({$ph})");
            $stmt->execute($partnerIds);
            $invIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            if ($invIds !== []) {
                $iph = implode(',', array_fill(0, count($invIds), '?'));
                $this->pdo->prepare("DELETE FROM governance_audit_logs WHERE target_type = 'member_invitation' AND target_id IN ({$iph})")->execute($invIds);
            }

            $this->pdo->prepare("DELETE FROM partner_member_invitations WHERE partner_id IN ({$ph})")->execute($partnerIds);

            // Disable owner-guard trigger strictly for this cleanup session transaction.
            $this->pdo->beginTransaction();
            $this->pdo->exec('ALTER TABLE partner_memberships DISABLE TRIGGER trg_partner_memberships_owner_guard');
            try {
                $this->pdo->prepare("DELETE FROM partner_memberships WHERE partner_id IN ({$ph})")->execute($partnerIds);
            } finally {
                $this->pdo->exec('ALTER TABLE partner_memberships ENABLE TRIGGER trg_partner_memberships_owner_guard');
            }
            $this->pdo->commit();

            $this->pdo->prepare("DELETE FROM partners WHERE id IN ({$ph})")->execute($partnerIds);
        }

        if ($allUserIds !== []) {
            $uph = implode(',', array_fill(0, count($allUserIds), '?'));
            $this->pdo->prepare("DELETE FROM personal_access_tokens WHERE tokenable_id IN ({$uph})")->execute($allUserIds);
            $this->pdo->prepare("DELETE FROM users WHERE id IN ({$uph})")->execute($allUserIds);
        }
    }

    /**
     * @param  list<mixed>  $params
     */
    private function pdoValue(string $sql, array $params = []): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }

    /**
     * @param  list<mixed>  $params
     * @return array<string, mixed>
     */
    private function pdoRow(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }
}
