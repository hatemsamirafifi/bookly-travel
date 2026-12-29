<?php

namespace App\Domains\Partner\Support;

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Partner\Models\PartnerMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Membership-bound Sanctum token lifecycle for partner team staff (Spec 031).
 *
 * Revocation deletes only tokens bound to the target membership, user, and
 * tokenable type. It never returns or logs token plaintext or hashes, and the
 * audited path vetoes the deletion when the governance audit row cannot be
 * persisted.
 */
final class PartnerTokenRevocationService
{
    public const CAUSE_REMOVAL = 'removal';

    public const CAUSE_ROLE_DOWNGRADE = 'role_downgrade';

    public const CAUSE_SUSPENSION = 'suspension';

    public const CAUSE_MANUAL = 'manual';

    /** @var list<string> */
    public const CAUSES = [
        self::CAUSE_REMOVAL,
        self::CAUSE_ROLE_DOWNGRADE,
        self::CAUSE_SUSPENSION,
        self::CAUSE_MANUAL,
    ];

    public function __construct(private readonly PartnerTeamAuditWriter $auditWriter) {}

    public function revokeForMembership(PartnerMembership $membership, User $actor, string $cause): int
    {
        if (! in_array($cause, self::CAUSES, true)) {
            throw new InvalidArgumentException("Unknown partner token revocation cause [{$cause}].");
        }

        PartnerTeamAccess::assertMutableMembership($membership);

        $revokedCount = (int) $this->auditWriter->withAuditedMutation(
            fn (): int => self::deleteBoundTokens($membership),
            function (mixed $revokedCount) use ($membership, $actor, $cause): GovernanceAuditLog {
                return $this->auditWriter->recordForActor(
                    $actor,
                    PartnerTeamAuditActions::TOKENS_REVOKED,
                    $membership,
                    before: null,
                    after: null,
                    metadata: [
                        'partner_id' => (int) $membership->partner_id,
                        'membership_id' => (int) $membership->getKey(),
                        'token_count' => (int) $revokedCount,
                        'cause' => $cause,
                    ],
                );
            },
        );

        return $revokedCount;
    }

    public function revokeWithinTransaction(PartnerMembership $membership): int
    {
        PartnerTeamAccess::assertMutableMembership($membership);

        return self::deleteBoundTokens($membership);
    }

    public function mintForMembership(
        User $user,
        PartnerMembership $membership,
        string $name = 'partner-staff-token',
    ): NewAccessToken {
        return PartnerTeamAccess::mintStaffToken($user, $membership, $name);
    }

    /**
     * @return Builder<PersonalAccessToken>
     */
    private static function boundTokensQuery(PartnerMembership $membership): Builder
    {
        return PersonalAccessToken::query()
            ->where('partner_membership_id', (int) $membership->getKey())
            ->where('tokenable_id', (int) $membership->user_id)
            ->where('tokenable_type', (new User)->getMorphClass());
    }

    private static function deleteBoundTokens(PartnerMembership $membership): int
    {
        return (int) self::boundTokensQuery($membership)->delete();
    }
}
