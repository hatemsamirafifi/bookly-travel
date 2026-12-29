<?php

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerMemberInvitation;
use App\Domains\Partner\Models\PartnerMembership;
use App\Domains\Partner\Models\PartnerProfile;
use App\Domains\Partner\Support\PartnerTeamAccess;
use App\Domains\Partner\Support\PartnerTeamAuditActions;
use App\Mail\PartnerTeamInvitationMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

function e1TeamApiPartnerSetup(string $companyName = 'Bookly E1 Tours', array $partnerOverrides = []): array
{
    $owner = User::factory()->partner()->create(['status' => 'active', 'locale' => 'en']);
    $partner = Partner::create(array_merge([
        'user_id' => $owner->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ], $partnerOverrides));
    PartnerProfile::create([
        'partner_id' => $partner->id,
        'company_name' => $companyName,
        'contact_email' => $owner->email,
    ]);
    $ownerMembership = PartnerMembership::create([
        'partner_id' => $partner->id,
        'user_id' => $owner->id,
        'role' => PartnerMembership::ROLE_OWNER,
        'status' => PartnerMembership::STATUS_ACTIVE,
    ]);
    $ownerToken = $owner->createToken('partner-auth-token', ['*']);

    return [$owner, $partner, $ownerMembership, $ownerToken->plainTextToken];
}

function e1TeamApiStaff(Partner $partner, string $role = PartnerMembership::ROLE_CATALOG): array
{
    $user = User::factory()->partner()->create(['status' => 'active']);
    $membership = PartnerMembership::create([
        'partner_id' => $partner->id,
        'user_id' => $user->id,
        'role' => $role,
        'status' => PartnerMembership::STATUS_ACTIVE,
    ]);
    $token = PartnerTeamAccess::mintStaffToken($user, $membership, 'e1-team-api-' . $role);

    return [$user, $membership, $token->plainTextToken];
}

function e1TeamApiExtractToken(string $acceptUrl): string
{
    return (string) Str::afterLast($acceptUrl, '/');
}

function e1TeamApiAssertNoStore($response): void
{
    $cacheControl = (string) $response->headers->get('Cache-Control');
    expect($cacheControl)->toContain('private')
        ->and($cacheControl)->toContain('no-store');
}

function e1TeamApiBearer(string $plainToken)
{
    app('auth')->forgetGuards();

    return test()->withHeader('Authorization', 'Bearer ' . $plainToken);
}

it('enforces owner-only auth, 404 concealment, and private no-store headers across team routes', function (): void {
    [, $partnerA, , $ownerTokenA] = e1TeamApiPartnerSetup('Alpha Tours');
    [, $partnerB, $ownerMembershipB] = e1TeamApiPartnerSetup('Beta Tours');
    [$staffUser, $staffMembership, $staffToken] = e1TeamApiStaff($partnerA, PartnerMembership::ROLE_CATALOG);
    [, $otherStaffMembership] = e1TeamApiStaff($partnerA, PartnerMembership::ROLE_BOOKING);
    $restrictedOwnerToken = $partnerA->user->createToken('restricted-owner', ['partner', 'partner:finance:read'])->plainTextToken;
    $travelerToken = User::factory()->traveler()->create(['status' => 'active'])->createToken('trav', ['*'])->plainTextToken;
    $adminToken = User::factory()->admin()->create(['status' => 'active'])->createToken('adm', ['*'])->plainTextToken;

    // 401 unauthenticated.
    app('auth')->forgetGuards();
    $unauth = $this->getJson('/api/partner/team/members');
    $unauth->assertUnauthorized();
    e1TeamApiAssertNoStore($unauth);

    // 404 concealment for traveler and admin.
    foreach ([$travelerToken, $adminToken] as $nonPartnerToken) {
        $resp = e1TeamApiBearer($nonPartnerToken)->getJson('/api/partner/team/members');
        $resp->assertNotFound();
        e1TeamApiAssertNoStore($resp);
    }

    // 403 TEAM_OWNER_ONLY for delegated staff and restricted owner tokens.
    foreach ([$staffToken, $restrictedOwnerToken] as $deniedToken) {
        $membersResp = e1TeamApiBearer($deniedToken)->getJson('/api/partner/team/members');
        $membersResp->assertForbidden()->assertJsonPath('error_code', 'TEAM_OWNER_ONLY');
        e1TeamApiAssertNoStore($membersResp);

        $inviteResp = e1TeamApiBearer($deniedToken)
            ->withHeader('Idempotency-Key', 'idem-' . Str::random(8))
            ->postJson('/api/partner/team/invitations', [
                'email' => 'blocked@example.test',
                'role' => 'booking',
            ]);
        $inviteResp->assertForbidden()->assertJsonPath('error_code', 'TEAM_OWNER_ONLY');
        e1TeamApiAssertNoStore($inviteResp);

        $auditResp = e1TeamApiBearer($deniedToken)->getJson('/api/partner/team/audit');
        $auditResp->assertForbidden()->assertJsonPath('error_code', 'TEAM_OWNER_ONLY');
        e1TeamApiAssertNoStore($auditResp);
    }

    // Staff targeting another member's DELETE receives 403 TEAM_OWNER_ONLY.
    $deleteOther = e1TeamApiBearer($staffToken)->deleteJson('/api/partner/team/members/' . $otherStaffMembership->id);
    $deleteOther->assertForbidden()->assertJsonPath('error_code', 'TEAM_OWNER_ONLY');
    e1TeamApiAssertNoStore($deleteOther);

    // Cross-tenant member/invitation IDs yield 404 identical to nonexistent IDs.
    $foreignMember = e1TeamApiBearer($ownerTokenA)->patchJson(
        '/api/partner/team/members/' . $ownerMembershipB->id . '/role',
        ['role' => 'finance'],
    );
    $foreignMember->assertNotFound()->assertJsonPath('error_code', 'TEAM_MEMBER_NOT_FOUND');
    e1TeamApiAssertNoStore($foreignMember);

    $foreignInvitation = PartnerMemberInvitation::create([
        'partner_id' => $partnerB->id,
        'inviter_user_id' => $partnerB->user_id,
        'email' => 'beta-invite@example.test',
        'proposed_role' => 'catalog',
        'token_hash' => hash('sha256', Str::random(32)),
        'status' => PartnerMemberInvitation::STATUS_PENDING,
        'expires_at' => now()->addDays(7),
    ]);
    $cancelForeign = e1TeamApiBearer($ownerTokenA)->deleteJson('/api/partner/team/invitations/' . $foreignInvitation->id);
    $cancelForeign->assertNotFound()->assertJsonPath('error_code', 'TEAM_INVITATION_NOT_FOUND');
    e1TeamApiAssertNoStore($cancelForeign);

    // Verify staff member still exists after denied cross-target delete.
    expect(PartnerMembership::query()->whereKey($staffMembership->id)->exists())->toBeTrue()
        ->and(User::query()->whereKey($staffUser->id)->exists())->toBeTrue();
});

it('creates invitations with idempotency, localized EN/ES/IT mail, 7-day expiry, and zero secret leakage', function (): void {
    Mail::fake();
    [$owner, $partner, , $ownerToken] = e1TeamApiPartnerSetup('Roma Adventures');

    // Missing/malformed Idempotency-Key -> 422 with no-store.
    $missingKey = e1TeamApiBearer($ownerToken)->postJson('/api/partner/team/invitations', [
        'email' => 'first@example.test',
        'role' => 'catalog',
    ]);
    $missingKey->assertUnprocessable();
    e1TeamApiAssertNoStore($missingKey);

    // Create EN, ES, IT invitations.
    $locales = [
        ['email' => 'en.staff@example.test', 'role' => 'catalog', 'locale' => 'en'],
        ['email' => 'es.staff@example.test', 'role' => 'booking', 'locale' => 'es'],
        ['email' => 'it.staff@example.test', 'role' => 'finance', 'locale' => 'it'],
    ];

    $createdResponses = [];
    foreach ($locales as $item) {
        $key = 'idem-' . $item['locale'] . '-' . Str::random(8);
        $resp = e1TeamApiBearer($ownerToken)
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/partner/team/invitations', [
                'email' => strtoupper($item['email']),
                'role' => $item['role'],
                'locale' => $item['locale'],
            ]);

        $resp->assertCreated()
            ->assertJsonPath('data.email', $item['email'])
            ->assertJsonPath('data.proposed_role', $item['role'])
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('meta.delivery', 'email (queued)');
        e1TeamApiAssertNoStore($resp);

        $acceptUrl = (string) $resp->json('meta.accept_url');
        expect($acceptUrl)->toContain('/' . $item['locale'] . '/team-invite/');
        $plainToken = e1TeamApiExtractToken($acceptUrl);
        expect(strlen($plainToken))->toBeGreaterThanOrEqual(43);

        // Verify 7-day default expiry and hash-only storage.
        $row = PartnerMemberInvitation::query()->where('id', $resp->json('data.id'))->firstOrFail();
        expect($row->token_hash)->toBe(hash('sha256', $plainToken))
            ->and($row->token_hash)->not->toBe($plainToken)
            ->and($row->expires_at->isAfter(now()->addDays(6)->addHours(23)))->toBeTrue()
            ->and($row->expires_at->isBefore(now()->addDays(7)->addMinutes(5)))->toBeTrue();

        $createdResponses[$item['locale']] = [
            'key' => $key,
            'payload' => ['email' => $item['email'], 'role' => $item['role'], 'locale' => $item['locale']],
            'id' => (int) $row->id,
            'plain_token' => $plainToken,
            'token_hash' => $row->token_hash,
            'accept_url' => $acceptUrl,
        ];
    }

    // Verify localized queued emails for all 3 locales.
    Mail::assertQueued(PartnerTeamInvitationMail::class, 3);
    foreach ($locales as $item) {
        $info = $createdResponses[$item['locale']];
        Mail::assertQueued(
            PartnerTeamInvitationMail::class,
            fn (PartnerTeamInvitationMail $mail): bool => $mail->hasTo($item['email'])
                && $mail->mailLocale === $item['locale']
                && $mail->acceptUrl === $info['accept_url']
                && $mail->proposedRole === $item['role'],
        );
    }

    // Exact Idempotency-Key replay returns 200 without accept_url and queues no second email.
    $en = $createdResponses['en'];
    $replay = e1TeamApiBearer($ownerToken)
        ->withHeader('Idempotency-Key', $en['key'])
        ->postJson('/api/partner/team/invitations', $en['payload']);
    $replay->assertOk()
        ->assertJsonPath('data.id', $en['id'])
        ->assertJsonMissingPath('meta.accept_url');
    e1TeamApiAssertNoStore($replay);
    Mail::assertQueued(PartnerTeamInvitationMail::class, 3);

    // Same Idempotency-Key with mismatched payload -> 409 TEAM_IDEMPOTENCY_CONFLICT.
    $mismatch = e1TeamApiBearer($ownerToken)
        ->withHeader('Idempotency-Key', $en['key'])
        ->postJson('/api/partner/team/invitations', [
            'email' => 'en.staff@example.test',
            'role' => 'marketing',
        ]);
    $mismatch->assertStatus(409)->assertJsonPath('error_code', 'TEAM_IDEMPOTENCY_CONFLICT');
    e1TeamApiAssertNoStore($mismatch);

    // Duplicate pending email with new key -> 409 TEAM_INVITATION_DUPLICATE.
    $duplicate = e1TeamApiBearer($ownerToken)
        ->withHeader('Idempotency-Key', 'dup-' . Str::random(8))
        ->postJson('/api/partner/team/invitations', [
            'email' => 'EN.STAFF@EXAMPLE.TEST',
            'role' => 'catalog',
        ]);
    $duplicate->assertStatus(409)->assertJsonPath('error_code', 'TEAM_INVITATION_DUPLICATE');
    e1TeamApiAssertNoStore($duplicate);

    // List response and governance audit logs must never leak raw token, hash, or accept_url.
    $list = e1TeamApiBearer($ownerToken)->getJson('/api/partner/team/invitations');
    $list->assertOk();
    e1TeamApiAssertNoStore($list);
    $listJson = $list->getContent();
    $auditJson = json_encode(
        GovernanceAuditLog::query()->where('action', PartnerTeamAuditActions::INVITED)->get()->toArray(),
        JSON_THROW_ON_ERROR,
    );

    foreach ($createdResponses as $info) {
        expect($listJson)->not->toContain($info['plain_token'])
            ->and($listJson)->not->toContain($info['token_hash'])
            ->and($listJson)->not->toContain($info['accept_url'])
            ->and($auditJson)->not->toContain($info['plain_token'])
            ->and($auditJson)->not->toContain($info['token_hash'])
            ->and($auditJson)->not->toContain($info['accept_url'])
            ->and($auditJson)->not->toContain($info['payload']['email']);
    }
});

it('enforces 25 pending invitations cap, 25 active staff cap, and partner.team.invite rate limit', function (): void {
    Mail::fake();
    [$owner, $partner, , $ownerToken] = e1TeamApiPartnerSetup('Cap Tours');

    // Seed 25 pending invitations directly.
    for ($i = 0; $i < PartnerMemberInvitation::MAX_PENDING_PER_PARTNER; $i++) {
        PartnerMemberInvitation::create([
            'partner_id' => $partner->id,
            'inviter_user_id' => $owner->id,
            'email' => "pending-{$i}@example.test",
            'proposed_role' => 'read_only',
            'token_hash' => hash('sha256', "pending-cap-{$i}-" . Str::random(12)),
            'status' => PartnerMemberInvitation::STATUS_PENDING,
            'expires_at' => now()->addDays(7),
        ]);
    }

    $overPending = e1TeamApiBearer($ownerToken)
        ->withHeader('Idempotency-Key', 'pending-cap-key')
        ->postJson('/api/partner/team/invitations', [
            'email' => 'pending-26@example.test',
            'role' => 'catalog',
        ]);
    $overPending->assertStatus(409)->assertJsonPath('error_code', 'TEAM_PENDING_LIMIT');
    e1TeamApiAssertNoStore($overPending);

    // Clear pending invitations and seed 25 active staff memberships.
    DB::table('partner_member_invitations')->where('partner_id', $partner->id)->delete();
    for ($i = 0; $i < PartnerMembership::MAX_ACTIVE_STAFF; $i++) {
        $u = User::factory()->partner()->create(['status' => 'active']);
        PartnerMembership::create([
            'partner_id' => $partner->id,
            'user_id' => $u->id,
            'role' => PartnerMembership::ROLE_READ_ONLY,
            'status' => PartnerMembership::STATUS_ACTIVE,
        ]);
    }

    $overStaff = e1TeamApiBearer($ownerToken)
        ->withHeader('Idempotency-Key', 'staff-cap-key')
        ->postJson('/api/partner/team/invitations', [
            'email' => 'staff-26@example.test',
            'role' => 'catalog',
        ]);
    $overStaff->assertStatus(409)->assertJsonPath('error_code', 'TEAM_MEMBER_LIMIT');
    e1TeamApiAssertNoStore($overStaff);

    // Rate limit test on a fresh partner owner: 10/min allowed, 11th returns 429.
    [, , , $rateOwnerToken] = e1TeamApiPartnerSetup('Rate Tours');
    for ($i = 1; $i <= 10; $i++) {
        $ok = e1TeamApiBearer($rateOwnerToken)
            ->withHeader('Idempotency-Key', 'rl-key-' . $i)
            ->postJson('/api/partner/team/invitations', [
                'email' => "rl-{$i}@example.test",
                'role' => 'catalog',
            ]);
        $ok->assertCreated();
    }

    $limited = e1TeamApiBearer($rateOwnerToken)
        ->withHeader('Idempotency-Key', 'rl-key-11')
        ->postJson('/api/partner/team/invitations', [
            'email' => 'rl-11@example.test',
            'role' => 'catalog',
        ]);
    $limited->assertStatus(429);
    e1TeamApiAssertNoStore($limited);
});

it('resends with token rotation and cancels pending invitations cleanly', function (): void {
    Mail::fake();
    [, , , $ownerToken] = e1TeamApiPartnerSetup('Resend Tours');

    $create = e1TeamApiBearer($ownerToken)
        ->withHeader('Idempotency-Key', 'resend-create-1')
        ->postJson('/api/partner/team/invitations', [
            'email' => 'rotate@example.test',
            'role' => 'marketing',
            'locale' => 'es',
        ])->assertCreated();

    $invitationId = (int) $create->json('data.id');
    $oldToken = e1TeamApiExtractToken((string) $create->json('meta.accept_url'));

    // Resend rotates token hash, increments resend_count, queues new email, audits reinvited.
    $resend = e1TeamApiBearer($ownerToken)
        ->postJson('/api/partner/team/invitations/' . $invitationId . '/resend', ['locale' => 'it']);
    $resend->assertOk()
        ->assertJsonPath('data.resend_count', 1)
        ->assertJsonMissingPath('meta.accept_url');
    e1TeamApiAssertNoStore($resend);

    // Old token link is now invalid (bare 404).
    $oldPreview = $this->getJson('/api/public/team-invitations/' . $oldToken);
    $oldPreview->assertNotFound()->assertJsonMissingPath('error_code');
    e1TeamApiAssertNoStore($oldPreview);

    // Second queued mail carries the new valid token.
    $queued = Mail::queued(PartnerTeamInvitationMail::class);
    expect($queued)->toHaveCount(2);
    $newAcceptUrl = $queued->last()->acceptUrl;
    $newToken = e1TeamApiExtractToken($newAcceptUrl);
    expect($newToken)->not->toBe($oldToken);

    $newPreview = $this->getJson('/api/public/team-invitations/' . $newToken);
    $newPreview->assertOk()
        ->assertJsonPath('data.valid', true)
        ->assertJsonPath('data.company_name', 'Resend Tours')
        ->assertJsonPath('data.proposed_role', 'marketing')
        ->assertJsonPath('data.existing_account', false);
    e1TeamApiAssertNoStore($newPreview);

    expect(GovernanceAuditLog::query()
        ->where('action', PartnerTeamAuditActions::REINVITED)
        ->where('target_id', $invitationId)
        ->count())->toBe(1);

    // Cancel pending invitation.
    $cancel = e1TeamApiBearer($ownerToken)->deleteJson('/api/partner/team/invitations/' . $invitationId);
    $cancel->assertOk()->assertJsonPath('data.cancelled', true);
    e1TeamApiAssertNoStore($cancel);

    // Repeat cancel and resend of cancelled invitation -> 409.
    e1TeamApiBearer($ownerToken)->deleteJson('/api/partner/team/invitations/' . $invitationId)
        ->assertStatus(409)->assertJsonPath('error_code', 'TEAM_INVITATION_NOT_PENDING');
    e1TeamApiBearer($ownerToken)->postJson('/api/partner/team/invitations/' . $invitationId . '/resend')
        ->assertStatus(409)->assertJsonPath('error_code', 'TEAM_INVITATION_NOT_PENDING');

    // Public preview of cancelled invitation -> bare 404.
    $cancelledPreview = $this->getJson('/api/public/team-invitations/' . $newToken);
    $cancelledPreview->assertNotFound()->assertJsonMissingPath('error_code');
    e1TeamApiAssertNoStore($cancelledPreview);

    expect(GovernanceAuditLog::query()
        ->where('action', PartnerTeamAuditActions::INVITE_CANCELLED)
        ->where('target_id', $invitationId)
        ->count())->toBe(1);
});

it('handles public new-account accept and OC-E1-01 authenticated accept with strict role-conflict guard', function (): void {
    Mail::fake();
    [$owner, $partner, , $ownerToken] = e1TeamApiPartnerSetup('Accept Tours');

    // Mode (a): public new-account accept.
    $createA = e1TeamApiBearer($ownerToken)
        ->withHeader('Idempotency-Key', 'accept-a-1')
        ->postJson('/api/partner/team/invitations', [
            'email' => 'new.staff@example.test',
            'role' => 'booking',
        ])->assertCreated();
    $tokenA = e1TeamApiExtractToken((string) $createA->json('meta.accept_url'));
    $inviteAId = (int) $createA->json('data.id');

    $acceptA = $this->postJson('/api/public/team-invitations/' . $tokenA . '/accept', [
        'name' => 'New Booking Staff',
        'password' => 'StrongPass1',
        'locale' => 'en',
    ]);
    $acceptA->assertCreated()
        ->assertJsonPath('data.user.email', 'new.staff@example.test')
        ->assertJsonPath('data.user.role', 'partner')
        ->assertJsonPath('data.membership.role', 'booking')
        ->assertJsonPath('data.membership.status', 'active');
    e1TeamApiAssertNoStore($acceptA);

    $plainStaffToken = (string) $acceptA->json('data.token');
    $pat = PersonalAccessToken::findToken($plainStaffToken);
    expect($pat)->not->toBeNull()
        ->and((int) $pat->getAttribute('partner_membership_id'))->toBe((int) $acceptA->json('data.membership.id'))
        ->and($pat->abilities)->not->toContain('*')
        ->and($pat->abilities)->toBe(PartnerTeamAccess::abilitiesForRole(PartnerMembership::ROLE_BOOKING));

    // Reused token is rejected with bare 404.
    $this->postJson('/api/public/team-invitations/' . $tokenA . '/accept', [
        'name' => 'Replay',
        'password' => 'StrongPass1',
    ])->assertNotFound()->assertJsonMissingPath('error_code');

    // Public accept with already-existing email -> 409 TEAM_ACCEPT_EMAIL_EXISTS (role untouched).
    $existingTraveler = User::factory()->traveler()->create(['status' => 'active', 'email' => 'trav.conflict@example.test']);
    $travInviteToken = 'trav-conflict-' . Str::random(32);
    PartnerMemberInvitation::create([
        'partner_id' => $partner->id,
        'inviter_user_id' => $owner->id,
        'email' => $existingTraveler->email,
        'proposed_role' => 'catalog',
        'token_hash' => hash('sha256', $travInviteToken),
        'status' => PartnerMemberInvitation::STATUS_PENDING,
        'expires_at' => now()->addDays(7),
    ]);
    $this->postJson('/api/public/team-invitations/' . $travInviteToken . '/accept', [
        'name' => 'Overwrite Attempt',
        'password' => 'StrongPass1',
    ])->assertStatus(409)->assertJsonPath('error_code', 'TEAM_ACCEPT_EMAIL_EXISTS');
    expect($existingTraveler->fresh()->role)->toBe('traveler');

    // Mode (b): OC-E1-01 strict role-conflict guard rejects admin, traveler, owner, and existing staff.
    $admin = User::factory()->admin()->create(['status' => 'active', 'email' => 'admin.conflict@example.test']);
    $adminToken = $admin->createToken('adm-accept', ['*'])->plainTextToken;
    $adminInvite = 'admin-conflict-' . Str::random(32);
    PartnerMemberInvitation::create([
        'partner_id' => $partner->id,
        'inviter_user_id' => $owner->id,
        'email' => $admin->email,
        'proposed_role' => 'catalog',
        'token_hash' => hash('sha256', $adminInvite),
        'status' => PartnerMemberInvitation::STATUS_PENDING,
        'expires_at' => now()->addDays(7),
    ]);
    $adminAccept = e1TeamApiBearer($adminToken)->postJson('/api/partner/team/invitation-accept', ['token' => $adminInvite]);
    $adminAccept->assertStatus(409)->assertJsonPath('error_code', 'TEAM_CANDIDATE_INELIGIBLE');
    e1TeamApiAssertNoStore($adminAccept);
    expect($admin->fresh()->role)->toBe('admin');

    $travToken = $existingTraveler->createToken('trav-accept', ['*'])->plainTextToken;
    $travAccept = e1TeamApiBearer($travToken)->postJson('/api/partner/team/invitation-accept', ['token' => $travInviteToken]);
    $travAccept->assertStatus(409)->assertJsonPath('error_code', 'TEAM_CANDIDATE_INELIGIBLE');
    e1TeamApiAssertNoStore($travAccept);
    expect($existingTraveler->fresh()->role)->toBe('traveler');

    // Existing partner owner rejected.
    [$otherOwner, , , $otherOwnerToken] = e1TeamApiPartnerSetup('Other Owner Tours');
    $ownerConflictToken = 'owner-conflict-' . Str::random(32);
    PartnerMemberInvitation::create([
        'partner_id' => $partner->id,
        'inviter_user_id' => $owner->id,
        'email' => $otherOwner->email,
        'proposed_role' => 'catalog',
        'token_hash' => hash('sha256', $ownerConflictToken),
        'status' => PartnerMemberInvitation::STATUS_PENDING,
        'expires_at' => now()->addDays(7),
    ]);
    e1TeamApiBearer($otherOwnerToken)->postJson('/api/partner/team/invitation-accept', ['token' => $ownerConflictToken])
        ->assertStatus(409)->assertJsonPath('error_code', 'TEAM_CANDIDATE_INELIGIBLE');

    // Existing staff rejected.
    [$existingStaff, , $existingStaffToken] = e1TeamApiStaff($partner, PartnerMembership::ROLE_READ_ONLY);
    $staffConflictToken = 'staff-conflict-' . Str::random(32);
    PartnerMemberInvitation::create([
        'partner_id' => $partner->id,
        'inviter_user_id' => $owner->id,
        'email' => $existingStaff->email,
        'proposed_role' => 'finance',
        'token_hash' => hash('sha256', $staffConflictToken),
        'status' => PartnerMemberInvitation::STATUS_PENDING,
        'expires_at' => now()->addDays(7),
    ]);
    e1TeamApiBearer($existingStaffToken)->postJson('/api/partner/team/invitation-accept', ['token' => $staffConflictToken])
        ->assertStatus(409)->assertJsonPath('error_code', 'TEAM_CANDIDATE_INELIGIBLE');

    // Eligible partner-role user with no partner/membership succeeds (mode b).
    $eligibleUser = User::factory()->partner()->create(['status' => 'active', 'email' => 'eligible.staff@example.test']);
    $eligibleToken = $eligibleUser->createToken('elig-login', ['partner'])->plainTextToken;
    $createB = e1TeamApiBearer($ownerToken)
        ->withHeader('Idempotency-Key', 'accept-b-1')
        ->postJson('/api/partner/team/invitations', [
            'email' => $eligibleUser->email,
            'role' => 'finance',
        ])->assertCreated();
    $tokenB = e1TeamApiExtractToken((string) $createB->json('meta.accept_url'));

    $acceptB = e1TeamApiBearer($eligibleToken)->postJson('/api/partner/team/invitation-accept', ['token' => $tokenB]);
    $acceptB->assertCreated()
        ->assertJsonPath('data.user.id', $eligibleUser->id)
        ->assertJsonPath('data.membership.role', 'finance')
        ->assertJsonPath('data.membership.status', 'active');
    e1TeamApiAssertNoStore($acceptB);

    $boundPatB = PersonalAccessToken::findToken((string) $acceptB->json('data.token'));
    expect($boundPatB)->not->toBeNull()
        ->and((int) $boundPatB->getAttribute('partner_membership_id'))->toBe((int) $acceptB->json('data.membership.id'))
        ->and($boundPatB->abilities)->toBe(PartnerTeamAccess::abilitiesForRole(PartnerMembership::ROLE_FINANCE));

    // Expired token -> bare 404 on preview and public accept.
    $expiredToken = 'expired-' . Str::random(32);
    DB::table('partner_member_invitations')->insert([
        'partner_id' => $partner->id,
        'inviter_user_id' => $owner->id,
        'email' => 'expired@example.test',
        'proposed_role' => 'catalog',
        'token_hash' => hash('sha256', $expiredToken),
        'status' => PartnerMemberInvitation::STATUS_PENDING,
        'expires_at' => now()->subMinute(),
        'resend_count' => 0,
        'created_at' => now()->subDays(8),
        'updated_at' => now()->subDays(8),
    ]);

    $this->getJson('/api/public/team-invitations/' . $expiredToken)
        ->assertNotFound()->assertJsonMissingPath('error_code');
    expect(PartnerMemberInvitation::query()->where('token_hash', hash('sha256', $expiredToken))->value('status'))
        ->toBe(PartnerMemberInvitation::STATUS_EXPIRED);

    // Ensure invite_accepted audit entry exists for mode (a).
    expect(GovernanceAuditLog::query()
        ->where('action', PartnerTeamAuditActions::INVITE_ACCEPTED)
        ->where('metadata->invitation_id', $inviteAId)
        ->count())->toBe(1);
});

it('manages member lifecycle, revokes tokens immediately, guards last owner, and detaches accepted invites on removal', function (): void {
    Mail::fake();
    [$owner, $partner, $ownerMembership, $ownerToken] = e1TeamApiPartnerSetup('Lifecycle Tours');

    // Onboard a member via invitation so accepted_membership_id FK is populated.
    $createInvite = e1TeamApiBearer($ownerToken)
        ->withHeader('Idempotency-Key', 'lifecycle-invite-1')
        ->postJson('/api/partner/team/invitations', [
            'email' => 'lifecycle.staff@example.test',
            'role' => 'booking',
        ])->assertCreated();
    $inviteToken = e1TeamApiExtractToken((string) $createInvite->json('meta.accept_url'));
    $accept = $this->postJson('/api/public/team-invitations/' . $inviteToken . '/accept', [
        'name' => 'Lifecycle Staff',
        'password' => 'StrongPass1',
    ])->assertCreated();

    $memberId = (int) $accept->json('data.membership.id');
    $memberToken = (string) $accept->json('data.token');

    // Owner member list includes owner with is_owner=true and staff with is_owner=false.
    $membersList = e1TeamApiBearer($ownerToken)->getJson('/api/partner/team/members?limit=1');
    $membersList->assertOk()
        ->assertJsonPath('data.0.id', $ownerMembership->id)
        ->assertJsonPath('data.0.is_owner', true)
        ->assertJsonPath('meta.limit', 1);
    e1TeamApiAssertNoStore($membersList);
    $nextCursor = (string) $membersList->json('meta.next_cursor');
    expect($nextCursor)->not->toBe('');

    e1TeamApiBearer($ownerToken)->getJson('/api/partner/team/members?limit=1&cursor=' . urlencode($nextCursor))
        ->assertOk()
        ->assertJsonPath('data.0.id', $memberId)
        ->assertJsonPath('data.0.is_owner', false);

    // Owner cannot be assigned role, demoted, suspended, reactivated, or removed.
    e1TeamApiBearer($ownerToken)->patchJson('/api/partner/team/members/' . $memberId . '/role', ['role' => 'owner'])
        ->assertUnprocessable();
    e1TeamApiBearer($ownerToken)->patchJson('/api/partner/team/members/' . $ownerMembership->id . '/role', ['role' => 'catalog'])
        ->assertStatus(409)->assertJsonPath('error_code', 'TEAM_MEMBERSHIP_OWNER_INVARIANT');
    e1TeamApiBearer($ownerToken)->postJson('/api/partner/team/members/' . $ownerMembership->id . '/suspend', ['reason' => 'no'])
        ->assertStatus(409)->assertJsonPath('error_code', 'TEAM_MEMBERSHIP_OWNER_INVARIANT');
    e1TeamApiBearer($ownerToken)->postJson('/api/partner/team/members/' . $ownerMembership->id . '/reactivate')
        ->assertStatus(409)->assertJsonPath('error_code', 'TEAM_MEMBERSHIP_OWNER_INVARIANT');
    e1TeamApiBearer($ownerToken)->deleteJson('/api/partner/team/members/' . $ownerMembership->id)
        ->assertStatus(409)->assertJsonPath('error_code', 'TEAM_MEMBERSHIP_OWNER_INVARIANT');

    // Role change revokes bound tokens immediately; same-role update is a no-op with zero new audit rows.
    $roleChange = e1TeamApiBearer($ownerToken)->patchJson('/api/partner/team/members/' . $memberId . '/role', [
        'role' => 'read_only',
    ]);
    $roleChange->assertOk()->assertJsonPath('data.role', 'read_only');
    e1TeamApiAssertNoStore($roleChange);

    e1TeamApiBearer($memberToken)->getJson('/api/partner/profile')->assertUnauthorized();

    $roleAuditCount = GovernanceAuditLog::query()->where('action', PartnerTeamAuditActions::ROLE_CHANGED)->count();
    expect($roleAuditCount)->toBe(1);
    e1TeamApiBearer($ownerToken)->patchJson('/api/partner/team/members/' . $memberId . '/role', [
        'role' => 'read_only',
    ])->assertOk();
    expect(GovernanceAuditLog::query()->where('action', PartnerTeamAuditActions::ROLE_CHANGED)->count())->toBe(1);

    // Mint a fresh token and suspend the member (free-text reason must not leak into audit).
    $member = PartnerMembership::query()->findOrFail($memberId);
    $freshTokenAfterRole = PartnerTeamAccess::mintStaffToken($member->user, $member, 'post-role')->plainTextToken;
    $sensitiveReason = 'Confidential HR investigation note #42';

    $suspend = e1TeamApiBearer($ownerToken)->postJson('/api/partner/team/members/' . $memberId . '/suspend', [
        'reason' => $sensitiveReason,
    ]);
    $suspend->assertOk()->assertJsonPath('data.status', 'suspended');
    e1TeamApiAssertNoStore($suspend);

    e1TeamApiBearer($freshTokenAfterRole)->getJson('/api/partner/profile')->assertUnauthorized();

    $suspendLog = GovernanceAuditLog::query()->where('action', PartnerTeamAuditActions::SUSPENDED)->firstOrFail();
    expect(json_encode([$suspendLog->before_state, $suspendLog->after_state, $suspendLog->metadata]))
        ->not->toContain($sensitiveReason);

    // Duplicate suspend is a converging no-op with no new audit row.
    e1TeamApiBearer($ownerToken)->postJson('/api/partner/team/members/' . $memberId . '/suspend', ['reason' => 'again'])
        ->assertOk();
    expect(GovernanceAuditLog::query()->where('action', PartnerTeamAuditActions::SUSPENDED)->count())->toBe(1);

    // Reactivate restores active status without resurrecting old tokens; duplicate reactivate is no-op.
    $this->travel(61)->seconds();
    $reactivate = e1TeamApiBearer($ownerToken)->postJson('/api/partner/team/members/' . $memberId . '/reactivate');
    $reactivate->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.suspended_at', null)
        ->assertJsonPath('data.suspend_reason', null);
    e1TeamApiBearer($freshTokenAfterRole)->getJson('/api/partner/profile')->assertUnauthorized();

    e1TeamApiBearer($ownerToken)->postJson('/api/partner/team/members/' . $memberId . '/reactivate')->assertOk();
    expect(GovernanceAuditLog::query()->where('action', PartnerTeamAuditActions::REACTIVATED)->count())->toBe(1);

    // Remove member originally onboarded via invitation (verifies accepted_membership_id FK detach).
    $tokenBeforeDelete = PartnerTeamAccess::mintStaffToken($member->user, $member->fresh(), 'pre-delete')->plainTextToken;
    $remove = e1TeamApiBearer($ownerToken)->deleteJson('/api/partner/team/members/' . $memberId);
    $remove->assertOk()
        ->assertJsonPath('data.removed', true)
        ->assertJsonPath('data.tokens_revoked', 1);
    e1TeamApiAssertNoStore($remove);
    e1TeamApiBearer($tokenBeforeDelete)->getJson('/api/partner/profile')->assertUnauthorized();

    // Repeat delete returns 404.
    e1TeamApiBearer($ownerToken)->deleteJson('/api/partner/team/members/' . $memberId)
        ->assertNotFound()->assertJsonPath('error_code', 'TEAM_MEMBER_NOT_FOUND');

    // Re-inviting the removed email succeeds.
    e1TeamApiBearer($ownerToken)
        ->withHeader('Idempotency-Key', 'lifecycle-reinvite-1')
        ->postJson('/api/partner/team/invitations', [
            'email' => 'lifecycle.staff@example.test',
            'role' => 'catalog',
        ])->assertCreated();

    // Staff self-removal succeeds and revokes own bound token.
    [, $selfMembership, $selfToken] = e1TeamApiStaff($partner, PartnerMembership::ROLE_MARKETING);
    $selfDelete = e1TeamApiBearer($selfToken)->deleteJson('/api/partner/team/members/' . $selfMembership->id);
    $selfDelete->assertOk()
        ->assertJsonPath('data.removed', true)
        ->assertJsonPath('data.tokens_revoked', 1);
    e1TeamApiBearer($selfToken)->getJson('/api/partner/profile')->assertUnauthorized();
});

it('scopes team audit logs per partner', function (): void {
    Mail::fake();
    [, $partnerA, , $ownerTokenA] = e1TeamApiPartnerSetup('Audit Alpha');
    [, , , $ownerTokenB] = e1TeamApiPartnerSetup('Audit Beta');

    e1TeamApiBearer($ownerTokenA)
        ->withHeader('Idempotency-Key', 'audit-a-1')
        ->postJson('/api/partner/team/invitations', [
            'email' => 'audit.a@example.test',
            'role' => 'catalog',
        ])->assertCreated();

    e1TeamApiBearer($ownerTokenB)
        ->withHeader('Idempotency-Key', 'audit-b-1')
        ->postJson('/api/partner/team/invitations', [
            'email' => 'audit.b@example.test',
            'role' => 'finance',
        ])->assertCreated();

    $auditA = e1TeamApiBearer($ownerTokenA)->getJson('/api/partner/team/audit');
    $auditA->assertOk();
    e1TeamApiAssertNoStore($auditA);
    $rowsA = $auditA->json('data');
    expect($rowsA)->not->toBeEmpty();
    foreach ($rowsA as $row) {
        expect((int) ($row['metadata']['partner_id'] ?? 0))->toBe((int) $partnerA->id);
    }
});

it('vetoes team mutations with 503 TEAM_AUDIT_INSECURE_WRITE when audit write fails', function (): void {
    Mail::fake();
    [, , , $ownerTokenA] = e1TeamApiPartnerSetup('Veto Alpha');

    $beforeInvites = PartnerMemberInvitation::query()->count();
    $beforeMailCount = Mail::queued(PartnerTeamInvitationMail::class)->count();

    $mockAudit = Mockery::mock(GovernanceAuditService::class);
    $mockAudit->shouldReceive('log')->once()->andThrow(new RuntimeException('audit down'));
    $this->app->instance(GovernanceAuditService::class, $mockAudit);

    $vetoed = e1TeamApiBearer($ownerTokenA)
        ->withHeader('Idempotency-Key', 'audit-veto-key')
        ->postJson('/api/partner/team/invitations', [
            'email' => 'veto@example.test',
            'role' => 'booking',
        ]);
    $vetoed->assertStatus(503)->assertJsonPath('error_code', 'TEAM_AUDIT_INSECURE_WRITE');
    e1TeamApiAssertNoStore($vetoed);

    expect(PartnerMemberInvitation::query()->count())->toBe($beforeInvites)
        ->and(Mail::queued(PartnerTeamInvitationMail::class)->count())->toBe($beforeMailCount);
});
