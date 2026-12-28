<?php

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerInvitation;
use App\Domains\Partner\Models\PartnerMemberInvitation;
use App\Domains\Partner\Models\PartnerMembership;
use App\Domains\Partner\Support\PartnerTeamAuditActions;
use App\Domains\Partner\Support\PartnerTeamAuditWriter;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

uses(RefreshDatabase::class);

if (! function_exists('e1AuditPartnerSetup')) {
    function e1AuditPartnerSetup(): array
    {
        $owner = User::factory()->partner()->create(['status' => 'active']);
        $partner = Partner::create([
            'user_id' => $owner->id,
            'role' => 'partner',
            'onboarding_status' => 'approved',
            'is_active' => true,
        ]);
        $ownerMembership = PartnerMembership::create([
            'partner_id' => $partner->id,
            'user_id' => $owner->id,
            'role' => PartnerMembership::ROLE_OWNER,
            'status' => PartnerMembership::STATUS_ACTIVE,
        ]);

        return [$owner, $partner, $ownerMembership];
    }
}

if (! function_exists('e1AuditDelegatedMember')) {
    function e1AuditDelegatedMember(Partner $partner, string $role): array
    {
        $user = User::factory()->partner()->create(['status' => 'active']);
        $membership = PartnerMembership::create([
            'partner_id' => $partner->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => PartnerMembership::STATUS_ACTIVE,
        ]);

        return [$user, $membership];
    }
}

if (! function_exists('e1AuditInvitation')) {
    function e1AuditInvitation(Partner $partner, User $inviter, array $overrides = []): PartnerMemberInvitation
    {
        return PartnerMemberInvitation::create(array_merge([
            'partner_id' => $partner->id,
            'inviter_user_id' => $inviter->id,
            'email' => 'e1-audit-' . Str::lower(Str::random(10)) . '@example.test',
            'proposed_role' => PartnerMembership::ROLE_CATALOG,
            'token_hash' => hash('sha256', Str::random(32)),
            'status' => PartnerMemberInvitation::STATUS_PENDING,
            'expires_at' => now()->addDays(7),
        ], $overrides));
    }
}

if (! function_exists('e1AuditCaptureVeto')) {
    function e1AuditCaptureVeto(callable $callback): ?ServiceUnavailableHttpException
    {
        try {
            $callback();
        } catch (ServiceUnavailableHttpException $e) {
            return $e;
        }

        return null;
    }
}

if (! function_exists('e1AuditKeysRecursive')) {
    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<string>
     */
    function e1AuditKeysRecursive(array $payload): array
    {
        $keys = [];
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $keys[] = strtolower($key);
            }
            if (is_array($value)) {
                $keys = array_merge($keys, e1AuditKeysRecursive($value));
            }
        }

        return $keys;
    }
}

it('registers membership and member_invitation morph aliases without repointing existing aliases', function (): void {
    expect(Relation::getMorphedModel('membership'))->toBe(PartnerMembership::class)
        ->and(Relation::getMorphedModel('member_invitation'))->toBe(PartnerMemberInvitation::class)
        ->and((new PartnerMembership)->getMorphClass())->toBe('membership')
        ->and((new PartnerMemberInvitation)->getMorphClass())->toBe('member_invitation')
        ->and(Relation::getMorphedModel('invitation'))->toBe(PartnerInvitation::class)
        ->and(Relation::getMorphedModel('booking_support_request'))->toBe(BookingSupportRequest::class)
        ->and(strlen('membership'))->toBeLessThanOrEqual(PartnerTeamAuditActions::MAX_ACTOR_TYPE_LENGTH)
        ->and(strlen('member_invitation'))->toBeLessThanOrEqual(PartnerTeamAuditActions::MAX_ACTOR_TYPE_LENGTH);
});

it('defines the eleven-action partner team audit catalog within column limits', function (): void {
    $expectedLengths = [
        'partner.member.invited' => 22,
        'partner.member.reinvited' => 24,
        'partner.member.invite_cancelled' => 31,
        'partner.member.invite_expired' => 29,
        'partner.member.invite_accepted' => 30,
        'partner.member.role_changed' => 27,
        'partner.member.suspended' => 24,
        'partner.member.reactivated' => 26,
        'partner.member.removed' => 22,
        'partner.member.tokens_revoked' => 29,
        'partner.member.owner_backfill' => 29,
    ];

    expect(PartnerTeamAuditActions::ALL)->toHaveCount(11)
        ->and(array_values(array_unique(PartnerTeamAuditActions::ALL)))->toBe(PartnerTeamAuditActions::ALL)
        ->and(PartnerTeamAuditActions::ALL)->toBe(array_keys($expectedLengths))
        ->and(PartnerTeamAuditActions::MAX_ACTION_LENGTH)->toBe(40)
        ->and(PartnerTeamAuditActions::MAX_ACTOR_TYPE_LENGTH)->toBe(20)
        ->and(PartnerTeamAuditActions::MAX_TARGET_TYPE_LENGTH)->toBe(60);

    foreach (PartnerTeamAuditActions::ALL as $action) {
        expect(strlen($action))->toBe($expectedLengths[$action])
            ->and(strlen($action))->toBeLessThanOrEqual(PartnerTeamAuditActions::MAX_ACTION_LENGTH)
            ->and(PartnerTeamAuditActions::isValid($action))->toBeTrue();
    }

    expect(PartnerTeamAuditActions::isValid('partner.member.unknown'))->toBeFalse()
        ->and(PartnerTeamAuditActions::isValid(str_repeat('a', 41)))->toBeFalse()
        ->and(PartnerTeamAuditActions::isValid(''))->toBeFalse()
        ->and(PartnerTeamAuditActions::isValid(PartnerTeamAuditActions::INVITED . ' '))->toBeFalse();
});

it('persists every partner team audit action through actor and system writer paths', function (): void {
    [$owner, $partner] = e1AuditPartnerSetup();
    [, $membership] = e1AuditDelegatedMember($partner, PartnerMembership::ROLE_CATALOG);
    $invitation = e1AuditInvitation($partner, $owner);
    $writer = app(PartnerTeamAuditWriter::class);
    $invitationActions = [
        PartnerTeamAuditActions::INVITED,
        PartnerTeamAuditActions::REINVITED,
        PartnerTeamAuditActions::INVITE_CANCELLED,
        PartnerTeamAuditActions::INVITE_EXPIRED,
    ];

    foreach (PartnerTeamAuditActions::ALL as $action) {
        $target = in_array($action, $invitationActions, true) ? $invitation : $membership;

        $actorEntry = $writer->recordForActor($owner, $action, $target);
        $systemEntry = $writer->recordForSystem($action, $target);

        expect($actorEntry->exists)->toBeTrue()
            ->and($systemEntry->exists)->toBeTrue()
            ->and($actorEntry->action)->toBe($action)
            ->and($systemEntry->action)->toBe($action)
            ->and($actorEntry->actor_type)->toBe('admin')
            ->and($systemEntry->actor_type)->toBe('system')
            ->and($actorEntry->target_type)->toBe($target->getMorphClass())
            ->and($systemEntry->target_type)->toBe($target->getMorphClass());
    }

    $rows = DB::table('governance_audit_logs')
        ->whereIn('action', PartnerTeamAuditActions::ALL)
        ->get();

    expect($rows)->toHaveCount(22);

    foreach ($rows as $row) {
        expect(strlen((string) $row->actor_type))->toBeLessThanOrEqual(PartnerTeamAuditActions::MAX_ACTOR_TYPE_LENGTH)
            ->and(strlen((string) $row->target_type))->toBeLessThanOrEqual(PartnerTeamAuditActions::MAX_TARGET_TYPE_LENGTH)
            ->and($row->actor_type)->toBeIn(['admin', 'system'])
            ->and($row->target_type)->toBeIn(['membership', 'member_invitation'])
            ->and(strlen((string) $row->action))->toBeLessThanOrEqual(PartnerTeamAuditActions::MAX_ACTION_LENGTH);
    }
});

it('rejects unknown and overlong audit actions without writing rows', function (): void {
    [$owner, $partner] = e1AuditPartnerSetup();
    [, $membership] = e1AuditDelegatedMember($partner, PartnerMembership::ROLE_CATALOG);
    $invitation = e1AuditInvitation($partner, $owner);
    $writer = app(PartnerTeamAuditWriter::class);
    $before = DB::table('governance_audit_logs')->count();

    foreach (['partner.member.unknown', str_repeat('a', 41), ''] as $invalid) {
        expect(fn () => $writer->recordForActor($owner, $invalid, $membership))
            ->toThrow(InvalidArgumentException::class);
        expect(fn () => $writer->recordForSystem($invalid, $invitation))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(DB::table('governance_audit_logs')->count())->toBe($before);
});

it('rolls back a membership mutation when the audit write throws', function (): void {
    [$owner, $partner] = e1AuditPartnerSetup();
    [, $membership] = e1AuditDelegatedMember($partner, PartnerMembership::ROLE_CATALOG);

    $audit = Mockery::mock(GovernanceAuditService::class);
    $audit->shouldReceive('log')->once()->andThrow(new RuntimeException('Audit unavailable'));
    $writer = new PartnerTeamAuditWriter($audit);

    $thrown = e1AuditCaptureVeto(fn () => $writer->withAuditedMutation(
        function () use ($membership): PartnerMembership {
            $membership->role = PartnerMembership::ROLE_BOOKING;
            $membership->save();

            return $membership;
        },
        fn (PartnerMembership $updated): GovernanceAuditLog => $writer->recordForActor(
            $owner,
            PartnerTeamAuditActions::ROLE_CHANGED,
            $updated,
            before: ['role' => PartnerMembership::ROLE_CATALOG],
            after: ['role' => PartnerMembership::ROLE_BOOKING],
        ),
    ));

    expect($thrown)->toBeInstanceOf(ServiceUnavailableHttpException::class)
        ->and($thrown?->getStatusCode())->toBe(503)
        ->and($thrown?->getMessage())->toBe('The team governance audit entry could not be recorded.');

    $row = DB::table('partner_memberships')->where('id', $membership->getKey())->first();
    expect($row)->not->toBeNull()
        ->and($row->role)->toBe(PartnerMembership::ROLE_CATALOG)
        ->and($row->status)->toBe(PartnerMembership::STATUS_ACTIVE)
        ->and(DB::table('governance_audit_logs')->count())->toBe(0);
});

it('rolls back a membership mutation when the audit writer returns an unsaved entry', function (): void {
    [$owner, $partner] = e1AuditPartnerSetup();
    [, $membership] = e1AuditDelegatedMember($partner, PartnerMembership::ROLE_CATALOG);

    $audit = Mockery::mock(GovernanceAuditService::class);
    $audit->shouldReceive('log')->once()->andReturn(new GovernanceAuditLog);
    $writer = new PartnerTeamAuditWriter($audit);

    $thrown = e1AuditCaptureVeto(fn () => $writer->withAuditedMutation(
        function () use ($membership): PartnerMembership {
            $membership->status = PartnerMembership::STATUS_SUSPENDED;
            $membership->suspended_at = now();
            $membership->suspend_reason = 'test suspension';
            $membership->save();

            return $membership;
        },
        fn (PartnerMembership $updated): GovernanceAuditLog => $writer->recordForActor(
            $owner,
            PartnerTeamAuditActions::SUSPENDED,
            $updated,
        ),
    ));

    expect($thrown)->toBeInstanceOf(ServiceUnavailableHttpException::class)
        ->and($thrown?->getStatusCode())->toBe(503)
        ->and($thrown?->getMessage())->toBe('The team governance audit entry could not be recorded.');

    $row = DB::table('partner_memberships')->where('id', $membership->getKey())->first();
    expect($row)->not->toBeNull()
        ->and($row->role)->toBe(PartnerMembership::ROLE_CATALOG)
        ->and($row->status)->toBe(PartnerMembership::STATUS_ACTIVE)
        ->and($row->suspended_at)->toBeNull()
        ->and($row->suspend_reason)->toBeNull()
        ->and(DB::table('governance_audit_logs')->count())->toBe(0);
});

it('rolls back an invitation cancellation when the audit write throws', function (): void {
    [$owner, $partner] = e1AuditPartnerSetup();
    $invitation = e1AuditInvitation($partner, $owner);

    $audit = Mockery::mock(GovernanceAuditService::class);
    $audit->shouldReceive('log')->once()->andThrow(new RuntimeException('Audit unavailable'));
    $writer = new PartnerTeamAuditWriter($audit);

    $thrown = e1AuditCaptureVeto(fn () => $writer->withAuditedMutation(
        function () use ($invitation, $owner): PartnerMemberInvitation {
            $invitation->status = PartnerMemberInvitation::STATUS_CANCELLED;
            $invitation->cancelled_at = now();
            $invitation->cancelled_by_user_id = $owner->id;
            $invitation->save();

            return $invitation;
        },
        fn (PartnerMemberInvitation $updated): GovernanceAuditLog => $writer->recordForActor(
            $owner,
            PartnerTeamAuditActions::INVITE_CANCELLED,
            $updated,
            before: ['status' => PartnerMemberInvitation::STATUS_PENDING],
            after: ['status' => PartnerMemberInvitation::STATUS_CANCELLED],
        ),
    ));

    expect($thrown)->toBeInstanceOf(ServiceUnavailableHttpException::class)
        ->and($thrown?->getStatusCode())->toBe(503)
        ->and($thrown?->getMessage())->toBe('The team governance audit entry could not be recorded.');

    $row = DB::table('partner_member_invitations')->where('id', $invitation->getKey())->first();
    expect($row)->not->toBeNull()
        ->and($row->status)->toBe(PartnerMemberInvitation::STATUS_PENDING)
        ->and($row->cancelled_at)->toBeNull()
        ->and($row->cancelled_by_user_id)->toBeNull()
        ->and(DB::table('governance_audit_logs')->count())->toBe(0);
});

it('commits a membership mutation and audit row together on the happy path', function (): void {
    [$owner, $partner] = e1AuditPartnerSetup();
    [, $membership] = e1AuditDelegatedMember($partner, PartnerMembership::ROLE_CATALOG);
    $writer = app(PartnerTeamAuditWriter::class);

    $result = $writer->withAuditedMutation(
        function () use ($membership): PartnerMembership {
            $membership->role = PartnerMembership::ROLE_BOOKING;
            $membership->save();

            return $membership;
        },
        fn (PartnerMembership $updated): GovernanceAuditLog => $writer->recordForActor(
            $owner,
            PartnerTeamAuditActions::ROLE_CHANGED,
            $updated,
            before: ['role' => PartnerMembership::ROLE_CATALOG],
            after: ['role' => PartnerMembership::ROLE_BOOKING],
            metadata: [
                'partner_id' => (int) $updated->partner_id,
                'membership_id' => (int) $updated->getKey(),
                'tokens_revoked' => 0,
            ],
        ),
    );

    expect($result)->toBeInstanceOf(PartnerMembership::class)
        ->and(DB::table('partner_memberships')->where('id', $membership->getKey())->value('role'))
        ->toBe(PartnerMembership::ROLE_BOOKING);

    $rows = DB::table('governance_audit_logs')
        ->where('action', PartnerTeamAuditActions::ROLE_CHANGED)
        ->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->target_type)->toBe('membership')
        ->and((int) $rows->first()->target_id)->toBe((int) $membership->getKey());
});

it('redacts every forbidden key recursively from persisted audit payloads', function (): void {
    [$owner, $partner] = e1AuditPartnerSetup();
    [, $membership] = e1AuditDelegatedMember($partner, PartnerMembership::ROLE_CATALOG);
    $writer = app(PartnerTeamAuditWriter::class);

    expect(PartnerTeamAuditWriter::FORBIDDEN_KEYS)->toBe([
        'token',
        'plain_text_token',
        'plaintext_token',
        'accept_url',
        'token_hash',
        'password',
        'password_hash',
        'suspend_reason',
        'email',
        'user_email',
        'secret',
        'authorization',
        'cookie',
    ]);

    $forbiddenVariants = array_merge(PartnerTeamAuditWriter::FORBIDDEN_KEYS, [
        'TOKEN_HASH',
        'Suspend_Reason',
        'Email',
        'Authorization',
    ]);

    $buildPayload = function (string $prefix) use ($forbiddenVariants): array {
        $payload = [
            'safe_field' => $prefix . '-safe-value',
            'nested' => [
                'safe_nested' => $prefix . '-nested-safe',
            ],
        ];

        foreach ($forbiddenVariants as $key) {
            $sentinel = 'SECRET-SENTINEL-VALUE-9f3a-' . $prefix . '-' . strtoupper(str_replace('_', '-', $key));
            $payload[$key] = $sentinel;
            $payload['nested'][$key] = $sentinel;
        }

        return $payload;
    };

    $before = $buildPayload('before');
    $after = $buildPayload('after');
    $metadata = $buildPayload('meta');

    $actorEntry = $writer->recordForActor(
        $owner,
        PartnerTeamAuditActions::ROLE_CHANGED,
        $membership,
        before: $before,
        after: $after,
        metadata: $metadata,
    );
    $systemEntry = $writer->recordForSystem(
        PartnerTeamAuditActions::OWNER_BACKFILL,
        $membership,
        before: $before,
        after: $after,
        metadata: $metadata,
    );

    foreach ([$actorEntry->getKey(), $systemEntry->getKey()] as $auditId) {
        $row = DB::table('governance_audit_logs')->where('id', $auditId)->first();
        expect($row)->not->toBeNull();

        foreach (['before_state', 'after_state', 'metadata'] as $column) {
            $prefix = match ($column) {
                'before_state' => 'before',
                'after_state' => 'after',
                default => 'meta',
            };
            $raw = (string) $row->{$column};
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            expect($decoded)->toBeArray()
                ->and(array_intersect(e1AuditKeysRecursive($decoded), PartnerTeamAuditWriter::FORBIDDEN_KEYS))->toBe([])
                ->and($raw)->not->toContain('SECRET-SENTINEL-VALUE-9f3a')
                ->and($decoded['safe_field'] ?? null)->toBe($prefix . '-safe-value')
                ->and($decoded['nested']['safe_nested'] ?? null)->toBe($prefix . '-nested-safe');
        }
    }
});

it('builds redacted membership and invitation snapshots', function (): void {
    [$owner, $partner] = e1AuditPartnerSetup();
    [, $membership] = e1AuditDelegatedMember($partner, PartnerMembership::ROLE_CATALOG);
    $membership->forceFill([
        'status' => PartnerMembership::STATUS_SUSPENDED,
        'suspended_at' => now(),
        'suspend_reason' => 'private revocation detail',
    ])->save();

    $invitation = e1AuditInvitation($partner, $owner, [
        'email' => 'hidden-person@example.test',
        'token_hash' => hash('sha256', 'hidden-token-hash'),
    ]);
    $invitation->forceFill(['resend_count' => 3])->save();

    $writer = app(PartnerTeamAuditWriter::class);
    $membershipSnapshot = $writer->membershipSnapshot($membership->fresh());
    $invitationSnapshot = $writer->invitationSnapshot($invitation->fresh());

    expect($membershipSnapshot)->toBe([
        'role' => PartnerMembership::ROLE_CATALOG,
        'status' => PartnerMembership::STATUS_SUSPENDED,
    ])->and(array_keys($membershipSnapshot))->not->toContain('suspend_reason');

    expect($invitationSnapshot)->toBe([
        'status' => PartnerMemberInvitation::STATUS_PENDING,
        'proposed_role' => PartnerMembership::ROLE_CATALOG,
        'resend_count' => 3,
    ])->and(array_keys($invitationSnapshot))->not->toContain('token_hash')
        ->and(array_keys($invitationSnapshot))->not->toContain('email');
});
