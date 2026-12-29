<?php

namespace App\Domains\Payment\Models;

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Models\Tour;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Strictly immutable 1:1 booking-time commission snapshot (Spec 028, F2).
 *
 * @property int $id
 * @property int $booking_id
 * @property int $partner_id
 * @property int $tour_id
 * @property int $commission_rule_id
 * @property string $rule_code
 * @property int $rule_version
 * @property string $rule_scope
 * @property int $rate_bps
 * @property string $commission_base_policy
 * @property string $partial_refund_policy
 * @property string $settlement_channel
 * @property string|null $destination_account_id
 * @property string $currency
 * @property int $minor_unit_exponent
 * @property int $gross_amount_minor
 * @property int $supplier_discount_minor
 * @property int $platform_discount_minor
 * @property int $tax_amount_minor
 * @property int $commission_base_minor
 * @property int $commission_amount_minor
 * @property int $net_supplier_obligation_minor
 * @property Carbon $calculated_at
 * @property Carbon|null $created_at
 */
class BookingCommissionSnapshot extends Model
{
    public const UPDATED_AT = null;

    public const CHANNEL_STRIPE_DESTINATION_CHARGE = 'stripe_destination_charge';

    public const CHANNEL_PLATFORM_HELD_UNTRANSFERRED = 'platform_held_untransferred';

    public const SETTLEMENT_CHANNELS = [
        self::CHANNEL_STRIPE_DESTINATION_CHARGE,
        self::CHANNEL_PLATFORM_HELD_UNTRANSFERRED,
    ];

    protected $fillable = [
        'booking_id',
        'partner_id',
        'tour_id',
        'commission_rule_id',
        'rule_code',
        'rule_version',
        'rule_scope',
        'rate_bps',
        'commission_base_policy',
        'partial_refund_policy',
        'settlement_channel',
        'destination_account_id',
        'currency',
        'minor_unit_exponent',
        'gross_amount_minor',
        'supplier_discount_minor',
        'platform_discount_minor',
        'tax_amount_minor',
        'commission_base_minor',
        'commission_amount_minor',
        'net_supplier_obligation_minor',
        'calculated_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'rule_version' => 'integer',
            'rate_bps' => 'integer',
            'minor_unit_exponent' => 'integer',
            'gross_amount_minor' => 'integer',
            'supplier_discount_minor' => 'integer',
            'platform_discount_minor' => 'integer',
            'tax_amount_minor' => 'integer',
            'commission_base_minor' => 'integer',
            'commission_amount_minor' => 'integer',
            'net_supplier_obligation_minor' => 'integer',
            'calculated_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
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

    /** @return BelongsTo<CommissionRule, $this> */
    public function commissionRule(): BelongsTo
    {
        return $this->belongsTo(CommissionRule::class);
    }

    /** @return HasMany<SupplierEarningLedgerEntry, $this> */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(SupplierEarningLedgerEntry::class, 'commission_snapshot_id');
    }
}
