<?php

use App\Domains\Booking\Support\BookingMessageAccess;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerMemberInvitation;
use App\Domains\Partner\Models\PartnerMembership;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Domains\Partner\Support\PartnerTeamAccess;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

function e1PartnerSetup(array $partnerOverrides = [], array $userOverrides = []): array
{
    $owner = User::factory()->partner()->create(array_merge(['status' => 'active'], $userOverrides));
    $partner = Partner::create(array_merge([
        'user_id' => $owner->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ], $partnerOverrides));
    $ownerMembership = PartnerMembership::create([
        'partner_id' => $partner->id,
        'user_id' => $owner->id,
        'role' => PartnerMembership::ROLE_OWNER,
        'status' => PartnerMembership::STATUS_ACTIVE,
    ]);

    return [$owner, $partner, $ownerMembership];
}

function e1DelegatedMember(Partner $partner, string $role, array $userOverrides = [], array $membershipOverrides = []): array
{
    $user = User::factory()->partner()->create(array_merge(['status' => 'active'], $userOverrides));
    $membership = PartnerMembership::create(array_merge([
        'partner_id' => $partner->id,
        'user_id' => $user->id,
        'role' => $role,
        'status' => PartnerMembership::STATUS_ACTIVE,
    ], $membershipOverrides));

    return [$user, $membership];
}

function e1StaffWithToken(Partner $partner, string $role): array
{
    [$user, $membership] = e1DelegatedMember($partner, $role);
    $newToken = PartnerTeamAccess::mintStaffToken($user, $membership, 'e1-' . $role . '-token');
    $user->withAccessToken($newToken->accessToken);

    return [$user, $membership, $newToken->plainTextToken, $newToken->accessToken];
}

function e1ShadowPartnerFor(User $user): Partner
{
    return Partner::create([
        'user_id' => $user->id,
        'role' => 'staff',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ]);
}

function e1Invitation(Partner $partner, User $inviter, array $overrides = []): PartnerMemberInvitation
{
    return PartnerMemberInvitation::create(array_merge([
        'partner_id' => $partner->id,
        'inviter_user_id' => $inviter->id,
        'email' => 'e1-invite-' . Str::lower(Str::random(10)) . '@example.test',
        'proposed_role' => PartnerMembership::ROLE_CATALOG,
        'token_hash' => hash('sha256', Str::random(32)),
        'status' => PartnerMemberInvitation::STATUS_PENDING,
        'expires_at' => now()->addDays(7),
    ], $overrides));
}

it('allows active approved and legacy complete partner owners with wildcard tokens', function (): void {
    foreach (['approved', 'complete'] as $status) {
        [$owner, , $ownerMembership] = e1PartnerSetup(['onboarding_status' => $status]);
        $newToken = $owner->createToken('e1-owner-token', ['*']);
        $owner->withAccessToken($newToken->accessToken);

        $resolved = PartnerTeamAccess::resolveActiveMembership($owner);

        expect($resolved)->not->toBeNull()
            ->and($resolved?->getKey())->toBe($ownerMembership->getKey())
            ->and($resolved?->role)->toBe(PartnerMembership::ROLE_OWNER)
            ->and(PartnerReadAccess::isRestricted($owner))->toBeFalse();

        foreach ([
            'partner',
            PartnerReadAccess::DASHBOARD,
            PartnerReadAccess::LIST,
            PartnerReadAccess::DETAIL,
            PartnerReadAccess::CONTACT,
            PartnerReadAccess::AUDIT,
            PartnerTeamAccess::TOURS_READ,
            PartnerTeamAccess::TOURS_WRITE,
            PartnerTeamAccess::BOOKINGS_WRITE,
            PartnerTeamAccess::REVIEWS_READ,
            PartnerTeamAccess::REVIEWS_WRITE,
            PartnerFinanceSupportAccess::FINANCE_READ,
            PartnerFinanceSupportAccess::SUPPORT_READ,
            PartnerFinanceSupportAccess::SUPPORT_CREATE,
        ] as $ability) {
            expect(PartnerTeamAccess::allows($owner, $ability))->toBeTrue();
        }
    }
});

it('does not elevate restricted owner tokens beyond their minted abilities', function (): void {
    [$owner] = e1PartnerSetup();
    $newToken = $owner->createToken('owner-scoped', ['partner', PartnerReadAccess::DASHBOARD]);
    $owner->withAccessToken($newToken->accessToken);

    expect(PartnerReadAccess::isRestricted($owner))->toBeTrue()
        ->and(PartnerTeamAccess::allows($owner, PartnerReadAccess::DASHBOARD))->toBeTrue()
        ->and(PartnerTeamAccess::allows($owner, PartnerTeamAccess::TOURS_WRITE))->toBeFalse()
        ->and(PartnerTeamAccess::allows($owner, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();
});

it('classifies all E1 abilities and every minted staff token as restricted', function (): void {
    foreach (PartnerTeamAccess::ABILITIES as $ability) {
        $user = User::factory()->partner()->create(['status' => 'active']);
        $newToken = $user->createToken('e1-probe', ['partner', $ability]);
        $user->withAccessToken($newToken->accessToken);

        expect(PartnerReadAccess::isRestricted($user))->toBeTrue()
            ->and(PartnerTeamAccess::hasScopedAbility($user))->toBeTrue();
    }

    [, $partner] = e1PartnerSetup();

    foreach (PartnerMembership::DELEGATED_ROLES as $role) {
        [$user, , , $accessToken] = e1StaffWithToken($partner, $role);

        expect(PartnerReadAccess::isRestricted($user))->toBeTrue()
            ->and($accessToken->abilities)->not->toContain('*')
            ->and(PartnerTeamAccess::hasScopedAbility($user))
            ->toBe(array_values(array_intersect($accessToken->abilities, PartnerTeamAccess::ABILITIES)) !== []);
    }
});

it('mints non-wildcard staff tokens bound to the active membership', function (): void {
    [, $partner] = e1PartnerSetup();
    [$user, $membership] = e1DelegatedMember($partner, PartnerMembership::ROLE_CATALOG);

    $newToken = PartnerTeamAccess::mintStaffToken($user, $membership, 'e1-mint-probe');

    expect($newToken->accessToken->abilities)->toBe(PartnerTeamAccess::abilitiesForRole(PartnerMembership::ROLE_CATALOG))
        ->and($newToken->accessToken->abilities)->not->toContain('*')
        ->and($newToken->accessToken->can('*'))->toBeFalse()
        ->and((int) $newToken->accessToken->partner_membership_id)->toBe((int) $membership->getKey());

    $persisted = DB::table('personal_access_tokens')->where('id', $newToken->accessToken->getKey())->first();

    expect($persisted)->not->toBeNull()
        ->and((int) $persisted->partner_membership_id)->toBe((int) $membership->getKey())
        ->and(json_decode((string) $persisted->abilities, true))->toBe(
            PartnerTeamAccess::abilitiesForRole(PartnerMembership::ROLE_CATALOG)
        );
});

it('refuses to mint staff tokens for owner, suspended, or wrong-user memberships', function (): void {
    [$owner, $partner, $ownerMembership] = e1PartnerSetup();
    $before = DB::table('personal_access_tokens')->count();

    expect(fn () => PartnerTeamAccess::mintStaffToken($owner, $ownerMembership, 'bad-owner'))
        ->toThrow(InvalidArgumentException::class);

    [$suspendedUser, $suspendedMembership] = e1DelegatedMember($partner, PartnerMembership::ROLE_CATALOG, [], [
        'status' => PartnerMembership::STATUS_SUSPENDED,
        'suspended_at' => now(),
        'suspend_reason' => 'Test suspension',
    ]);

    expect(fn () => PartnerTeamAccess::mintStaffToken($suspendedUser, $suspendedMembership, 'bad-suspended'))
        ->toThrow(InvalidArgumentException::class);

    [, $memberMembership] = e1DelegatedMember($partner, PartnerMembership::ROLE_CATALOG);
    $otherUser = User::factory()->partner()->create(['status' => 'active']);

    expect(fn () => PartnerTeamAccess::mintStaffToken($otherUser, $memberMembership, 'bad-user'))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('personal_access_tokens')->count())->toBe($before);
});

it('freezes exact delegated ability sets with no unknown abilities and rejects unknown roles', function (): void {
    $expected = [
        PartnerMembership::ROLE_CATALOG => [
            'partner',
            PartnerReadAccess::DASHBOARD,
            PartnerTeamAccess::TOURS_READ,
            PartnerTeamAccess::TOURS_WRITE,
        ],
        PartnerMembership::ROLE_BOOKING => [
            'partner',
            PartnerReadAccess::DASHBOARD,
            PartnerReadAccess::LIST,
            PartnerReadAccess::DETAIL,
            PartnerReadAccess::AUDIT,
            PartnerTeamAccess::BOOKINGS_WRITE,
            BookingMessageAccess::READ,
            BookingMessageAccess::SEND,
            BookingMessageAccess::MARK_READ,
            BookingMessageAccess::REPORT,
            PartnerFinanceSupportAccess::SUPPORT_READ,
            PartnerFinanceSupportAccess::SUPPORT_CREATE,
        ],
        PartnerMembership::ROLE_FINANCE => [
            'partner',
            PartnerFinanceSupportAccess::FINANCE_READ,
        ],
        PartnerMembership::ROLE_MARKETING => [
            'partner',
            PartnerReadAccess::DASHBOARD,
            PartnerTeamAccess::REVIEWS_READ,
            PartnerTeamAccess::REVIEWS_WRITE,
            PartnerTeamAccess::TOURS_READ,
        ],
        PartnerMembership::ROLE_READ_ONLY => [
            'partner',
            PartnerReadAccess::DASHBOARD,
            PartnerTeamAccess::TOURS_READ,
            PartnerReadAccess::LIST,
            PartnerReadAccess::DETAIL,
            PartnerTeamAccess::REVIEWS_READ,
            PartnerReadAccess::AUDIT,
        ],
    ];

    $known = array_merge(
        ['partner'],
        PartnerTeamAccess::ABILITIES,
        PartnerFinanceSupportAccess::ABILITIES,
        BookingMessageAccess::ABILITIES,
        [
            PartnerReadAccess::READ_ONLY,
            PartnerReadAccess::DASHBOARD,
            PartnerReadAccess::LIST,
            PartnerReadAccess::DETAIL,
            PartnerReadAccess::CONTACT,
            PartnerReadAccess::AUDIT,
        ],
    );

    foreach ($expected as $role => $abilities) {
        $actual = PartnerTeamAccess::abilitiesForRole($role);

        expect($actual)->toBe($abilities)
            ->and($actual)->toBe(array_values(array_unique($actual)))
            ->and($actual)->not->toContain('*')
            ->and(array_values(array_diff($actual, $known)))->toBe([]);
    }

    expect(fn () => PartnerTeamAccess::abilitiesForRole(PartnerMembership::ROLE_OWNER))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => PartnerTeamAccess::abilitiesForRole('manager'))
        ->toThrow(InvalidArgumentException::class);
});

it('enforces exact role ability boundaries for every delegated role', function (): void {
    [, $partner] = e1PartnerSetup();
    $allAbilities = array_values(array_unique(array_merge(
        ['partner'],
        PartnerTeamAccess::ABILITIES,
        PartnerFinanceSupportAccess::ABILITIES,
        BookingMessageAccess::ABILITIES,
        [
            PartnerReadAccess::READ_ONLY,
            PartnerReadAccess::DASHBOARD,
            PartnerReadAccess::LIST,
            PartnerReadAccess::DETAIL,
            PartnerReadAccess::CONTACT,
            PartnerReadAccess::AUDIT,
        ],
    )));

    foreach (PartnerMembership::DELEGATED_ROLES as $role) {
        [$user] = e1StaffWithToken($partner, $role);
        $allowed = PartnerTeamAccess::abilitiesForRole($role);

        foreach ($allAbilities as $ability) {
            expect(PartnerTeamAccess::allows($user, $ability))->toBe(in_array($ability, $allowed, true));
        }
    }

    [$financeUser] = e1StaffWithToken($partner, PartnerMembership::ROLE_FINANCE);

    expect(PartnerTeamAccess::allows($financeUser, PartnerFinanceSupportAccess::FINANCE_READ))->toBeTrue()
        ->and(PartnerTeamAccess::allows($financeUser, PartnerReadAccess::LIST))->toBeFalse()
        ->and(PartnerTeamAccess::allows($financeUser, PartnerReadAccess::DETAIL))->toBeFalse()
        ->and(PartnerTeamAccess::allows($financeUser, PartnerFinanceSupportAccess::SUPPORT_READ))->toBeFalse()
        ->and(PartnerTeamAccess::allows($financeUser, PartnerFinanceSupportAccess::SUPPORT_CREATE))->toBeFalse()
        ->and(PartnerTeamAccess::allows($financeUser, PartnerTeamAccess::TOURS_READ))->toBeFalse()
        ->and(PartnerTeamAccess::allows($financeUser, PartnerTeamAccess::TOURS_WRITE))->toBeFalse();
});

it('fails closed when the token row has been revoked even on a stale in-memory user', function (): void {
    [, $partner] = e1PartnerSetup();
    [$user, , , $accessToken] = e1StaffWithToken($partner, PartnerMembership::ROLE_CATALOG);
    $accessToken->delete();

    expect(PartnerTeamAccess::allows($user, PartnerTeamAccess::TOURS_READ))->toBeFalse()
        ->and(PartnerTeamAccess::resolveActiveMembership($user))->toBeNull();
});

it('fails closed when the user is suspended in the database', function (): void {
    [, $partner] = e1PartnerSetup();
    [$user] = e1StaffWithToken($partner, PartnerMembership::ROLE_CATALOG);
    DB::table('users')->where('id', $user->getKey())->update(['status' => 'suspended']);

    expect($user->status)->toBe('active')
        ->and(PartnerTeamAccess::allows($user, PartnerTeamAccess::TOURS_READ))->toBeFalse()
        ->and(PartnerTeamAccess::resolveActiveMembership($user))->toBeNull();
});

it('fails closed when the membership is suspended in the database', function (): void {
    [, $partner] = e1PartnerSetup();
    [$user, $membership] = e1StaffWithToken($partner, PartnerMembership::ROLE_CATALOG);
    DB::table('partner_memberships')->where('id', $membership->getKey())->update([
        'status' => PartnerMembership::STATUS_SUSPENDED,
        'suspended_at' => now(),
        'suspend_reason' => 'Test suspension',
        'updated_at' => now(),
    ]);

    expect($membership->status)->toBe(PartnerMembership::STATUS_ACTIVE)
        ->and(PartnerTeamAccess::allows($user, PartnerTeamAccess::TOURS_READ))->toBeFalse()
        ->and(PartnerTeamAccess::resolveActiveMembership($user))->toBeNull();
});

it('fails closed when the membership has been deleted', function (): void {
    [, $partner] = e1PartnerSetup();
    [$user, $membership, , $accessToken] = e1StaffWithToken($partner, PartnerMembership::ROLE_CATALOG);

    // FK RESTRICT forbids dangling bound tokens, so detach the binding before
    // removing the membership row while keeping the stale in-memory token/user.
    DB::table('personal_access_tokens')
        ->where('id', $accessToken->getKey())
        ->update(['partner_membership_id' => null]);
    $membership->delete();

    expect(PartnerTeamAccess::allows($user, PartnerTeamAccess::TOURS_READ))->toBeFalse()
        ->and(PartnerTeamAccess::resolveActiveMembership($user))->toBeNull();
});

it('fails closed when the partner is deactivated in the database', function (): void {
    [, $partner] = e1PartnerSetup();
    [$user] = e1StaffWithToken($partner, PartnerMembership::ROLE_CATALOG);
    DB::table('partners')->where('id', $partner->getKey())->update(['is_active' => false]);

    expect($partner->is_active)->toBeTrue()
        ->and(PartnerTeamAccess::allows($user, PartnerTeamAccess::TOURS_READ))->toBeFalse()
        ->and(PartnerTeamAccess::resolveActiveMembership($user))->toBeNull();
});

it('fails closed when the token is bound to a mismatched membership', function (): void {
    [, $partner] = e1PartnerSetup();
    [$user, , , $accessToken] = e1StaffWithToken($partner, PartnerMembership::ROLE_CATALOG);
    [, $otherMembership] = e1DelegatedMember($partner, PartnerMembership::ROLE_CATALOG);
    DB::table('personal_access_tokens')
        ->where('id', $accessToken->getKey())
        ->update(['partner_membership_id' => $otherMembership->getKey()]);

    expect(PartnerTeamAccess::allows($user, PartnerTeamAccess::TOURS_READ))->toBeFalse()
        ->and(PartnerTeamAccess::resolveActiveMembership($user))->toBeNull();
});

it('denies all delegated staff roles on owner-only stripe and financial-summary HTTP routes', function (): void {
    [, $partner] = e1PartnerSetup();
    $endpoints = [
        ['POST', '/api/partner/stripe/onboard'],
        ['GET', '/api/partner/stripe/status'],
        ['GET', '/api/partner/stripe/dashboard'],
        ['GET', '/api/partner/financial-summary'],
    ];

    foreach (PartnerMembership::DELEGATED_ROLES as $role) {
        [$user, , $plainToken] = e1StaffWithToken($partner, $role);
        e1ShadowPartnerFor($user);

        foreach ($endpoints as [$method, $uri]) {
            $this->withHeader('Authorization', 'Bearer ' . $plainToken)
                ->json($method, $uri)
                ->assertStatus(403);
        }
    }
});

it('denies finance staff on partner bookings index and detail HTTP routes', function (): void {
    [, $partner] = e1PartnerSetup();
    [$financeUser, , $financeToken] = e1StaffWithToken($partner, PartnerMembership::ROLE_FINANCE);
    e1ShadowPartnerFor($financeUser);

    $this->withHeader('Authorization', 'Bearer ' . $financeToken)
        ->getJson('/api/partner/bookings')
        ->assertStatus(403);

    $this->withHeader('Authorization', 'Bearer ' . $financeToken)
        ->getJson('/api/partner/bookings/BK-E1-NOTFOUND')
        ->assertStatus(403);
});

it('rejects mutation of the owner membership with a 409 conflict', function (): void {
    [, $partner, $ownerMembership] = e1PartnerSetup();

    try {
        PartnerTeamAccess::assertMutableMembership($ownerMembership);
        $this->fail('Expected owner membership to be immutable.');
    } catch (ConflictHttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }

    [, $staffMembership] = e1DelegatedMember($partner, PartnerMembership::ROLE_CATALOG);
    PartnerTeamAccess::assertMutableMembership($staffMembership);

    expect($staffMembership->isOwner())->toBeFalse();
});

it('rejects ineligible invitation candidates with 409 without mutating user roles', function (): void {
    [$owner, $partner] = e1PartnerSetup();
    $admin = User::factory()->admin()->create(['status' => 'active']);
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    [$staffUser] = e1DelegatedMember($partner, PartnerMembership::ROLE_CATALOG);

    $candidates = [
        'admin' => $admin,
        'traveler' => $traveler,
        'partner owner' => $owner,
        'existing staff member' => $staffUser,
    ];

    foreach ($candidates as $label => $candidate) {
        $roleBefore = DB::table('users')->where('id', $candidate->getKey())->value('role');

        try {
            PartnerTeamAccess::assertEligibleInviteCandidate($candidate);
            $this->fail("Expected 409 for {$label}.");
        } catch (ConflictHttpException $e) {
            expect($e->getStatusCode())->toBe(409);
        }

        expect(DB::table('users')->where('id', $candidate->getKey())->value('role'))->toBe($roleBefore);
    }

    $eligible = User::factory()->partner()->create(['status' => 'active']);
    expect(PartnerTeamAccess::isEligibleInviteCandidate($eligible))->toBeTrue();
    PartnerTeamAccess::assertEligibleInviteCandidate($eligible);
});

it('guards invitation sensitive and lifecycle columns from mass assignment', function (): void {
    [$owner, $partner] = e1PartnerSetup();
    [, $staffMembership] = e1DelegatedMember($partner, PartnerMembership::ROLE_CATALOG);

    $invitation = e1Invitation($partner, $owner, [
        'accepted_at' => now(),
        'accepted_membership_id' => $staffMembership->getKey(),
        'cancelled_at' => now(),
        'cancelled_by_user_id' => $owner->getKey(),
        'resend_count' => 7,
        'last_sent_at' => now(),
    ]);

    $row = DB::table('partner_member_invitations')->where('id', $invitation->getKey())->first();

    expect($row)->not->toBeNull()
        ->and($row->accepted_at)->toBeNull()
        ->and($row->accepted_membership_id)->toBeNull()
        ->and($row->cancelled_at)->toBeNull()
        ->and($row->cancelled_by_user_id)->toBeNull()
        ->and((int) $row->resend_count)->toBe(0)
        ->and($row->last_sent_at)->toBeNull();
});

it('rejects updates and deletes on terminal invitations', function (): void {
    [$owner, $partner] = e1PartnerSetup();

    foreach ([
        PartnerMemberInvitation::STATUS_ACCEPTED,
        PartnerMemberInvitation::STATUS_CANCELLED,
        PartnerMemberInvitation::STATUS_EXPIRED,
    ] as $status) {
        $invitation = e1Invitation($partner, $owner, ['status' => $status]);

        expect(fn () => $invitation->forceFill(['status' => PartnerMemberInvitation::STATUS_PENDING])->save())
            ->toThrow(LogicException::class);
        expect(fn () => $invitation->delete())
            ->toThrow(LogicException::class);

        $row = DB::table('partner_member_invitations')->where('id', $invitation->getKey())->first();

        expect($row)->not->toBeNull()
            ->and($row->status)->toBe($status);
    }
});

it('hides the invitation token hash from serialization', function (): void {
    [$owner, $partner] = e1PartnerSetup();
    $hash = hash('sha256', 'e1-hidden-token-hash');
    $invitation = e1Invitation($partner, $owner, ['token_hash' => $hash]);

    $row = DB::table('partner_member_invitations')->where('id', $invitation->getKey())->first();

    expect($row)->not->toBeNull()
        ->and($row->token_hash)->toBe($hash)
        ->and($invitation->toArray())->not->toHaveKey('token_hash')
        ->and($invitation->toJson())->not->toContain($hash);
});
