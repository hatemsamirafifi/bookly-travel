<?php

namespace App\Domains\Partner\Support;

/**
 * Append-only governance audit action catalog for partner team management
 * (Spec 031, data-model.md §7).
 */
final class PartnerTeamAuditActions
{
    public const INVITED = 'partner.member.invited';

    public const REINVITED = 'partner.member.reinvited';

    public const INVITE_CANCELLED = 'partner.member.invite_cancelled';

    public const INVITE_EXPIRED = 'partner.member.invite_expired';

    public const INVITE_ACCEPTED = 'partner.member.invite_accepted';

    public const ROLE_CHANGED = 'partner.member.role_changed';

    public const SUSPENDED = 'partner.member.suspended';

    public const REACTIVATED = 'partner.member.reactivated';

    public const REMOVED = 'partner.member.removed';

    public const TOKENS_REVOKED = 'partner.member.tokens_revoked';

    public const OWNER_BACKFILL = 'partner.member.owner_backfill';

    /** @var list<string> */
    public const ALL = [
        self::INVITED,
        self::REINVITED,
        self::INVITE_CANCELLED,
        self::INVITE_EXPIRED,
        self::INVITE_ACCEPTED,
        self::ROLE_CHANGED,
        self::SUSPENDED,
        self::REACTIVATED,
        self::REMOVED,
        self::TOKENS_REVOKED,
        self::OWNER_BACKFILL,
    ];

    public const MAX_ACTION_LENGTH = 40;

    public const MAX_ACTOR_TYPE_LENGTH = 20;

    public const MAX_TARGET_TYPE_LENGTH = 60;

    public static function isValid(string $action): bool
    {
        return strlen($action) <= self::MAX_ACTION_LENGTH
            && in_array($action, self::ALL, true);
    }
}
