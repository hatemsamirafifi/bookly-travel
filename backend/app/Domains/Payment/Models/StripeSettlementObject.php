<?php

namespace App\Domains\Payment\Models;

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Monotonically observed Stripe Connect settlement object (Spec 028, F3).
 *
 * @property int $id
 * @property string $provider_account
 * @property bool $livemode
 * @property string $object_type
 * @property string $provider_id
 * @property int|null $partner_id
 * @property int|null $booking_id
 * @property int|null $charge_effect_id
 * @property int|null $parent_object_id
 * @property string $status
 * @property int $status_rank
 * @property int $amount_minor
 * @property int|null $fee_minor
 * @property string $currency
 * @property string|null $failure_code
 * @property string|null $failure_message
 * @property Carbon|null $arrival_date
 * @property Carbon|null $evidence_due_at
 * @property string|null $source_event_id
 * @property Carbon $provider_event_created_at
 * @property bool $is_conflicting
 * @property array<string, mixed> $sanitized_facts
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class StripeSettlementObject extends Model
{
    public const TYPE_TRANSFER = 'transfer';

    public const TYPE_TRANSFER_REVERSAL = 'transfer_reversal';

    public const TYPE_APPLICATION_FEE = 'application_fee';

    public const TYPE_APPLICATION_FEE_REFUND = 'application_fee_refund';

    public const TYPE_PAYOUT = 'payout';

    public const TYPE_DISPUTE = 'dispute';

    public const OBJECT_TYPES = [
        self::TYPE_TRANSFER,
        self::TYPE_TRANSFER_REVERSAL,
        self::TYPE_APPLICATION_FEE,
        self::TYPE_APPLICATION_FEE_REFUND,
        self::TYPE_PAYOUT,
        self::TYPE_DISPUTE,
    ];

    protected $fillable = [
        'provider_account',
        'livemode',
        'object_type',
        'provider_id',
        'partner_id',
        'booking_id',
        'charge_effect_id',
        'parent_object_id',
        'status',
        'status_rank',
        'amount_minor',
        'fee_minor',
        'currency',
        'failure_code',
        'failure_message',
        'arrival_date',
        'evidence_due_at',
        'source_event_id',
        'provider_event_created_at',
        'is_conflicting',
        'sanitized_facts',
    ];

    protected function casts(): array
    {
        return [
            'livemode' => 'boolean',
            'status_rank' => 'integer',
            'amount_minor' => 'integer',
            'fee_minor' => 'integer',
            'arrival_date' => 'date',
            'evidence_due_at' => 'datetime',
            'provider_event_created_at' => 'datetime',
            'is_conflicting' => 'boolean',
            'sanitized_facts' => 'array',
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

    /** @return BelongsTo<FinancialEffect, $this> */
    public function chargeEffect(): BelongsTo
    {
        return $this->belongsTo(FinancialEffect::class, 'charge_effect_id');
    }

    /** @return BelongsTo<self, $this> */
    public function parentObject(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_object_id');
    }

    /** @return HasMany<self, $this> */
    public function childObjects(): HasMany
    {
        return $this->hasMany(self::class, 'parent_object_id');
    }

    /** @return HasMany<SupplierEarningLedgerEntry, $this> */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(SupplierEarningLedgerEntry::class, 'settlement_object_id');
    }
}
