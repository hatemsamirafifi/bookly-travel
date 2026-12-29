<?php

namespace App\Domains\Partner\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Partner team membership (Spec 031, Phase E1).
 *
 * The owner membership mirrors the legacy single-owner binding
 * (`partners.user_id`) and is immutable by trigger/partial-unique guards; only
 * delegated staff rows transition between active and suspended before removal.
 *
 * @property int $id
 * @property int $partner_id
 * @property int $user_id
 * @property string $role
 * @property string $status
 * @property int|null $invited_by_user_id
 * @property Carbon|null $suspended_at
 * @property string|null $suspend_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PartnerMembership extends Model
{
    public const ROLE_OWNER = 'owner';

    public const ROLE_CATALOG = 'catalog';

    public const ROLE_BOOKING = 'booking';

    public const ROLE_FINANCE = 'finance';

    public const ROLE_MARKETING = 'marketing';

    public const ROLE_READ_ONLY = 'read_only';

    public const ROLES = [
        self::ROLE_OWNER,
        self::ROLE_CATALOG,
        self::ROLE_BOOKING,
        self::ROLE_FINANCE,
        self::ROLE_MARKETING,
        self::ROLE_READ_ONLY,
    ];

    public const DELEGATED_ROLES = [
        self::ROLE_CATALOG,
        self::ROLE_BOOKING,
        self::ROLE_FINANCE,
        self::ROLE_MARKETING,
        self::ROLE_READ_ONLY,
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_SUSPENDED,
    ];

    public const MAX_ACTIVE_STAFF = 25;

    protected $fillable = [
        'partner_id',
        'user_id',
        'role',
        'status',
        'invited_by_user_id',
        'suspended_at',
        'suspend_reason',
    ];

    protected function casts(): array
    {
        return [
            'suspended_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    public function isOwner(): bool
    {
        return $this->role === self::ROLE_OWNER;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Allowed membership transitions (spec.md §6.1): active→suspended,
     * suspended→active, active/suspended→removed. Owner rows never transition.
     */
    public function canTransitionTo(string $targetStatus): bool
    {
        if ($this->isOwner()) {
            return false;
        }

        return match ($this->status) {
            self::STATUS_ACTIVE => in_array($targetStatus, [self::STATUS_SUSPENDED, 'removed'], true),
            self::STATUS_SUSPENDED => in_array($targetStatus, [self::STATUS_ACTIVE, 'removed'], true),
            default => false,
        };
    }
}
