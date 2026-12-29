<?php

namespace App\Domains\Payment\Models;

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Visible financial reconciliation discrepancy queue record (Spec 028, F3/F8).
 *
 * @property int $id
 * @property string $dedupe_key
 * @property string $exception_type
 * @property string $severity
 * @property string $status
 * @property int|null $partner_id
 * @property int|null $booking_id
 * @property int|null $stripe_webhook_event_id
 * @property int|null $settlement_object_id
 * @property string|null $currency
 * @property int|null $expected_amount_minor
 * @property int|null $observed_amount_minor
 * @property int|null $delta_minor
 * @property string $summary
 * @property array<string, mixed> $details
 * @property Carbon $first_detected_at
 * @property Carbon $last_seen_at
 * @property int $occurrence_count
 * @property int|null $assigned_to_user_id
 * @property int|null $resolved_by_user_id
 * @property Carbon|null $resolved_at
 * @property string|null $resolution_notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class FinancialReconciliationException extends Model
{
    public const SEVERITY_INFO = 'info';

    public const SEVERITY_WARNING = 'warning';

    public const SEVERITY_CRITICAL = 'critical';

    public const SEVERITIES = [
        self::SEVERITY_INFO,
        self::SEVERITY_WARNING,
        self::SEVERITY_CRITICAL,
    ];

    public const STATUS_OPEN = 'open';

    public const STATUS_INVESTIGATING = 'investigating';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_WAIVED = 'waived';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_INVESTIGATING,
        self::STATUS_RESOLVED,
        self::STATUS_WAIVED,
    ];

    protected $fillable = [
        'dedupe_key',
        'exception_type',
        'severity',
        'status',
        'partner_id',
        'booking_id',
        'stripe_webhook_event_id',
        'settlement_object_id',
        'currency',
        'expected_amount_minor',
        'observed_amount_minor',
        'delta_minor',
        'summary',
        'details',
        'first_detected_at',
        'last_seen_at',
        'occurrence_count',
        'assigned_to_user_id',
        'resolved_by_user_id',
        'resolved_at',
        'resolution_notes',
    ];

    protected function casts(): array
    {
        return [
            'expected_amount_minor' => 'integer',
            'observed_amount_minor' => 'integer',
            'delta_minor' => 'integer',
            'details' => 'array',
            'first_detected_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'occurrence_count' => 'integer',
            'resolved_at' => 'datetime',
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

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return BelongsTo<StripeWebhookEvent, $this> */
    public function stripeWebhookEvent(): BelongsTo
    {
        return $this->belongsTo(StripeWebhookEvent::class, 'stripe_webhook_event_id');
    }

    /** @return BelongsTo<StripeSettlementObject, $this> */
    public function settlementObject(): BelongsTo
    {
        return $this->belongsTo(StripeSettlementObject::class, 'settlement_object_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }

    /** @return HasMany<FinancialAdjustment, $this> */
    public function adjustments(): HasMany
    {
        return $this->hasMany(FinancialAdjustment::class, 'reconciliation_exception_id');
    }
}
