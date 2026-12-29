<?php

namespace App\Domains\Payment\Models;

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Maker/Checker manual financial adjustment workflow record (Spec 028, F8).
 *
 * @property int $id
 * @property string $adjustment_reference
 * @property int $partner_id
 * @property int|null $booking_id
 * @property int|null $reconciliation_exception_id
 * @property string $direction
 * @property string $balance_bucket
 * @property int $amount_minor
 * @property string $currency
 * @property int $minor_unit_exponent
 * @property string $reason_code
 * @property string $rationale
 * @property string|null $supporting_reference
 * @property string $idempotency_key
 * @property string $status
 * @property int $proposed_by_user_id
 * @property Carbon $proposed_at
 * @property int|null $reviewed_by_user_id
 * @property Carbon|null $reviewed_at
 * @property string|null $review_notes
 * @property int|null $posted_ledger_entry_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class FinancialAdjustment extends Model
{
    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING_APPROVAL,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'adjustment_reference',
        'partner_id',
        'booking_id',
        'reconciliation_exception_id',
        'direction',
        'balance_bucket',
        'amount_minor',
        'currency',
        'minor_unit_exponent',
        'reason_code',
        'rationale',
        'supporting_reference',
        'idempotency_key',
        'status',
        'proposed_by_user_id',
        'proposed_at',
        'reviewed_by_user_id',
        'reviewed_at',
        'review_notes',
        'posted_ledger_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'minor_unit_exponent' => 'integer',
            'proposed_at' => 'datetime',
            'reviewed_at' => 'datetime',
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

    /** @return BelongsTo<FinancialReconciliationException, $this> */
    public function reconciliationException(): BelongsTo
    {
        return $this->belongsTo(FinancialReconciliationException::class, 'reconciliation_exception_id');
    }

    /** @return BelongsTo<User, $this> */
    public function proposedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /** @return BelongsTo<SupplierEarningLedgerEntry, $this> */
    public function postedLedgerEntry(): BelongsTo
    {
        return $this->belongsTo(SupplierEarningLedgerEntry::class, 'posted_ledger_entry_id');
    }
}
