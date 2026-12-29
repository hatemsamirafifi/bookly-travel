<?php

namespace App\Domains\Partner\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Partner staff invitation (Spec 031, Phase E1).
 *
 * Stores only the SHA-256 token hash; plaintext invitation tokens never touch
 * storage or serialization. Terminal rows (accepted/cancelled/expired) are
 * immutable at the model layer.
 *
 * @property int $id
 * @property int $partner_id
 * @property int $inviter_user_id
 * @property string $email
 * @property string $proposed_role
 * @property string $token_hash
 * @property string $status
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property int|null $accepted_membership_id
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by_user_id
 * @property int $resend_count
 * @property Carbon|null $last_sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PartnerMemberInvitation extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACCEPTED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    public const DEFAULT_EXPIRY_DAYS = 7;

    public const MAX_PENDING_PER_PARTNER = 25;

    public const MAX_RESEND_COUNT = 25;

    protected $fillable = [
        'partner_id',
        'inviter_user_id',
        'email',
        'proposed_role',
        'token_hash',
        'status',
        'expires_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'resend_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (PartnerMemberInvitation $invitation): void {
            if (self::isTerminalStatus((string) $invitation->getOriginal('status'))) {
                throw new LogicException('Terminal partner member invitations are immutable.');
            }
        });

        static::deleting(function (PartnerMemberInvitation $invitation): void {
            if (self::isTerminalStatus((string) $invitation->getOriginal('status'))) {
                throw new LogicException('Terminal partner member invitations are immutable.');
            }
        });
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inviter_user_id');
    }

    /** @return BelongsTo<PartnerMembership, $this> */
    public function acceptedMembership(): BelongsTo
    {
        return $this->belongsTo(PartnerMembership::class, 'accepted_membership_id');
    }

    /** @return BelongsTo<User, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }

    public function isExpired(): bool
    {
        if ($this->status === self::STATUS_EXPIRED) {
            return true;
        }

        return $this->status === self::STATUS_PENDING
            && $this->expires_at->isPast();
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING && ! $this->isExpired();
    }

    private static function isTerminalStatus(string $status): bool
    {
        return in_array($status, [
            self::STATUS_ACCEPTED,
            self::STATUS_CANCELLED,
            self::STATUS_EXPIRED,
        ], true);
    }
}
