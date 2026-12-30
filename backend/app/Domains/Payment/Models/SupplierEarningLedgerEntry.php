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
 * Strictly append-only supplier earnings and settlement ledger entry (Spec 028, F1).
 *
 * @property int $id
 * @property int $partner_id
 * @property int|null $booking_id
 * @property int|null $commission_snapshot_id
 * @property int|null $provider_effect_id
 * @property int|null $settlement_object_id
 * @property int|null $adjustment_id
 * @property int|null $reverses_entry_id
 * @property string $entry_type
 * @property string $direction
 * @property string $balance_bucket
 * @property int $amount_minor
 * @property string $currency
 * @property int $minor_unit_exponent
 * @property string $provenance
 * @property string $idempotency_key
 * @property string $actor_type
 * @property int|null $actor_user_id
 * @property string $description
 * @property Carbon $effective_at
 * @property Carbon|null $created_at
 */
class SupplierEarningLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    public const DIRECTION_CREDIT = 'credit';

    public const DIRECTION_DEBIT = 'debit';

    public const DIRECTIONS = [
        self::DIRECTION_CREDIT,
        self::DIRECTION_DEBIT,
    ];

    public const BUCKET_PENDING_EARNINGS = 'pending_earnings';

    public const BUCKET_AVAILABLE_EARNINGS = 'available_earnings';

    public const BUCKET_HELD_DISPUTE = 'held_dispute';

    public const BUCKET_TRANSFERRED_TO_CONNECT = 'transferred_to_connect';

    public const BUCKET_SETTLED_BANK_PAYOUT = 'settled_bank_payout';

    public const BUCKET_PLATFORM_OBLIGATION = 'platform_obligation';

    public const BALANCE_BUCKETS = [
        self::BUCKET_PENDING_EARNINGS,
        self::BUCKET_AVAILABLE_EARNINGS,
        self::BUCKET_HELD_DISPUTE,
        self::BUCKET_TRANSFERRED_TO_CONNECT,
        self::BUCKET_SETTLED_BANK_PAYOUT,
        self::BUCKET_PLATFORM_OBLIGATION,
    ];

    public const PROVENANCE_VERIFIED_PROVIDER_EFFECT = 'verified_provider_effect';

    public const PROVENANCE_LEGACY_RECORDED = 'legacy_recorded';

    public const PROVENANCE_APPROVED_MANUAL_ADJUSTMENT = 'approved_manual_adjustment';

    public const PROVENANCES = [
        self::PROVENANCE_VERIFIED_PROVIDER_EFFECT,
        self::PROVENANCE_LEGACY_RECORDED,
        self::PROVENANCE_APPROVED_MANUAL_ADJUSTMENT,
    ];

    public const ENTRY_TYPES = [
        'booking_gross_earning',
        'booking_supplier_discount',
        'booking_commission',
        'booking_tax_withholding',
        'refund_principal',
        'refund_commission_reversal',
        'transfer_to_connect',
        'transfer_reversal',
        'bank_payout_settled',
        'dispute_hold',
        'dispute_release',
        'dispute_loss',
        'dispute_fee',
        'manual_adjustment',
        'reversal',
    ];

    public const ACTOR_TYPES = [
        'system',
        'webhook',
        'reconciliation',
        'admin',
    ];

    protected $fillable = [
        'partner_id',
        'booking_id',
        'commission_snapshot_id',
        'provider_effect_id',
        'settlement_object_id',
        'adjustment_id',
        'reverses_entry_id',
        'entry_type',
        'direction',
        'balance_bucket',
        'amount_minor',
        'currency',
        'minor_unit_exponent',
        'provenance',
        'idempotency_key',
        'actor_type',
        'actor_user_id',
        'description',
        'effective_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'minor_unit_exponent' => 'integer',
            'effective_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => false);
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

    /** @return BelongsTo<BookingCommissionSnapshot, $this> */
    public function commissionSnapshot(): BelongsTo
    {
        return $this->belongsTo(BookingCommissionSnapshot::class, 'commission_snapshot_id');
    }

    /** @return BelongsTo<FinancialEffect, $this> */
    public function providerEffect(): BelongsTo
    {
        return $this->belongsTo(FinancialEffect::class, 'provider_effect_id');
    }

    /** @return BelongsTo<StripeSettlementObject, $this> */
    public function settlementObject(): BelongsTo
    {
        return $this->belongsTo(StripeSettlementObject::class, 'settlement_object_id');
    }

    /** @return BelongsTo<FinancialAdjustment, $this> */
    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(FinancialAdjustment::class, 'adjustment_id');
    }

    /** @return BelongsTo<self, $this> */
    public function reversesEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    /** @return HasMany<self, $this> */
    public function reversals(): HasMany
    {
        return $this->hasMany(self::class, 'reverses_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
