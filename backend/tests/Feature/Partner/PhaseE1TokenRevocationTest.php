<?php

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerMembership;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Domains\Partner\Support\PartnerTeamAccess;
use App\Domains\Partner\Support\PartnerTeamAuditActions;
use App\Domains\Partner\Support\PartnerTeamAuditWriter;
use App\Domains\Partner\Support\PartnerTokenRevocationService;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

uses(RefreshDatabase::class);

if (! function_exists('e1RevocationPartnerSetup')) {
    function e1RevocationPartnerSetup(array $partnerOverrides = []): array
    {
        $owner = User::factory()->partner()->create(['status' => 'active']);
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
}

if (! function_exists('e1RevocationMember')) {
    function e1RevocationMember(Partner $partner, string $role, array $membershipOverrides = []): array
    {
        $user = User::factory()->partner()->create(['status' => 'active']);
        $membership = PartnerMembership::create(array_merge([
            'partner_id' => $partner->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => PartnerMembership::STATUS_ACTIVE,
        ], $membershipOverrides));

        return [$user, $membership];
    }
}

if (! function_exists('e1RevocationStaffWithToken')) {
    function e1RevocationStaffWithToken(Partner $partner, string $role): array
    {
        [$user, $membership] = e1RevocationMember($partner, $role);
        $newToken = PartnerTeamAccess::mintStaffToken($user, $membership, 'e1-revocation-' . $role);
        $user->withAccessToken($newToken->accessToken);

        return [$user, $membership, $newToken];
    }
}

if (! function_exists('e1RevocationShadowPartner')) {
    function e1RevocationShadowPartner(User $user): Partner
    {
        return Partner::create([
            'user_id' => $user->id,
            'role' => 'staff',
            'onboarding_status' => 'approved',
            'is_active' => true,
        ]);
    }
}

if (! function_exists('e1RevocationTeamRequest')) {
    function e1RevocationTeamRequest(?User $user, ?int $partnerId = null): Request
    {
        $request = Request::create('/api/partner/team/members', 'GET');
        $request->setUserResolver(fn () => $user);
        if ($partnerId !== null) {
            $request->attributes->set('partner_id', $partnerId);
        }

        return $request;
    }
}

if (! function_exists('e1RevocationCaptureHttpException')) {
    function e1RevocationCaptureHttpException(callable $callback): ?HttpExceptionInterface
    {
        try {
            $callback();
        } catch (HttpExceptionInterface $e) {
            return $e;
        }

        return null;
    }
}

if (! function_exists('e1RevocationCaptureServiceVeto')) {
    function e1RevocationCaptureServiceVeto(callable $callback): ?ServiceUnavailableHttpException
    {
        try {
            $callback();
        } catch (ServiceUnavailableHttpException $e) {
            return $e;
        }

        return null;
    }
}

if (! function_exists('e1RevocationTour')) {
    function e1RevocationTour(Partner $partner): Tour
    {
        $category = Category::firstOrCreate(
            ['slug' => 'e1-revocation-cat'],
            ['name' => 'E1 Revocation', 'is_active' => true, 'display_order' => 1],
        );

        return Tour::create([
            'partner_id' => $partner->id,
            'category_id' => $category->id,
            'slug' => 'e1-revocation-tour-' . Str::random(10),
            'location' => 'Rome',
            'duration_minutes' => 60,
            'duration_label' => '1 hour',
            'group_size_min' => 1,
            'group_size_max' => 5,
            'price_amount' => 10000,
            'status' => 'published',
        ]);
    }
}

if (! function_exists('e1RevocationBooking')) {
    function e1RevocationBooking(Tour $tour, ?int $acceptedPartnerId): Booking
    {
        $traveler = User::factory()->traveler()->create(['status' => 'active']);

        return Booking::create([
            'reference' => Booking::generateReference(),
            'traveler_id' => $traveler->id,
            'tour_id' => $tour->id,
            'accepted_partner_id' => $acceptedPartnerId,
            'tour_date' => '2026-12-10',
            'participant_count' => 1,
            'price_per_person' => 10000,
            'total_price' => 10000,
            'currency' => 'EUR',
            'status' => Booking::STATUS_CONFIRMED,
            'locale' => 'en',
        ]);
    }
}

it('revokes only target membership-bound tokens for removal, downgrade, and suspension causes', function (): void {
    $service = app(PartnerTokenRevocationService::class);

    foreach ([
        PartnerTokenRevocationService::CAUSE_REMOVAL,
        PartnerTokenRevocationService::CAUSE_ROLE_DOWNGRADE,
        PartnerTokenRevocationService::CAUSE_SUSPENSION,
    ] as $cause) {
        [$owner, $partner] = e1RevocationPartnerSetup();
        [$targetUser, $targetMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_CATALOG);
        [$peerUser, $peerMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_BOOKING);
        [$otherOwner, $otherPartner] = e1RevocationPartnerSetup();
        [$otherStaffUser, $otherStaffMembership] = e1RevocationMember($otherPartner, PartnerMembership::ROLE_FINANCE);

        $firstTargetToken = PartnerTeamAccess::mintStaffToken($targetUser, $targetMembership, 'target-one');
        $secondTargetToken = PartnerTeamAccess::mintStaffToken($targetUser, $targetMembership, 'target-two');
        $unboundTargetToken = $targetUser->createToken('target-unbound', ['partner']);
        $ownerToken = $owner->createToken('owner-wildcard', ['*']);
        $peerToken = PartnerTeamAccess::mintStaffToken($peerUser, $peerMembership, 'peer-token');
        $otherOwnerToken = $otherOwner->createToken('other-owner-wildcard', ['*']);
        $otherStaffToken = PartnerTeamAccess::mintStaffToken($otherStaffUser, $otherStaffMembership, 'other-staff-token');

        $revoked = $service->revokeForMembership($targetMembership, $owner, $cause);

        expect($revoked)->toBe(2)
            ->and(DB::table('personal_access_tokens')->where('partner_membership_id', $targetMembership->id)->count())->toBe(0)
            ->and(DB::table('personal_access_tokens')->where('id', $firstTargetToken->accessToken->getKey())->exists())->toBeFalse()
            ->and(DB::table('personal_access_tokens')->where('id', $secondTargetToken->accessToken->getKey())->exists())->toBeFalse()
            ->and(DB::table('personal_access_tokens')->where('id', $unboundTargetToken->accessToken->getKey())->exists())->toBeTrue()
            ->and(DB::table('personal_access_tokens')->where('id', $ownerToken->accessToken->getKey())->exists())->toBeTrue()
            ->and(DB::table('personal_access_tokens')->where('id', $peerToken->accessToken->getKey())->exists())->toBeTrue()
            ->and(DB::table('personal_access_tokens')->where('id', $peerToken->accessToken->getKey())->value('partner_membership_id'))->toBe($peerMembership->id)
            ->and(DB::table('personal_access_tokens')->where('id', $otherOwnerToken->accessToken->getKey())->exists())->toBeTrue()
            ->and(DB::table('personal_access_tokens')->where('id', $otherStaffToken->accessToken->getKey())->exists())->toBeTrue()
            ->and(DB::table('personal_access_tokens')->where('id', $otherStaffToken->accessToken->getKey())->value('partner_membership_id'))->toBe($otherStaffMembership->id);
    }
});

it('returns zero and still writes the audit row when no tokens are bound to the membership', function (): void {
    [$owner, $partner] = e1RevocationPartnerSetup();
    [$staffUser, $staffMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_CATALOG);
    $unboundToken = $staffUser->createToken('unbound-token', ['partner']);
    $service = app(PartnerTokenRevocationService::class);

    $revoked = $service->revokeForMembership(
        $staffMembership,
        $owner,
        PartnerTokenRevocationService::CAUSE_REMOVAL,
    );

    expect($revoked)->toBe(0)
        ->and(DB::table('personal_access_tokens')->where('id', $unboundToken->accessToken->getKey())->exists())->toBeTrue();

    $log = DB::table('governance_audit_logs')
        ->where('action', PartnerTeamAuditActions::TOKENS_REVOKED)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->target_type)->toBe('membership')
        ->and((int) $log->target_id)->toBe((int) $staffMembership->id);

    $metadata = json_decode((string) $log->metadata, true, 512, JSON_THROW_ON_ERROR);

    expect($metadata)->toBeArray()
        ->and((int) $metadata['partner_id'])->toBe((int) $partner->id)
        ->and((int) $metadata['membership_id'])->toBe((int) $staffMembership->id)
        ->and((int) $metadata['token_count'])->toBe(0)
        ->and($metadata['cause'])->toBe(PartnerTokenRevocationService::CAUSE_REMOVAL);
});

it('rejects revoked staff tokens immediately with 401 while owner and peer staff tokens stay authenticated', function (): void {
    [$owner, $partner] = e1RevocationPartnerSetup();
    [$revokedUser, $revokedMembership, $revokedToken] = e1RevocationStaffWithToken($partner, PartnerMembership::ROLE_CATALOG);
    [$peerUser, $peerMembership, $peerToken] = e1RevocationStaffWithToken($partner, PartnerMembership::ROLE_BOOKING);
    e1RevocationShadowPartner($peerUser);
    $ownerToken = $owner->createToken('owner-token', ['*']);

    $service = app(PartnerTokenRevocationService::class);

    expect($service->revokeForMembership($revokedMembership, $owner, PartnerTokenRevocationService::CAUSE_REMOVAL))
        ->toBe(1);

    $this->app['auth']->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $revokedToken->plainTextToken)
        ->getJson('/api/partner/bookings')
        ->assertUnauthorized();

    $this->app['auth']->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $ownerToken->plainTextToken)
        ->getJson('/api/partner/bookings')
        ->assertOk();

    $this->app['auth']->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $peerToken->plainTextToken)
        ->getJson('/api/partner/bookings')
        ->assertForbidden();
});

it('persists a redacted token revocation audit row with no token, hash, or email leakage', function (): void {
    [$owner, $partner] = e1RevocationPartnerSetup();
    [$staffUser, $staffMembership, $newToken] = e1RevocationStaffWithToken($partner, PartnerMembership::ROLE_CATALOG);
    $plainTextToken = $newToken->plainTextToken;
    $rawToken = Str::after($plainTextToken, '|');
    $tokenHash = hash('sha256', $rawToken);
    $storedHash = (string) DB::table('personal_access_tokens')
        ->where('id', $newToken->accessToken->getKey())
        ->value('token');
    $service = app(PartnerTokenRevocationService::class);

    expect($service->revokeForMembership(
        $staffMembership,
        $owner,
        PartnerTokenRevocationService::CAUSE_SUSPENSION,
    ))->toBe(1);

    $log = DB::table('governance_audit_logs')
        ->where('action', PartnerTeamAuditActions::TOKENS_REVOKED)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->target_type)->toBe('membership')
        ->and((int) $log->target_id)->toBe((int) $staffMembership->id);

    $metadata = json_decode((string) $log->metadata, true, 512, JSON_THROW_ON_ERROR);

    expect($metadata)->toBeArray()
        ->and((int) $metadata['partner_id'])->toBe((int) $partner->id)
        ->and((int) $metadata['membership_id'])->toBe((int) $staffMembership->id)
        ->and((int) $metadata['token_count'])->toBe(1)
        ->and($metadata['cause'])->toBe(PartnerTokenRevocationService::CAUSE_SUSPENSION);

    $payload = implode(' ', array_map(
        static fn (mixed $value): string => is_string($value) ? $value : json_encode($value),
        [$log->before_state, $log->after_state, $log->metadata],
    ));

    expect($payload)->not->toContain($plainTextToken)
        ->and($payload)->not->toContain($rawToken)
        ->and($payload)->not->toContain($tokenHash)
        ->and($payload)->not->toContain($storedHash)
        ->and($payload)->not->toContain((string) $staffUser->email)
        ->and($payload)->not->toContain((string) $owner->email);
});

it('rolls back token revocation when the audit write throws', function (): void {
    [$owner, $partner] = e1RevocationPartnerSetup();
    [$staffUser, $staffMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_CATALOG);
    $firstToken = PartnerTeamAccess::mintStaffToken($staffUser, $staffMembership, 'veto-one');
    $secondToken = PartnerTeamAccess::mintStaffToken($staffUser, $staffMembership, 'veto-two');

    $audit = Mockery::mock(GovernanceAuditService::class);
    $audit->shouldReceive('log')->once()->andThrow(new RuntimeException('Audit unavailable'));
    $service = new PartnerTokenRevocationService(new PartnerTeamAuditWriter($audit));

    $thrown = e1RevocationCaptureServiceVeto(fn () => $service->revokeForMembership(
        $staffMembership,
        $owner,
        PartnerTokenRevocationService::CAUSE_REMOVAL,
    ));

    expect($thrown)->toBeInstanceOf(ServiceUnavailableHttpException::class)
        ->and($thrown?->getStatusCode())->toBe(503)
        ->and($thrown?->getMessage())->toBe('The team governance audit entry could not be recorded.')
        ->and(DB::table('personal_access_tokens')->where('partner_membership_id', $staffMembership->id)->count())->toBe(2)
        ->and(DB::table('personal_access_tokens')->where('id', $firstToken->accessToken->getKey())->exists())->toBeTrue()
        ->and(DB::table('personal_access_tokens')->where('id', $secondToken->accessToken->getKey())->exists())->toBeTrue()
        ->and(DB::table('governance_audit_logs')->where('action', PartnerTeamAuditActions::TOKENS_REVOKED)->count())->toBe(0);
});

it('rolls back token revocation when the audit writer returns an unsaved entry', function (): void {
    [$owner, $partner] = e1RevocationPartnerSetup();
    [$staffUser, $staffMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_CATALOG);
    $token = PartnerTeamAccess::mintStaffToken($staffUser, $staffMembership, 'veto-unsaved');

    $audit = Mockery::mock(GovernanceAuditService::class);
    $audit->shouldReceive('log')->once()->andReturn(new GovernanceAuditLog);
    $service = new PartnerTokenRevocationService(new PartnerTeamAuditWriter($audit));

    $thrown = e1RevocationCaptureServiceVeto(fn () => $service->revokeForMembership(
        $staffMembership,
        $owner,
        PartnerTokenRevocationService::CAUSE_SUSPENSION,
    ));

    expect($thrown)->toBeInstanceOf(ServiceUnavailableHttpException::class)
        ->and($thrown?->getStatusCode())->toBe(503)
        ->and($thrown?->getMessage())->toBe('The team governance audit entry could not be recorded.')
        ->and(DB::table('personal_access_tokens')->where('partner_membership_id', $staffMembership->id)->count())->toBe(1)
        ->and(DB::table('personal_access_tokens')->where('id', $token->accessToken->getKey())->exists())->toBeTrue()
        ->and(DB::table('governance_audit_logs')->where('action', PartnerTeamAuditActions::TOKENS_REVOKED)->count())->toBe(0);
});

it('revokes within a caller transaction and guards owner memberships with 409', function (): void {
    [$owner, $partner, $ownerMembership] = e1RevocationPartnerSetup();
    [$staffUser, $staffMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_CATALOG);
    [, $peerMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_BOOKING);
    $staffToken = PartnerTeamAccess::mintStaffToken($staffUser, $staffMembership, 'within-one');
    $staffTokenTwo = PartnerTeamAccess::mintStaffToken($staffUser, $staffMembership, 'within-two');
    $ownerToken = $owner->createToken('owner-token', ['*']);
    $peerToken = PartnerTeamAccess::mintStaffToken($peerMembership->user, $peerMembership, 'peer-token');
    $service = app(PartnerTokenRevocationService::class);

    $revoked = DB::transaction(fn (): int => $service->revokeWithinTransaction($staffMembership));

    expect($revoked)->toBe(2)
        ->and(DB::table('personal_access_tokens')->where('id', $staffToken->accessToken->getKey())->exists())->toBeFalse()
        ->and(DB::table('personal_access_tokens')->where('id', $staffTokenTwo->accessToken->getKey())->exists())->toBeFalse()
        ->and(DB::table('personal_access_tokens')->where('id', $ownerToken->accessToken->getKey())->exists())->toBeTrue()
        ->and(DB::table('personal_access_tokens')->where('id', $peerToken->accessToken->getKey())->exists())->toBeTrue()
        ->and(DB::table('governance_audit_logs')->where('action', PartnerTeamAuditActions::TOKENS_REVOKED)->count())->toBe(0);

    expect(fn () => $service->revokeWithinTransaction($ownerMembership))
        ->toThrow(ConflictHttpException::class, 'The primary partner owner membership cannot be modified or removed.');
    expect(DB::table('personal_access_tokens')->where('id', $ownerToken->accessToken->getKey())->exists())->toBeTrue();
});

it('blocks owner revocation with 409 and rejects invalid causes without mutating tokens or audit', function (): void {
    [$owner, $partner, $ownerMembership] = e1RevocationPartnerSetup();
    $ownerToken = $owner->createToken('owner-token', ['*']);
    [$staffUser, $staffMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_CATALOG);
    $staffToken = PartnerTeamAccess::mintStaffToken($staffUser, $staffMembership, 'staff-token');
    $service = app(PartnerTokenRevocationService::class);

    expect(fn () => $service->revokeForMembership(
        $ownerMembership,
        $owner,
        PartnerTokenRevocationService::CAUSE_REMOVAL,
    ))->toThrow(ConflictHttpException::class);
    expect(DB::table('personal_access_tokens')->where('id', $ownerToken->accessToken->getKey())->exists())->toBeTrue()
        ->and(DB::table('personal_access_tokens')->where('id', $staffToken->accessToken->getKey())->exists())->toBeTrue();

    $auditCountBefore = DB::table('governance_audit_logs')->count();

    expect(fn () => $service->revokeForMembership(
        $staffMembership,
        $owner,
        'invalid_cause',
    ))->toThrow(InvalidArgumentException::class);
    expect(DB::table('personal_access_tokens')->where('id', $staffToken->accessToken->getKey())->exists())->toBeTrue()
        ->and(DB::table('personal_access_tokens')->where('partner_membership_id', $staffMembership->id)->count())->toBe(1)
        ->and(DB::table('governance_audit_logs')->count())->toBe($auditCountBefore);
});

it('mints non-wildcard membership-bound staff tokens and refuses owner or suspended memberships', function (): void {
    [$owner, $partner, $ownerMembership] = e1RevocationPartnerSetup();
    [$staffUser, $staffMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_CATALOG);
    $service = app(PartnerTokenRevocationService::class);

    $newToken = $service->mintForMembership($staffUser, $staffMembership, 'custom-staff-token');

    expect($newToken->accessToken->name)->toBe('custom-staff-token')
        ->and($newToken->accessToken->abilities)->toBe(PartnerTeamAccess::abilitiesForRole(PartnerMembership::ROLE_CATALOG))
        ->and($newToken->accessToken->abilities)->not->toContain('*');

    $persisted = DB::table('personal_access_tokens')
        ->where('id', $newToken->accessToken->getKey())
        ->first();

    expect($persisted)->not->toBeNull()
        ->and((int) $persisted->partner_membership_id)->toBe((int) $staffMembership->id)
        ->and(json_decode((string) $persisted->abilities, true))->toBe(
            PartnerTeamAccess::abilitiesForRole(PartnerMembership::ROLE_CATALOG)
        );

    $countBefore = DB::table('personal_access_tokens')->count();

    expect(fn () => $service->mintForMembership($owner, $ownerMembership, 'owner-forbidden'))
        ->toThrow(InvalidArgumentException::class);

    [$suspendedUser, $suspendedMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_CATALOG, [
        'status' => PartnerMembership::STATUS_SUSPENDED,
        'suspended_at' => now(),
        'suspend_reason' => 'Suspended for mint test',
    ]);

    expect(fn () => $service->mintForMembership($suspendedUser, $suspendedMembership, 'suspended-forbidden'))
        ->toThrow(InvalidArgumentException::class);
    expect(DB::table('personal_access_tokens')->count())->toBe($countBefore);
});

it('resolves staff context for owner and staff and fails closed on revoked, suspended, or deactivated state', function (): void {
    [$owner, $partner, $ownerMembership] = e1RevocationPartnerSetup();
    $ownerToken = $owner->createToken('owner-token', ['*']);
    $owner->withAccessToken($ownerToken->accessToken);
    [$staffUser, $staffMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_CATALOG);
    $staffToken = PartnerTeamAccess::mintStaffToken($staffUser, $staffMembership, 'staff-token');
    $staffUser->withAccessToken($staffToken->accessToken);

    $ownerContext = PartnerTeamAccess::resolveStaffContext($owner);
    $staffContext = PartnerTeamAccess::resolveStaffContext($staffUser);

    expect($ownerContext)->toBeArray()
        ->and(array_keys($ownerContext))->toBe(['partner', 'membership', 'is_owner'])
        ->and($ownerContext['partner']->getKey())->toBe($partner->getKey())
        ->and($ownerContext['membership']->getKey())->toBe($ownerMembership->getKey())
        ->and($ownerContext['is_owner'])->toBeTrue()
        ->and($staffContext)->toBeArray()
        ->and(array_keys($staffContext))->toBe(['partner', 'membership', 'is_owner'])
        ->and($staffContext['partner']->getKey())->toBe($partner->getKey())
        ->and($staffContext['membership']->getKey())->toBe($staffMembership->getKey())
        ->and($staffContext['is_owner'])->toBeFalse();

    // Revoked token.
    [$revokedUser, , $revokedToken] = e1RevocationStaffWithToken($partner, PartnerMembership::ROLE_BOOKING);
    $revokedToken->accessToken->delete();
    expect(PartnerTeamAccess::resolveStaffContext($revokedUser))->toBeNull();

    // Suspended user.
    [$suspendedUser] = e1RevocationStaffWithToken($partner, PartnerMembership::ROLE_FINANCE);
    DB::table('users')->where('id', $suspendedUser->getKey())->update(['status' => 'suspended']);
    expect(PartnerTeamAccess::resolveStaffContext($suspendedUser))->toBeNull();

    // Suspended membership.
    [$memberUser, $memberMembership] = e1RevocationStaffWithToken($partner, PartnerMembership::ROLE_MARKETING);
    DB::table('partner_memberships')->where('id', $memberMembership->getKey())->update([
        'status' => PartnerMembership::STATUS_SUSPENDED,
        'suspended_at' => now(),
        'suspend_reason' => 'Context suspension test',
        'updated_at' => now(),
    ]);
    expect(PartnerTeamAccess::resolveStaffContext($memberUser))->toBeNull();

    // Deactivated partner.
    [, $deactivatedPartner] = e1RevocationPartnerSetup();
    [$deactivatedStaff] = e1RevocationStaffWithToken($deactivatedPartner, PartnerMembership::ROLE_CATALOG);
    DB::table('partners')->where('id', $deactivatedPartner->getKey())->update(['is_active' => false]);
    expect(PartnerTeamAccess::resolveStaffContext($deactivatedStaff))->toBeNull();
});

it('authorizes team routes across unauthenticated, concealed, ineligible, restricted-owner, and self-staff cases', function (): void {
    // 401 unauthenticated.
    $unauthenticated = e1RevocationCaptureHttpException(fn () => PartnerTeamAccess::authorizeTeamRoute(
        e1RevocationTeamRequest(null),
    ));
    expect($unauthenticated?->getStatusCode())->toBe(401);

    // 404 concealment: traveler, admin/non-partner, and partner-role user with no rows.
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    $travelerToken = $traveler->createToken('traveler-team', ['partner']);
    $traveler->withAccessToken($travelerToken->accessToken);
    expect(e1RevocationCaptureHttpException(fn () => PartnerTeamAccess::authorizeTeamRoute(
        e1RevocationTeamRequest($traveler),
    ))?->getStatusCode())->toBe(404);

    $admin = User::factory()->admin()->create(['status' => 'active']);
    $adminToken = $admin->createToken('admin-team', ['partner']);
    $admin->withAccessToken($adminToken->accessToken);
    expect(e1RevocationCaptureHttpException(fn () => PartnerTeamAccess::authorizeTeamRoute(
        e1RevocationTeamRequest($admin),
    ))?->getStatusCode())->toBe(404);

    $orphanPartnerUser = User::factory()->partner()->create(['status' => 'active']);
    $orphanToken = $orphanPartnerUser->createToken('orphan-team', ['partner']);
    $orphanPartnerUser->withAccessToken($orphanToken->accessToken);
    expect(e1RevocationCaptureHttpException(fn () => PartnerTeamAccess::authorizeTeamRoute(
        e1RevocationTeamRequest($orphanPartnerUser),
    ))?->getStatusCode())->toBe(404);

    // 403 suspended user, revoked token, suspended membership, and mismatched partner_id attribute.
    [$owner, $partner, $ownerMembership] = e1RevocationPartnerSetup();
    $ownerToken = $owner->createToken('owner-token', ['*']);
    $owner->withAccessToken($ownerToken->accessToken);

    [$suspendedUser] = e1RevocationPartnerSetup();
    $suspendedUserToken = $suspendedUser->createToken('suspended-owner', ['*']);
    $suspendedUser->withAccessToken($suspendedUserToken->accessToken);
    DB::table('users')->where('id', $suspendedUser->getKey())->update(['status' => 'suspended']);
    expect(e1RevocationCaptureHttpException(fn () => PartnerTeamAccess::authorizeTeamRoute(
        e1RevocationTeamRequest($suspendedUser),
    ))?->getStatusCode())->toBe(403);

    [$revokedOwner, $revokedPartner] = e1RevocationPartnerSetup();
    $revokedOwnerToken = $revokedOwner->createToken('revoked-owner', ['*']);
    $revokedOwner->withAccessToken($revokedOwnerToken->accessToken);
    $revokedOwnerToken->accessToken->delete();
    expect(e1RevocationCaptureHttpException(fn () => PartnerTeamAccess::authorizeTeamRoute(
        e1RevocationTeamRequest($revokedOwner),
    ))?->getStatusCode())->toBe(403);

    [, $suspendedMembership] = e1RevocationMember($revokedPartner, PartnerMembership::ROLE_CATALOG);
    $suspendedMemberUser = $suspendedMembership->user;
    $suspendedMemberToken = PartnerTeamAccess::mintStaffToken($suspendedMemberUser, $suspendedMembership, 'suspended-member');
    $suspendedMemberUser->withAccessToken($suspendedMemberToken->accessToken);
    DB::table('partner_memberships')->where('id', $suspendedMembership->getKey())->update([
        'status' => PartnerMembership::STATUS_SUSPENDED,
        'suspended_at' => now(),
        'suspend_reason' => 'Route suspension test',
        'updated_at' => now(),
    ]);
    expect(e1RevocationCaptureHttpException(fn () => PartnerTeamAccess::authorizeTeamRoute(
        e1RevocationTeamRequest($suspendedMemberUser, (int) $revokedPartner->getKey()),
    ))?->getStatusCode())->toBe(403);

    expect(e1RevocationCaptureHttpException(fn () => PartnerTeamAccess::authorizeTeamRoute(
        e1RevocationTeamRequest($owner, (int) $partner->getKey() + 999),
    ))?->getStatusCode())->toBe(403);

    // Restricted owner token denied with the owner-only message.
    $restrictedOwnerException = e1RevocationCaptureHttpException(function () use ($owner): void {
        $restricted = $owner->createToken('restricted-owner', ['partner', PartnerFinanceSupportAccess::FINANCE_READ]);
        $owner->withAccessToken($restricted->accessToken);

        PartnerTeamAccess::authorizeTeamRoute(e1RevocationTeamRequest($owner, (int) $owner->partner()->first()->getKey()));
    });
    expect($restrictedOwnerException?->getStatusCode())->toBe(403)
        ->and($restrictedOwnerException?->getMessage())->toBe('Team management requires an unrestricted partner owner credential.');

    // Unrestricted owner returns the context.
    $owner->withAccessToken($ownerToken->accessToken);
    $ownerContext = PartnerTeamAccess::authorizeTeamRoute(
        e1RevocationTeamRequest($owner, (int) $partner->getKey()),
    );
    expect($ownerContext)->toBeArray()
        ->and($ownerContext['partner']->getKey())->toBe($partner->getKey())
        ->and($ownerContext['membership']->getKey())->toBe($ownerMembership->getKey())
        ->and($ownerContext['is_owner'])->toBeTrue();

    // Staff self-access requires allowSelfStaff and exact target membership id.
    [$staffUser, $staffMembership, $staffToken] = e1RevocationStaffWithToken($partner, PartnerMembership::ROLE_CATALOG);
    [, $otherMembership] = e1RevocationMember($partner, PartnerMembership::ROLE_BOOKING);

    expect(e1RevocationCaptureHttpException(fn () => PartnerTeamAccess::authorizeTeamRoute(
        e1RevocationTeamRequest($staffUser, (int) $partner->getKey()),
        false,
        (int) $staffMembership->getKey(),
    ))?->getStatusCode())->toBe(403)
        ->and(e1RevocationCaptureHttpException(fn () => PartnerTeamAccess::authorizeTeamRoute(
            e1RevocationTeamRequest($staffUser, (int) $partner->getKey()),
            true,
            null,
        ))?->getStatusCode())->toBe(403)
        ->and(e1RevocationCaptureHttpException(fn () => PartnerTeamAccess::authorizeTeamRoute(
            e1RevocationTeamRequest($staffUser, (int) $partner->getKey()),
            true,
            (int) $otherMembership->getKey(),
        ))?->getStatusCode())->toBe(403);

    $staffContext = PartnerTeamAccess::authorizeTeamRoute(
        e1RevocationTeamRequest($staffUser, (int) $partner->getKey()),
        true,
        (int) $staffMembership->getKey(),
    );
    expect($staffContext)->toBeArray()
        ->and($staffContext['partner']->getKey())->toBe($partner->getKey())
        ->and($staffContext['membership']->getKey())->toBe($staffMembership->getKey())
        ->and($staffContext['is_owner'])->toBeFalse();
});

it('enforces booking partner isolation and frozen role capability boundaries', function (): void {
    [$ownerA, $partnerA] = e1RevocationPartnerSetup();
    [$ownerB, $partnerB] = e1RevocationPartnerSetup();
    $tourA = e1RevocationTour($partnerA);
    $tourB = e1RevocationTour($partnerB);
    $ownBookingA = e1RevocationBooking($tourA, $partnerA->id);
    $otherBookingB = e1RevocationBooking($tourB, $partnerB->id);
    $postTransferBooking = e1RevocationBooking($tourB, $partnerA->id);

    $ownerAToken = $ownerA->createToken('owner-a', ['*']);
    $ownerA->withAccessToken($ownerAToken->accessToken);

    expect(PartnerTeamAccess::canAccessBookingForPartner($ownerA, $ownBookingA, PartnerTeamAccess::BOOKINGS_WRITE))->toBeTrue()
        ->and(PartnerTeamAccess::canAccessBookingForPartner($ownerA, $otherBookingB, PartnerTeamAccess::BOOKINGS_WRITE))->toBeFalse()
        ->and(PartnerTeamAccess::canAccessBookingForPartner($ownerA, $postTransferBooking, PartnerTeamAccess::BOOKINGS_WRITE))->toBeTrue();

    $ownerBToken = $ownerB->createToken('owner-b', ['*']);
    $ownerB->withAccessToken($ownerBToken->accessToken);

    expect(PartnerTeamAccess::canAccessBookingForPartner($ownerB, $otherBookingB, PartnerTeamAccess::BOOKINGS_WRITE))->toBeTrue()
        ->and(PartnerTeamAccess::canAccessBookingForPartner($ownerB, $ownBookingA, PartnerTeamAccess::BOOKINGS_WRITE))->toBeFalse()
        ->and(PartnerTeamAccess::canAccessBookingForPartner($ownerB, $postTransferBooking, PartnerTeamAccess::BOOKINGS_WRITE))->toBeFalse();

    [$financeUser] = e1RevocationStaffWithToken($partnerA, PartnerMembership::ROLE_FINANCE);
    expect(PartnerTeamAccess::canAccessBookingForPartner($financeUser, $ownBookingA, PartnerReadAccess::DETAIL))->toBeFalse();

    [$bookingUser] = e1RevocationStaffWithToken($partnerA, PartnerMembership::ROLE_BOOKING);
    expect(PartnerTeamAccess::canAccessBookingForPartner($bookingUser, $ownBookingA, PartnerReadAccess::DETAIL))->toBeTrue()
        ->and(PartnerTeamAccess::canAccessBookingForPartner($bookingUser, $ownBookingA, PartnerFinanceSupportAccess::SUPPORT_CREATE))->toBeTrue()
        ->and(PartnerTeamAccess::canAccessBookingForPartner($bookingUser, $otherBookingB, PartnerReadAccess::DETAIL))->toBeFalse();

    [$readOnlyUser] = e1RevocationStaffWithToken($partnerA, PartnerMembership::ROLE_READ_ONLY);
    expect(PartnerTeamAccess::canAccessBookingForPartner($readOnlyUser, $ownBookingA, PartnerTeamAccess::BOOKINGS_WRITE))->toBeFalse()
        ->and(PartnerTeamAccess::canAccessBookingForPartner($readOnlyUser, $ownBookingA, PartnerReadAccess::DETAIL))->toBeTrue();
});
