<?php

namespace App\Domains\Payment\Models;

use App\Domains\Partner\Models\Partner;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Prospective partner performance-tier qualification record (Spec 028, F2).
 *
 * @property int $id
 * @property int $partner_id
 * @property string $tier_code
 * @property Carbon $evaluation_period_start
 * @property Carbon $evaluation_period_end
 * @property array<string, mixed> $metrics_snapshot
 * @property Carbon $effective_from
 * @property Carbon|null $effective_until
 * @property string $status
 * @property int|null $evaluated_by_user_id
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PartnerPerformanceTier extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_REVOKED = 'revoked';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_SUPERSEDED,
        self::STATUS_REVOKED,
    ];

    protected $fillable = [
        'partner_id',
        'tier_code',
        'evaluation_period_start',
        'evaluation_period_end',
        'metrics_snapshot',
        'effective_from',
        'effective_until',
        'status',
        'evaluated_by_user_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'evaluation_period_start' => 'datetime',
            'evaluation_period_end' => 'datetime',
            'metrics_snapshot' => 'array',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => false);
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<User, $this> */
    public function evaluatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluated_by_user_id');
    }
}
