<?php

namespace App\Domains\Payment\Models;

use App\Domains\Partner\Models\Partner;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Versioned, effective-dated commission rule in integer basis points (Spec 028, F2).
 *
 * @property int $id
 * @property string $rule_code
 * @property int $version
 * @property string $scope_type
 * @property int|null $partner_id
 * @property int|null $tour_id
 * @property string|null $tier_code
 * @property int $rate_bps
 * @property string $commission_base_policy
 * @property string $partial_refund_policy
 * @property string $status
 * @property Carbon $effective_from
 * @property Carbon|null $effective_until
 * @property string $reason
 * @property int $created_by_user_id
 * @property int|null $approved_by_user_id
 * @property Carbon|null $approved_at
 * @property Carbon|null $notice_sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CommissionRule extends Model
{
    public const SCOPE_PLATFORM_DEFAULT = 'platform_default';

    public const SCOPE_PERFORMANCE_TIER = 'performance_tier';

    public const SCOPE_SUPPLIER_OVERRIDE = 'supplier_override';

    public const SCOPE_PRODUCT_OVERRIDE = 'product_override';

    public const SCOPE_TYPES = [
        self::SCOPE_PLATFORM_DEFAULT,
        self::SCOPE_PERFORMANCE_TIER,
        self::SCOPE_SUPPLIER_OVERRIDE,
        self::SCOPE_PRODUCT_OVERRIDE,
    ];

    public const BASE_GROSS_MINUS_SUPPLIER_DISCOUNT = 'gross_minus_supplier_discount';

    public const BASE_GROSS_PRICE = 'gross_price';

    public const BASE_GROSS_MINUS_STRIPE_FEE = 'gross_minus_stripe_fee';

    public const BASE_POLICIES = [
        self::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
        self::BASE_GROSS_PRICE,
        self::BASE_GROSS_MINUS_STRIPE_FEE,
    ];

    public const REFUND_PROPORTIONAL = 'proportional_commission_refund';

    public const REFUND_NON_REFUNDABLE_PARTIAL_ONLY = 'non_refundable_on_partial_refund_on_full';

    public const REFUND_STRICTLY_NON_REFUNDABLE = 'strictly_non_refundable_platform_fee';

    public const PARTIAL_REFUND_POLICIES = [
        self::REFUND_PROPORTIONAL,
        self::REFUND_NON_REFUNDABLE_PARTIAL_ONLY,
        self::REFUND_STRICTLY_NON_REFUNDABLE,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PENDING_APPROVAL,
        self::STATUS_ACTIVE,
        self::STATUS_SUPERSEDED,
        self::STATUS_REJECTED,
    ];

    private const ACTIVE_IMMUTABLE_FIELDS = [
        'rule_code',
        'version',
        'scope_type',
        'partner_id',
        'tour_id',
        'tier_code',
        'rate_bps',
        'commission_base_policy',
        'partial_refund_policy',
        'effective_from',
        'effective_until',
        'reason',
        'created_by_user_id',
        'approved_by_user_id',
        'approved_at',
    ];

    protected $fillable = [
        'rule_code',
        'version',
        'scope_type',
        'partner_id',
        'tour_id',
        'tier_code',
        'rate_bps',
        'commission_base_policy',
        'partial_refund_policy',
        'status',
        'effective_from',
        'effective_until',
        'reason',
        'created_by_user_id',
        'approved_by_user_id',
        'approved_at',
        'notice_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'rate_bps' => 'integer',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
            'approved_at' => 'datetime',
            'notice_sent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (CommissionRule $rule): bool {
            $originalStatus = $rule->getOriginal('status');

            if ($originalStatus === self::STATUS_SUPERSEDED) {
                return false;
            }

            if ($originalStatus === self::STATUS_ACTIVE) {
                if (! in_array($rule->status, [self::STATUS_ACTIVE, self::STATUS_SUPERSEDED], true)) {
                    return false;
                }

                if ($rule->isDirty(self::ACTIVE_IMMUTABLE_FIELDS)) {
                    return false;
                }
            }

            return true;
        });

        static::deleting(fn () => false);
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<Tour, $this> */
    public function tour(): BelongsTo
    {
        return $this->belongsTo(Tour::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /** @return HasMany<BookingCommissionSnapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(BookingCommissionSnapshot::class);
    }
}
