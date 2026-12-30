<?php

namespace App\Domains\Payment\Models;

use App\Domains\Booking\Models\Booking;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Strictly append-only line item belonging to a monthly settlement statement (Spec 028, F4).
 *
 * @property int $id
 * @property int $statement_id
 * @property int $line_number
 * @property int|null $booking_id
 * @property string|null $booking_reference
 * @property int|null $ledger_entry_id
 * @property int|null $settlement_object_id
 * @property string $line_type
 * @property string $direction
 * @property int $amount_minor
 * @property string $currency
 * @property string $provenance
 * @property string $description
 * @property Carbon $effective_at
 * @property Carbon|null $created_at
 */
class SettlementStatementLine extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'statement_id',
        'line_number',
        'booking_id',
        'booking_reference',
        'ledger_entry_id',
        'settlement_object_id',
        'line_type',
        'direction',
        'amount_minor',
        'currency',
        'provenance',
        'description',
        'effective_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'line_number' => 'integer',
            'amount_minor' => 'integer',
            'effective_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    /** @return BelongsTo<SettlementStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(SettlementStatement::class, 'statement_id');
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return BelongsTo<SupplierEarningLedgerEntry, $this> */
    public function ledgerEntry(): BelongsTo
    {
        return $this->belongsTo(SupplierEarningLedgerEntry::class, 'ledger_entry_id');
    }

    /** @return BelongsTo<StripeSettlementObject, $this> */
    public function settlementObject(): BelongsTo
    {
        return $this->belongsTo(StripeSettlementObject::class, 'settlement_object_id');
    }
}
