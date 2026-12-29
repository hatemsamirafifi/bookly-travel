<?php

namespace App\Domains\Partner\Services;

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Partner\Exceptions\TeamApiException;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerMemberInvitation;
use App\Domains\Partner\Models\PartnerMembership;
use App\Domains\Partner\Support\PartnerTeamAccess;
use App\Domains\Partner\Support\PartnerTeamAuditActions;
use App\Domains\Partner\Support\PartnerTeamAuditWriter;
use App\Domains\Partner\Support\PartnerTokenRevocationService;
use App\Mail\PartnerTeamInvitationMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Core service for Spec 031 Phase E1 team & invitation REST APIs.
 *
 * Enforces tenant-scoped row locking, OC-E1-01 strict role-conflict guards,
 * OC-E1-04 team/pending caps, CSPRNG SHA-256-only invitation tokens,
 * idempotent invite creation, fail-closed audit-veto atomicity, and
 * immediate Sanctum token revocation on role change, suspension, or removal.
 */
final class PartnerTeamService
{
    public function __construct(
        private readonly PartnerTeamAuditWriter $auditWriter,
        private readonly PartnerTokenRevocationService $tokenRevocation,
    ) {}

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{cursor: string|null, next_cursor: string|null, limit: int}}
     */
    public function listMembers(Partner $partner, ?string $cursor, int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));

        $query = PartnerMembership::query()
            ->where('partner_id', (int) $partner->getKey())
            ->with('user:id,name,email')
            ->orderBy('id', 'asc');

        if ($cursor !== null && $cursor !== '') {
            $decoded = $this->decodeCursor($cursor, 'members', (int) $partner->getKey());
            $query->where('id', '>', (int) $decoded['id']);
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $data = $rows->take($limit)->values();

        $nextCursor = null;
        if ($hasMore) {
            /** @var PartnerMembership $last */
            $last = $data->last();
            $nextCursor = $this->encodeCursor('members', (int) $partner->getKey(), ['id' => (int) $last->getKey()]);
        }

        return [
            'data' => $data->map(fn (PartnerMembership $member): array => $this->serializeMember($member))->all(),
            'meta' => [
                'cursor' => $cursor,
                'next_cursor' => $nextCursor,
                'limit' => $limit,
            ],
        ];
    }

    public function updateMemberRole(Partner $partner, User $actor, int $membershipId, string $newRole): PartnerMembership
    {
        return DB::transaction(function () use ($partner, $actor, $membershipId, $newRole): PartnerMembership {
            $this->lockPartner($partner);
            $membership = $this->lockMember($partner, $membershipId);
            $this->assertMutableMember($membership);

            if ($membership->role === $newRole) {
                return $membership->load('user:id,name,email');
            }

            $oldRole = $membership->role;

            /** @var PartnerMembership $updated */
            $updated = $this->auditWriter->withAuditedMutation(
                function () use ($membership, $newRole): array {
                    $membership->role = $newRole;
                    $membership->save();

                    $tokensRevoked = $this->tokenRevocation->revokeWithinTransaction($membership);

                    return [
                        'membership' => $membership,
                        'tokens_revoked' => $tokensRevoked,
                    ];
                },
                function (mixed $result) use ($partner, $actor, $oldRole, $newRole): GovernanceAuditLog {
                    /** @var PartnerMembership $target */
                    $target = $result['membership'];

                    return $this->auditWriter->recordForActor(
                        $actor,
                        PartnerTeamAuditActions::ROLE_CHANGED,
                        $target,
                        before: ['role' => $oldRole],
                        after: ['role' => $newRole],
                        metadata: [
                            'partner_id' => (int) $partner->getKey(),
                            'membership_id' => (int) $target->getKey(),
                            'tokens_revoked' => (int) $result['tokens_revoked'],
                        ],
                    );
                },
            )['membership'];

            return $updated->fresh('user:id,name,email');
        });
    }

    public function suspendMember(Partner $partner, User $actor, int $membershipId, string $reason): PartnerMembership
    {
        return DB::transaction(function () use ($partner, $actor, $membershipId, $reason): PartnerMembership {
            $this->lockPartner($partner);
            $membership = $this->lockMember($partner, $membershipId);
            $this->assertMutableMember($membership);

            if ($membership->status === PartnerMembership::STATUS_SUSPENDED) {
                return $membership->load('user:id,name,email');
            }

            /** @var PartnerMembership $updated */
            $updated = $this->auditWriter->withAuditedMutation(
                function () use ($membership, $reason): array {
                    $membership->status = PartnerMembership::STATUS_SUSPENDED;
                    $membership->suspended_at = now();
                    $membership->suspend_reason = $reason;
                    $membership->save();

                    $tokensRevoked = $this->tokenRevocation->revokeWithinTransaction($membership);

                    return [
                        'membership' => $membership,
                        'tokens_revoked' => $tokensRevoked,
                    ];
                },
                function (mixed $result) use ($partner, $actor): GovernanceAuditLog {
                    /** @var PartnerMembership $target */
                    $target = $result['membership'];

                    return $this->auditWriter->recordForActor(
                        $actor,
                        PartnerTeamAuditActions::SUSPENDED,
                        $target,
                        before: ['status' => PartnerMembership::STATUS_ACTIVE],
                        after: ['status' => PartnerMembership::STATUS_SUSPENDED],
                        metadata: [
                            'partner_id' => (int) $partner->getKey(),
                            'membership_id' => (int) $target->getKey(),
                            'tokens_revoked' => (int) $result['tokens_revoked'],
                            'reason_code' => 'owner_suspended',
                        ],
                    );
                },
            )['membership'];

            return $updated->fresh('user:id,name,email');
        });
    }

    public function reactivateMember(Partner $partner, User $actor, int $membershipId): PartnerMembership
    {
        return DB::transaction(function () use ($partner, $actor, $membershipId): PartnerMembership {
            $this->lockPartner($partner);
            $membership = $this->lockMember($partner, $membershipId);
            $this->assertMutableMember($membership);

            if ($membership->status === PartnerMembership::STATUS_ACTIVE) {
                return $membership->load('user:id,name,email');
            }

            $this->assertActiveStaffCapacity($partner);

            /** @var PartnerMembership $updated */
            $updated = $this->auditWriter->withAuditedMutation(
                function () use ($membership): PartnerMembership {
                    $membership->status = PartnerMembership::STATUS_ACTIVE;
                    $membership->suspended_at = null;
                    $membership->suspend_reason = null;
                    $membership->save();

                    return $membership;
                },
                function (mixed $target) use ($partner, $actor): GovernanceAuditLog {
                    /** @var PartnerMembership $target */
                    return $this->auditWriter->recordForActor(
                        $actor,
                        PartnerTeamAuditActions::REACTIVATED,
                        $target,
                        before: ['status' => PartnerMembership::STATUS_SUSPENDED],
                        after: ['status' => PartnerMembership::STATUS_ACTIVE],
                        metadata: [
                            'partner_id' => (int) $partner->getKey(),
                            'membership_id' => (int) $target->getKey(),
                        ],
                    );
                },
            );

            return $updated->fresh('user:id,name,email');
        });
    }

    /**
     * @return array{removed: true, tokens_revoked: int}
     */
    public function removeMember(Partner $partner, User $actor, int $membershipId, bool $isSelf = false): array
    {
        return DB::transaction(function () use ($partner, $actor, $membershipId, $isSelf): array {
            $this->lockPartner($partner);
            $membership = $this->lockMember($partner, $membershipId);
            $this->assertMutableMember($membership);

            $before = $this->auditWriter->membershipSnapshot($membership);
            $targetId = (int) $membership->getKey();
            $auditTarget = clone $membership;

            /** @var array{removed: true, tokens_revoked: int} $result */
            $result = $this->auditWriter->withAuditedMutation(
                function () use ($membership, $targetId): array {
                    $tokensRevoked = $this->tokenRevocation->revokeWithinTransaction($membership);

                    // Clear RESTRICT FK pointer on terminal accepted invitations before deleting
                    // the membership row; immutable linkage remains preserved in governance_audit_logs.
                    DB::table('partner_member_invitations')
                        ->where('accepted_membership_id', $targetId)
                        ->update(['accepted_membership_id' => null]);

                    $membership->delete();

                    return [
                        'removed' => true,
                        'tokens_revoked' => $tokensRevoked,
                    ];
                },
                function (mixed $outcome) use ($partner, $actor, $auditTarget, $before, $targetId, $isSelf): GovernanceAuditLog {
                    return $this->auditWriter->recordForActor(
                        $actor,
                        PartnerTeamAuditActions::REMOVED,
                        $auditTarget,
                        before: $before,
                        after: null,
                        metadata: [
                            'partner_id' => (int) $partner->getKey(),
                            'membership_id' => $targetId,
                            'tokens_revoked' => (int) $outcome['tokens_revoked'],
                            'reason_code' => $isSelf ? 'self_removed' : 'owner_removed',
                        ],
                    );
                },
            );

            return $result;
        });
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{cursor: string|null, next_cursor: string|null, limit: int}}
     */
    public function listInvitations(Partner $partner, ?string $cursor, int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));

        $query = PartnerMemberInvitation::query()
            ->where('partner_id', (int) $partner->getKey())
            ->selectRaw("partner_member_invitations.*, CASE WHEN status = 'pending' THEN 0 ELSE 1 END AS status_rank")
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END ASC")
            ->orderBy('id', 'desc');

        if ($cursor !== null && $cursor !== '') {
            $decoded = $this->decodeCursor($cursor, 'invitations', (int) $partner->getKey());
            $cursorRank = (int) $decoded['rank'];
            $cursorId = (int) $decoded['id'];

            $query->where(function ($q) use ($cursorRank, $cursorId): void {
                $q->whereRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END > ?", [$cursorRank])
                    ->orWhere(function ($q2) use ($cursorRank, $cursorId): void {
                        $q2->whereRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END = ?", [$cursorRank])
                            ->where('id', '<', $cursorId);
                    });
            });
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $data = $rows->take($limit)->values();

        $nextCursor = null;
        if ($hasMore) {
            /** @var PartnerMemberInvitation $last */
            $last = $data->last();
            $nextCursor = $this->encodeCursor('invitations', (int) $partner->getKey(), [
                'rank' => $last->status === PartnerMemberInvitation::STATUS_PENDING ? 0 : 1,
                'id' => (int) $last->getKey(),
            ]);
        }

        return [
            'data' => $data->map(fn (PartnerMemberInvitation $invitation): array => $this->serializeInvitation($invitation))->all(),
            'meta' => [
                'cursor' => $cursor,
                'next_cursor' => $nextCursor,
                'limit' => $limit,
            ],
        ];
    }

    /**
     * @return array{invitation: PartnerMemberInvitation, created: bool, accept_url: string|null}
     */
    public function createInvitation(
        Partner $partner,
        User $actor,
        string $idempotencyKey,
        string $email,
        string $role,
        int $expiresInDays = PartnerMemberInvitation::DEFAULT_EXPIRY_DAYS,
        ?string $locale = null,
    ): array {
        $normalizedEmail = strtolower(trim($email));
        $mailLocale = $this->resolveLocale($locale ?? $actor->locale ?? 'en');
        $fingerprint = hash('sha256', json_encode([
            'email' => $normalizedEmail,
            'role' => $role,
            'expires_in_days' => $expiresInDays,
        ], JSON_THROW_ON_ERROR));

        $cacheKey = $this->inviteIdempotencyCacheKey($partner, $actor, $idempotencyKey);
        $replay = $this->resolveIdempotencyReplay($cacheKey, $partner, $fingerprint);
        if ($replay !== null) {
            return $replay;
        }

        // Lazily expire any past-due pending row for the same (partner, email) before creating.
        $stale = PartnerMemberInvitation::query()
            ->where('partner_id', (int) $partner->getKey())
            ->whereRaw('lower(email) = ?', [$normalizedEmail])
            ->where('status', PartnerMemberInvitation::STATUS_PENDING)
            ->first();
        if ($stale instanceof PartnerMemberInvitation) {
            $this->expireIfPastDue($stale);
        }

        $wroteCacheKey = false;

        try {
            /** @var array{invitation: PartnerMemberInvitation, created: bool, accept_url: string|null} $result */
            $result = DB::transaction(function () use (
                $partner,
                $actor,
                $normalizedEmail,
                $role,
                $expiresInDays,
                $mailLocale,
                $cacheKey,
                $fingerprint,
                &$wroteCacheKey,
            ): array {
                $this->lockPartner($partner);

                // Re-check idempotency replay while holding the partner row lock so
                // concurrent same-key submissions cannot race past the pre-lock check.
                $replay = $this->resolveIdempotencyReplay($cacheKey, $partner, $fingerprint);
                if ($replay !== null) {
                    return $replay;
                }

                /** @var array{invitation: PartnerMemberInvitation, accept_url: string} $created */
                $created = $this->auditWriter->withAuditedMutation(
                    function () use ($partner, $actor, $normalizedEmail, $role, $expiresInDays, $mailLocale): array {
                        $duplicate = PartnerMemberInvitation::query()
                            ->where('partner_id', (int) $partner->getKey())
                            ->whereRaw('lower(email) = ?', [$normalizedEmail])
                            ->where('status', PartnerMemberInvitation::STATUS_PENDING)
                            ->exists();
                        if ($duplicate) {
                            throw new TeamApiException(
                                409,
                                'TEAM_INVITATION_DUPLICATE',
                                'A pending invitation already exists for this email address.',
                            );
                        }

                        $existingUser = User::query()
                            ->whereRaw('lower(email) = ?', [$normalizedEmail])
                            ->first();
                        if ($existingUser instanceof User && ! PartnerTeamAccess::isEligibleInviteCandidate($existingUser)) {
                            throw new TeamApiException(
                                409,
                                'TEAM_CANDIDATE_INELIGIBLE',
                                'The invited user is not eligible for a partner team membership.',
                            );
                        }

                        $this->assertActiveStaffCapacity($partner);

                        $pendingCount = PartnerMemberInvitation::query()
                            ->where('partner_id', (int) $partner->getKey())
                            ->where('status', PartnerMemberInvitation::STATUS_PENDING)
                            ->where('expires_at', '>', now())
                            ->count();
                        if ($pendingCount >= PartnerMemberInvitation::MAX_PENDING_PER_PARTNER) {
                            throw new TeamApiException(
                                409,
                                'TEAM_PENDING_LIMIT',
                                'Maximum pending team invitations limit reached for this partner.',
                            );
                        }

                        $plainToken = $this->generatePlainToken();
                        $tokenHash = hash('sha256', $plainToken);

                        $invitation = new PartnerMemberInvitation([
                            'partner_id' => (int) $partner->getKey(),
                            'inviter_user_id' => (int) $actor->getKey(),
                            'email' => $normalizedEmail,
                            'proposed_role' => $role,
                            'token_hash' => $tokenHash,
                            'status' => PartnerMemberInvitation::STATUS_PENDING,
                            'expires_at' => now()->addDays($expiresInDays),
                        ]);
                        $invitation->forceFill([
                            'resend_count' => 0,
                            'last_sent_at' => now(),
                        ])->save();

                        return [
                            'invitation' => $invitation,
                            'accept_url' => $this->buildAcceptUrl($plainToken, $mailLocale),
                        ];
                    },
                    function (mixed $outcome) use ($partner, $actor): GovernanceAuditLog {
                        /** @var PartnerMemberInvitation $invitation */
                        $invitation = $outcome['invitation'];

                        return $this->auditWriter->recordForActor(
                            $actor,
                            PartnerTeamAuditActions::INVITED,
                            $invitation,
                            before: null,
                            after: null,
                            metadata: [
                                'partner_id' => (int) $partner->getKey(),
                                'invitation_id' => (int) $invitation->getKey(),
                                'proposed_role' => $invitation->proposed_role,
                            ],
                        );
                    },
                );

                // Store only the invitation ID and payload fingerprint while still holding
                // the partner lock so waiting same-key workers observe it immediately after COMMIT.
                Cache::put($cacheKey, [
                    'invitation_id' => (int) $created['invitation']->getKey(),
                    'fingerprint' => $fingerprint,
                ], now()->addDays(max(1, $expiresInDays)));
                $wroteCacheKey = true;

                return [
                    'invitation' => $created['invitation'],
                    'created' => true,
                    'accept_url' => $created['accept_url'],
                ];
            });
        } catch (QueryException $e) {
            if ($wroteCacheKey) {
                Cache::forget($cacheKey);
            }
            if ($this->isUniqueViolation($e)) {
                $replay = $this->resolveIdempotencyReplay($cacheKey, $partner, $fingerprint);
                if ($replay !== null) {
                    return $replay;
                }

                throw new TeamApiException(
                    409,
                    'TEAM_INVITATION_DUPLICATE',
                    'A pending invitation already exists for this email address.',
                    $e,
                );
            }

            throw $e;
        } catch (\Throwable $e) {
            if ($wroteCacheKey) {
                Cache::forget($cacheKey);
            }

            throw $e;
        }

        if (! $result['created']) {
            return $result;
        }

        $invitation = $result['invitation']->fresh();

        $this->queueInvitationMail($partner, $actor, $invitation, $result['accept_url'], $mailLocale);

        return [
            'invitation' => $invitation,
            'created' => true,
            'accept_url' => $result['accept_url'],
        ];
    }

    public function resendInvitation(
        Partner $partner,
        User $actor,
        int $invitationId,
        ?string $locale = null,
    ): PartnerMemberInvitation {
        $preCheck = PartnerMemberInvitation::query()
            ->where('partner_id', (int) $partner->getKey())
            ->whereKey($invitationId)
            ->first();
        if (! $preCheck instanceof PartnerMemberInvitation) {
            throw new TeamApiException(404, 'TEAM_INVITATION_NOT_FOUND', 'Team invitation not found.');
        }

        if ($this->expireIfPastDue($preCheck)) {
            throw new TeamApiException(
                409,
                'TEAM_INVITATION_NOT_PENDING',
                'Only pending invitations can be resent.',
            );
        }

        $mailLocale = $this->resolveLocale($locale ?? $actor->locale ?? 'en');

        /** @var array{invitation: PartnerMemberInvitation, accept_url: string} $result */
        $result = $this->auditWriter->withAuditedMutation(
            function () use ($partner, $invitationId, $mailLocale): array {
                $this->lockPartner($partner);
                $invitation = $this->lockInvitation($partner, $invitationId);

                if ($invitation->status !== PartnerMemberInvitation::STATUS_PENDING || $invitation->expires_at->isPast()) {
                    throw new TeamApiException(
                        409,
                        'TEAM_INVITATION_NOT_PENDING',
                        'Only pending invitations can be resent.',
                    );
                }

                $previousCount = (int) $invitation->resend_count;
                if ($previousCount >= PartnerMemberInvitation::MAX_RESEND_COUNT) {
                    throw new TeamApiException(
                        409,
                        'TEAM_INVITATION_RESEND_LIMIT',
                        'Maximum resend limit reached for this invitation.',
                    );
                }

                $plainToken = $this->generatePlainToken();
                $invitation->forceFill([
                    'token_hash' => hash('sha256', $plainToken),
                    'expires_at' => now()->addDays(PartnerMemberInvitation::DEFAULT_EXPIRY_DAYS),
                    'resend_count' => $previousCount + 1,
                    'last_sent_at' => now(),
                ])->save();

                return [
                    'invitation' => $invitation,
                    'previous_count' => $previousCount,
                    'accept_url' => $this->buildAcceptUrl($plainToken, $mailLocale),
                ];
            },
            function (mixed $outcome) use ($partner, $actor): GovernanceAuditLog {
                /** @var PartnerMemberInvitation $invitation */
                $invitation = $outcome['invitation'];

                return $this->auditWriter->recordForActor(
                    $actor,
                    PartnerTeamAuditActions::REINVITED,
                    $invitation,
                    before: ['resend_count' => (int) $outcome['previous_count']],
                    after: ['resend_count' => (int) $invitation->resend_count],
                    metadata: [
                        'partner_id' => (int) $partner->getKey(),
                        'invitation_id' => (int) $invitation->getKey(),
                    ],
                );
            },
        );

        $invitation = $result['invitation']->fresh();
        $this->queueInvitationMail($partner, $actor, $invitation, $result['accept_url'], $mailLocale);

        return $invitation;
    }

    public function cancelInvitation(Partner $partner, User $actor, int $invitationId): void
    {
        $preCheck = PartnerMemberInvitation::query()
            ->where('partner_id', (int) $partner->getKey())
            ->whereKey($invitationId)
            ->first();
        if (! $preCheck instanceof PartnerMemberInvitation) {
            throw new TeamApiException(404, 'TEAM_INVITATION_NOT_FOUND', 'Team invitation not found.');
        }

        if ($this->expireIfPastDue($preCheck)) {
            throw new TeamApiException(
                409,
                'TEAM_INVITATION_NOT_PENDING',
                'Only pending invitations can be cancelled.',
            );
        }

        $this->auditWriter->withAuditedMutation(
            function () use ($partner, $actor, $invitationId): PartnerMemberInvitation {
                $this->lockPartner($partner);
                $invitation = $this->lockInvitation($partner, $invitationId);

                if ($invitation->status !== PartnerMemberInvitation::STATUS_PENDING || $invitation->expires_at->isPast()) {
                    throw new TeamApiException(
                        409,
                        'TEAM_INVITATION_NOT_PENDING',
                        'Only pending invitations can be cancelled.',
                    );
                }

                $invitation->forceFill([
                    'status' => PartnerMemberInvitation::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'cancelled_by_user_id' => (int) $actor->getKey(),
                ])->save();

                return $invitation;
            },
            function (mixed $invitation) use ($partner, $actor): GovernanceAuditLog {
                /** @var PartnerMemberInvitation $invitation */
                return $this->auditWriter->recordForActor(
                    $actor,
                    PartnerTeamAuditActions::INVITE_CANCELLED,
                    $invitation,
                    before: ['status' => PartnerMemberInvitation::STATUS_PENDING],
                    after: ['status' => PartnerMemberInvitation::STATUS_CANCELLED],
                    metadata: [
                        'partner_id' => (int) $partner->getKey(),
                        'invitation_id' => (int) $invitation->getKey(),
                    ],
                );
            },
        );
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{cursor: string|null, next_cursor: string|null, limit: int}}
     */
    public function listAuditLogs(Partner $partner, ?string $cursor, int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));

        $query = GovernanceAuditLog::query()
            ->whereIn('target_type', ['membership', 'member_invitation'])
            ->whereIn('action', PartnerTeamAuditActions::ALL)
            ->whereRaw("metadata->>'partner_id' = ?", [(string) $partner->getKey()])
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');

        if ($cursor !== null && $cursor !== '') {
            $decoded = $this->decodeCursor($cursor, 'audit', (int) $partner->getKey());
            $cursorCreatedAt = (string) $decoded['created_at'];
            $cursorId = (int) $decoded['id'];

            $query->where(function ($q) use ($cursorCreatedAt, $cursorId): void {
                $q->where('created_at', '<', $cursorCreatedAt)
                    ->orWhere(function ($q2) use ($cursorCreatedAt, $cursorId): void {
                        $q2->where('created_at', '=', $cursorCreatedAt)
                            ->where('id', '<', $cursorId);
                    });
            });
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $data = $rows->take($limit)->values();

        $nextCursor = null;
        if ($hasMore) {
            /** @var GovernanceAuditLog $last */
            $last = $data->last();
            $nextCursor = $this->encodeCursor('audit', (int) $partner->getKey(), [
                'created_at' => CarbonImmutable::parse($last->created_at)->utc()->toIso8601ZuluString('microsecond'),
                'id' => (int) $last->getKey(),
            ]);
        }

        return [
            'data' => $data->map(fn (GovernanceAuditLog $log): array => $this->serializeAuditLog($log))->all(),
            'meta' => [
                'cursor' => $cursor,
                'next_cursor' => $nextCursor,
                'limit' => $limit,
            ],
        ];
    }

    /**
     * @return array{valid: true, company_name: string, proposed_role: string, expires_at: string, existing_account: bool}|null
     */
    public function previewPublicInvitation(string $plainToken): ?array
    {
        if (trim($plainToken) === '') {
            return null;
        }

        $invitation = PartnerMemberInvitation::query()
            ->where('token_hash', hash('sha256', $plainToken))
            ->first();
        if (! $invitation instanceof PartnerMemberInvitation) {
            return null;
        }

        if ($invitation->status !== PartnerMemberInvitation::STATUS_PENDING) {
            return null;
        }

        if ($this->expireIfPastDue($invitation)) {
            return null;
        }

        $partner = Partner::query()->with('profile:id,partner_id,company_name')->find($invitation->partner_id);
        if (! $this->isEligiblePartner($partner)) {
            return null;
        }

        $companyName = (string) ($partner->profile?->getAttribute('company_name') ?: 'Bookly Partner');

        return [
            'valid' => true,
            'company_name' => $companyName,
            'proposed_role' => $invitation->proposed_role,
            'expires_at' => CarbonImmutable::parse($invitation->expires_at)->utc()->toIso8601ZuluString(),
            'existing_account' => User::query()->whereRaw('lower(email) = ?', [$invitation->email])->exists(),
        ];
    }

    /**
     * OC-E1-01 mode (a): public new-account acceptance.
     *
     * @return array{user: User, membership: PartnerMembership, token: string}
     */
    public function acceptPublicInvitation(string $plainToken, string $name, string $password, string $locale = 'en'): array
    {
        $tokenHash = hash('sha256', $plainToken);
        $preCheck = PartnerMemberInvitation::query()->where('token_hash', $tokenHash)->first();
        if (! $preCheck instanceof PartnerMemberInvitation
            || $preCheck->status !== PartnerMemberInvitation::STATUS_PENDING) {
            abort(404);
        }

        if ($this->expireIfPastDue($preCheck)) {
            abort(404);
        }

        $resolvedLocale = $this->resolveLocale($locale);

        try {
            /** @var array{user: User, membership: PartnerMembership, token: string, invitation_id: int} $result */
            $result = $this->auditWriter->withAuditedMutation(
                function () use ($preCheck, $name, $password, $resolvedLocale): array {
                    $partner = Partner::query()->whereKey($preCheck->partner_id)->lockForUpdate()->first();
                    if (! $this->isEligiblePartner($partner)) {
                        throw new TeamApiException(
                            409,
                            'TEAM_PARTNER_BLOCKED',
                            'This partner organization is not currently accepting team members.',
                        );
                    }

                    $locked = PartnerMemberInvitation::query()
                        ->whereKey($preCheck->getKey())
                        ->lockForUpdate()
                        ->first();
                    if (! $locked instanceof PartnerMemberInvitation
                        || $locked->status !== PartnerMemberInvitation::STATUS_PENDING) {
                        throw new TeamApiException(
                            409,
                            'TEAM_INVITATION_NOT_PENDING',
                            'This invitation is no longer pending.',
                        );
                    }

                    if ($locked->expires_at->isPast()) {
                        abort(404);
                    }

                    if (User::query()->whereRaw('lower(email) = ?', [$locked->email])->exists()) {
                        throw new TeamApiException(
                            409,
                            'TEAM_ACCEPT_EMAIL_EXISTS',
                            'An account with this email address already exists.',
                        );
                    }

                    $this->assertActiveStaffCapacity($partner);

                    $user = User::create([
                        'name' => $name,
                        'email' => $locked->email,
                        'password' => $password,
                        'role' => 'partner',
                        'locale' => $resolvedLocale,
                        'status' => 'active',
                    ]);

                    $membership = PartnerMembership::create([
                        'partner_id' => (int) $partner->getKey(),
                        'user_id' => (int) $user->getKey(),
                        'role' => $locked->proposed_role,
                        'status' => PartnerMembership::STATUS_ACTIVE,
                        'invited_by_user_id' => (int) $locked->inviter_user_id,
                    ]);

                    $locked->forceFill([
                        'status' => PartnerMemberInvitation::STATUS_ACCEPTED,
                        'accepted_at' => now(),
                        'accepted_membership_id' => (int) $membership->getKey(),
                    ])->save();

                    $newToken = $this->tokenRevocation->mintForMembership($user, $membership, 'partner-staff-token');

                    return [
                        'user' => $user,
                        'membership' => $membership,
                        'token' => $newToken->plainTextToken,
                        'invitation_id' => (int) $locked->getKey(),
                    ];
                },
                function (mixed $outcome): GovernanceAuditLog {
                    /** @var User $user */
                    $user = $outcome['user'];
                    /** @var PartnerMembership $membership */
                    $membership = $outcome['membership'];

                    return $this->auditWriter->recordForActor(
                        $user,
                        PartnerTeamAuditActions::INVITE_ACCEPTED,
                        $membership,
                        before: ['status' => PartnerMemberInvitation::STATUS_PENDING],
                        after: ['status' => PartnerMembership::STATUS_ACTIVE],
                        metadata: [
                            'partner_id' => (int) $membership->partner_id,
                            'invitation_id' => (int) $outcome['invitation_id'],
                            'membership_id' => (int) $membership->getKey(),
                            'role' => $membership->role,
                        ],
                    );
                },
            );
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw new TeamApiException(
                    409,
                    'TEAM_CANDIDATE_INELIGIBLE',
                    'This invitation could not be accepted due to an account conflict.',
                    $e,
                );
            }

            throw $e;
        }

        return [
            'user' => $result['user'],
            'membership' => $result['membership']->load('user:id,name,email'),
            'token' => $result['token'],
        ];
    }

    /**
     * OC-E1-01 mode (b): authenticated existing-user acceptance.
     *
     * Strictly rejects admin, traveler, partner owner, existing staff, email
     * mismatches, and inactive users with 409 TEAM_CANDIDATE_INELIGIBLE
     * without ever mutating `users.role`.
     *
     * @return array{user: User, membership: PartnerMembership, token: string}
     */
    public function acceptAuthenticatedInvitation(User $actor, string $plainToken): array
    {
        $preCheck = PartnerMemberInvitation::query()
            ->where('token_hash', hash('sha256', $plainToken))
            ->first();
        if (! $preCheck instanceof PartnerMemberInvitation) {
            throw new TeamApiException(404, 'TEAM_INVITATION_NOT_FOUND', 'Team invitation not found.');
        }

        if ($this->expireIfPastDue($preCheck) || $preCheck->status !== PartnerMemberInvitation::STATUS_PENDING) {
            throw new TeamApiException(
                409,
                'TEAM_INVITATION_NOT_PENDING',
                'This invitation is no longer pending.',
            );
        }

        $freshUser = User::query()->whereKey($actor->getKey())->first();
        if (! $freshUser instanceof User
            || strtolower(trim((string) $freshUser->email)) !== strtolower(trim($preCheck->email))
            || ! PartnerTeamAccess::isEligibleInviteCandidate($freshUser)) {
            throw new TeamApiException(
                409,
                'TEAM_CANDIDATE_INELIGIBLE',
                'Your account is not eligible to accept this partner team invitation.',
            );
        }

        try {
            /** @var array{user: User, membership: PartnerMembership, token: string, invitation_id: int} $result */
            $result = $this->auditWriter->withAuditedMutation(
                function () use ($preCheck, $freshUser): array {
                    $partner = Partner::query()->whereKey($preCheck->partner_id)->lockForUpdate()->first();
                    if (! $this->isEligiblePartner($partner)) {
                        throw new TeamApiException(
                            409,
                            'TEAM_PARTNER_BLOCKED',
                            'This partner organization is not currently accepting team members.',
                        );
                    }

                    $locked = PartnerMemberInvitation::query()
                        ->whereKey($preCheck->getKey())
                        ->lockForUpdate()
                        ->first();
                    if (! $locked instanceof PartnerMemberInvitation
                        || $locked->status !== PartnerMemberInvitation::STATUS_PENDING
                        || $locked->expires_at->isPast()) {
                        throw new TeamApiException(
                            409,
                            'TEAM_INVITATION_NOT_PENDING',
                            'This invitation is no longer pending.',
                        );
                    }

                    if (! PartnerTeamAccess::isEligibleInviteCandidate($freshUser)) {
                        throw new TeamApiException(
                            409,
                            'TEAM_CANDIDATE_INELIGIBLE',
                            'Your account is not eligible to accept this partner team invitation.',
                        );
                    }

                    $this->assertActiveStaffCapacity($partner);

                    $membership = PartnerMembership::create([
                        'partner_id' => (int) $partner->getKey(),
                        'user_id' => (int) $freshUser->getKey(),
                        'role' => $locked->proposed_role,
                        'status' => PartnerMembership::STATUS_ACTIVE,
                        'invited_by_user_id' => (int) $locked->inviter_user_id,
                    ]);

                    $locked->forceFill([
                        'status' => PartnerMemberInvitation::STATUS_ACCEPTED,
                        'accepted_at' => now(),
                        'accepted_membership_id' => (int) $membership->getKey(),
                    ])->save();

                    $newToken = $this->tokenRevocation->mintForMembership($freshUser, $membership, 'partner-staff-token');

                    return [
                        'user' => $freshUser,
                        'membership' => $membership,
                        'token' => $newToken->plainTextToken,
                        'invitation_id' => (int) $locked->getKey(),
                    ];
                },
                function (mixed $outcome): GovernanceAuditLog {
                    /** @var User $user */
                    $user = $outcome['user'];
                    /** @var PartnerMembership $membership */
                    $membership = $outcome['membership'];

                    return $this->auditWriter->recordForActor(
                        $user,
                        PartnerTeamAuditActions::INVITE_ACCEPTED,
                        $membership,
                        before: ['status' => PartnerMemberInvitation::STATUS_PENDING],
                        after: ['status' => PartnerMembership::STATUS_ACTIVE],
                        metadata: [
                            'partner_id' => (int) $membership->partner_id,
                            'invitation_id' => (int) $outcome['invitation_id'],
                            'membership_id' => (int) $membership->getKey(),
                            'role' => $membership->role,
                        ],
                    );
                },
            );
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw new TeamApiException(
                    409,
                    'TEAM_CANDIDATE_INELIGIBLE',
                    'Your account is not eligible to accept this partner team invitation.',
                    $e,
                );
            }

            throw $e;
        }

        return [
            'user' => $result['user'],
            'membership' => $result['membership']->load('user:id,name,email'),
            'token' => $result['token'],
        ];
    }

    public function expireIfPastDue(PartnerMemberInvitation $invitation): bool
    {
        if ($invitation->status !== PartnerMemberInvitation::STATUS_PENDING || ! $invitation->expires_at->isPast()) {
            return false;
        }

        return (bool) DB::transaction(function () use ($invitation): bool {
            $locked = PartnerMemberInvitation::query()
                ->whereKey($invitation->getKey())
                ->lockForUpdate()
                ->first();
            if (! $locked instanceof PartnerMemberInvitation
                || $locked->status !== PartnerMemberInvitation::STATUS_PENDING
                || ! $locked->expires_at->isPast()) {
                return false;
            }

            $this->auditWriter->withAuditedMutation(
                function () use ($locked): PartnerMemberInvitation {
                    $locked->forceFill([
                        'status' => PartnerMemberInvitation::STATUS_EXPIRED,
                    ])->save();

                    return $locked;
                },
                fn (mixed $target): GovernanceAuditLog => $this->auditWriter->recordForSystem(
                    PartnerTeamAuditActions::INVITE_EXPIRED,
                    $target,
                    before: ['status' => PartnerMemberInvitation::STATUS_PENDING],
                    after: ['status' => PartnerMemberInvitation::STATUS_EXPIRED],
                    metadata: [
                        'partner_id' => (int) $locked->partner_id,
                        'invitation_id' => (int) $locked->getKey(),
                    ],
                ),
            );

            return true;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeMember(PartnerMembership $membership): array
    {
        $membership->loadMissing('user:id,name,email');

        return [
            'id' => (int) $membership->getKey(),
            'user' => [
                'id' => (int) $membership->user_id,
                'name' => (string) ($membership->user->name ?? ''),
                'email' => (string) ($membership->user->email ?? ''),
            ],
            'role' => $membership->role,
            'status' => $membership->status,
            'is_owner' => $membership->isOwner(),
            'suspended_at' => $membership->suspended_at !== null
                ? CarbonImmutable::parse($membership->suspended_at)->utc()->toIso8601ZuluString()
                : null,
            'suspend_reason' => $membership->suspend_reason,
            'invited_by_user_id' => $membership->invited_by_user_id !== null ? (int) $membership->invited_by_user_id : null,
            'created_at' => CarbonImmutable::parse($membership->created_at)->utc()->toIso8601ZuluString(),
            'updated_at' => CarbonImmutable::parse($membership->updated_at)->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeInvitation(PartnerMemberInvitation $invitation): array
    {
        return [
            'id' => (int) $invitation->getKey(),
            'partner_id' => (int) $invitation->partner_id,
            'email' => $invitation->email,
            'proposed_role' => $invitation->proposed_role,
            'status' => $invitation->status,
            'expires_at' => CarbonImmutable::parse($invitation->expires_at)->utc()->toIso8601ZuluString(),
            'resend_count' => (int) $invitation->resend_count,
            'last_sent_at' => $invitation->last_sent_at !== null
                ? CarbonImmutable::parse($invitation->last_sent_at)->utc()->toIso8601ZuluString()
                : null,
            'inviter_user_id' => (int) $invitation->inviter_user_id,
            'created_at' => CarbonImmutable::parse($invitation->created_at)->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeAuditLog(GovernanceAuditLog $log): array
    {
        return [
            'id' => (int) $log->getKey(),
            'action' => $log->action,
            'target_type' => $log->target_type,
            'target_id' => $log->target_id !== null ? (int) $log->target_id : null,
            'before_state' => $log->before_state,
            'after_state' => $log->after_state,
            'metadata' => $log->metadata,
            'created_at' => CarbonImmutable::parse($log->created_at)->utc()->toIso8601ZuluString(),
        ];
    }

    private function lockPartner(Partner $partner): void
    {
        Partner::query()->whereKey($partner->getKey())->lockForUpdate()->firstOrFail();
    }

    private function lockMember(Partner $partner, int $membershipId): PartnerMembership
    {
        $membership = PartnerMembership::query()
            ->where('partner_id', (int) $partner->getKey())
            ->whereKey($membershipId)
            ->lockForUpdate()
            ->first();

        if (! $membership instanceof PartnerMembership) {
            throw new TeamApiException(404, 'TEAM_MEMBER_NOT_FOUND', 'Team member not found.');
        }

        return $membership;
    }

    private function lockInvitation(Partner $partner, int $invitationId): PartnerMemberInvitation
    {
        $invitation = PartnerMemberInvitation::query()
            ->where('partner_id', (int) $partner->getKey())
            ->whereKey($invitationId)
            ->lockForUpdate()
            ->first();

        if (! $invitation instanceof PartnerMemberInvitation) {
            throw new TeamApiException(404, 'TEAM_INVITATION_NOT_FOUND', 'Team invitation not found.');
        }

        return $invitation;
    }

    private function assertMutableMember(PartnerMembership $membership): void
    {
        if ($membership->isOwner()) {
            throw new TeamApiException(
                409,
                'TEAM_MEMBERSHIP_OWNER_INVARIANT',
                'The primary partner owner membership cannot be modified or removed.',
            );
        }
    }

    private function assertActiveStaffCapacity(Partner $partner): void
    {
        $activeStaffCount = PartnerMembership::query()
            ->where('partner_id', (int) $partner->getKey())
            ->where('role', '!=', PartnerMembership::ROLE_OWNER)
            ->where('status', PartnerMembership::STATUS_ACTIVE)
            ->count();

        if ($activeStaffCount >= PartnerMembership::MAX_ACTIVE_STAFF) {
            throw new TeamApiException(
                409,
                'TEAM_MEMBER_LIMIT',
                'Maximum active team members limit reached for this partner.',
            );
        }
    }

    /**
     * @return array{invitation: PartnerMemberInvitation, created: false, accept_url: null}|null
     */
    private function resolveIdempotencyReplay(string $cacheKey, Partner $partner, string $fingerprint): ?array
    {
        $cached = Cache::get($cacheKey);
        if (! is_array($cached) || ! isset($cached['fingerprint'], $cached['invitation_id'])) {
            return null;
        }

        if (! hash_equals((string) $cached['fingerprint'], $fingerprint)) {
            throw new TeamApiException(
                409,
                'TEAM_IDEMPOTENCY_CONFLICT',
                'Idempotency key was already used with a different request payload.',
            );
        }

        $existing = PartnerMemberInvitation::query()
            ->where('partner_id', (int) $partner->getKey())
            ->find((int) $cached['invitation_id']);

        if (! $existing instanceof PartnerMemberInvitation) {
            return null;
        }

        if (! $existing->isPending()) {
            throw new TeamApiException(
                409,
                'TEAM_INVITATION_NOT_PENDING',
                'The invitation associated with this idempotency key is no longer pending.',
            );
        }

        return [
            'invitation' => $existing,
            'created' => false,
            'accept_url' => null,
        ];
    }

    private function queueInvitationMail(
        Partner $partner,
        User $actor,
        PartnerMemberInvitation $invitation,
        string $acceptUrl,
        string $mailLocale,
    ): void {
        $partner->loadMissing('profile:id,partner_id,company_name');
        $companyName = (string) ($partner->profile?->getAttribute('company_name') ?: 'Bookly Partner');

        Mail::to($invitation->email)->queue(new PartnerTeamInvitationMail(
            companyName: $companyName,
            inviterName: (string) $actor->name,
            proposedRole: $invitation->proposed_role,
            acceptUrl: $acceptUrl,
            expiresAtFormatted: CarbonImmutable::parse($invitation->expires_at)->utc()->toFormattedDateString(),
            mailLocale: $mailLocale,
        ));
    }

    private function inviteIdempotencyCacheKey(Partner $partner, User $actor, string $idempotencyKey): string
    {
        return 'partner:team:invite:idempotency:'
            . (int) $partner->getKey()
            . ':'
            . (int) $actor->getKey()
            . ':'
            . hash('sha256', $idempotencyKey);
    }

    private function generatePlainToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function buildAcceptUrl(string $plainToken, string $locale): string
    {
        return rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/')
            . "/{$locale}/team-invite/{$plainToken}";
    }

    private function resolveLocale(?string $locale): string
    {
        return in_array($locale, ['en', 'es', 'it'], true) ? $locale : 'en';
    }

    private function isEligiblePartner(?Partner $partner): bool
    {
        return $partner instanceof Partner
            && $partner->role === 'partner'
            && $partner->is_active === true
            && in_array($partner->onboarding_status, ['approved', 'complete'], true);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return (string) ($e->errorInfo[0] ?? $e->getCode()) === '23505';
    }

    /**
     * @param  array<string, int|string>  $fields
     */
    private function encodeCursor(string $surface, int $partnerId, array $fields): string
    {
        $payload = json_encode(array_merge([
            'surface' => $surface,
            'partner_id' => $partnerId,
        ], $fields), JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $payload, (string) config('app.key'));

        return base64_encode($payload . '|' . $sig);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeCursor(string $cursor, string $surface, int $partnerId): array
    {
        $decoded = base64_decode($cursor, true);
        if ($decoded === false || ! str_contains($decoded, '|')) {
            throw ValidationException::withMessages(['cursor' => ['Invalid cursor.']]);
        }

        [$payload, $sig] = explode('|', $decoded, 2);
        $expected = hash_hmac('sha256', $payload, (string) config('app.key'));
        if (! hash_equals($expected, $sig)) {
            throw ValidationException::withMessages(['cursor' => ['Invalid cursor.']]);
        }

        $data = json_decode($payload, true);
        if (! is_array($data)
            || ($data['surface'] ?? null) !== $surface
            || (int) ($data['partner_id'] ?? 0) !== $partnerId
            || ! isset($data['id'])) {
            throw ValidationException::withMessages(['cursor' => ['Invalid cursor.']]);
        }

        if ($surface === 'invitations' && ! isset($data['rank'])) {
            throw ValidationException::withMessages(['cursor' => ['Invalid cursor.']]);
        }

        if ($surface === 'audit' && ! isset($data['created_at'])) {
            throw ValidationException::withMessages(['cursor' => ['Invalid cursor.']]);
        }

        return $data;
    }
}
