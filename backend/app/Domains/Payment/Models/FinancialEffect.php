<?php

namespace App\Domains\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancialEffect extends Model
{
    public const TYPE_CHARGE = 'charge';

    public const TYPE_REFUND = 'refund';

    protected $table = 'provider_effects';

    protected $fillable = [
        'provider_account',
        'livemode',
        'type',
        'provider_id',
        'booking_id',
        'payment_id',
        'ledger_entry_id',
        'charge_effect_id',
        'amount',
        'currency',
    ];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'livemode' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<FinancialLedgerEntry, $this> */
    public function ledgerEntry(): BelongsTo
    {
        return $this->belongsTo(FinancialLedgerEntry::class);
    }
}
