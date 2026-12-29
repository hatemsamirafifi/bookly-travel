<?php

namespace App\Domains\Payment\Models;

use App\Domains\Partner\Models\Partner;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Versioned, non-fiscal monthly settlement statement (Spec 028, F4).
 *
 * @property int $id
 * @property string $statement_number
 * @property int $partner_id
 * @property string $currency
 * @property int $minor_unit_exponent
 * @property int $period_year
 * @property int $period_month
 * @property Carbon $period_start_utc
 * @property Carbon $period_end_exclusive_utc
 * @property int $version
 * @property string $document_type
 * @property string $document_classification
 * @property string $status
 * @property int|null $supersedes_statement_id
 * @property int|null $superseded_by_statement_id
 * @property int|null $ledger_watermark_entry_id
 * @property int $opening_balance_minor
 * @property int $gross_sales_minor
 * @property int $supplier_discounts_minor
 * @property int $commission_minor
 * @property int $tax_withheld_minor
 * @property int $refund_principal_minor
 * @property int $refund_commission_reversal_minor
 * @property int $dispute_loss_minor
 * @property int $dispute_fee_minor
 * @property int $held_dispute_minor
 * @property int $manual_adjustments_minor
 * @property int $transferred_to_connect_minor
 * @property int $settled_bank_payout_minor
 * @property int $closing_balance_minor
 * @property bool $has_open_discrepancies
 * @property string|null $content_sha256
 * @property int|null $issued_by_user_id
 * @property Carbon|null $issued_at
 * @property Carbon|null $superseded_at
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SettlementStatement extends Model
{
    public const CLASSIFICATION_NON_FISCAL = 'settlement_statement_non_fiscal';

    public const TYPE_MONTHLY = 'monthly_statement';

    public const TYPE_ADJUSTMENT = 'adjustment_statement';

    public const TYPE_CREDIT_ADJUSTMENT = 'credit_adjustment';

    public const DOCUMENT_TYPES = [
        self::TYPE_MONTHLY,
        self::TYPE_ADJUSTMENT,
        self::TYPE_CREDIT_ADJUSTMENT,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_SUPERSEDED = 'superseded';

    public const ISSUANCE_STATE_HELD_DISCREPANCY = 'held_discrepancy';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ISSUED,
        self::STATUS_SUPERSEDED,
    ];

    private const ISSUED_MUTABLE_FIELDS = [
        'status',
        'superseded_at',
        'superseded_by_statement_id',
        'updated_at',
    ];

    protected $fillable = [
        'statement_number',
        'partner_id',
        'currency',
        'minor_unit_exponent',
        'period_year',
        'period_month',
        'period_start_utc',
        'period_end_exclusive_utc',
        'version',
        'document_type',
        'document_classification',
        'status',
        'supersedes_statement_id',
        'superseded_by_statement_id',
        'ledger_watermark_entry_id',
        'opening_balance_minor',
        'gross_sales_minor',
        'supplier_discounts_minor',
        'commission_minor',
        'tax_withheld_minor',
        'refund_principal_minor',
        'refund_commission_reversal_minor',
        'dispute_loss_minor',
        'dispute_fee_minor',
        'held_dispute_minor',
        'manual_adjustments_minor',
        'transferred_to_connect_minor',
        'settled_bank_payout_minor',
        'closing_balance_minor',
        'has_open_discrepancies',
        'content_sha256',
        'issued_by_user_id',
        'issued_at',
        'superseded_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'minor_unit_exponent' => 'integer',
            'period_year' => 'integer',
            'period_month' => 'integer',
            'period_start_utc' => 'datetime',
            'period_end_exclusive_utc' => 'datetime',
            'version' => 'integer',
            'opening_balance_minor' => 'integer',
            'gross_sales_minor' => 'integer',
            'supplier_discounts_minor' => 'integer',
            'commission_minor' => 'integer',
            'tax_withheld_minor' => 'integer',
            'refund_principal_minor' => 'integer',
            'refund_commission_reversal_minor' => 'integer',
            'dispute_loss_minor' => 'integer',
            'dispute_fee_minor' => 'integer',
            'held_dispute_minor' => 'integer',
            'manual_adjustments_minor' => 'integer',
            'transferred_to_connect_minor' => 'integer',
            'settled_bank_payout_minor' => 'integer',
            'closing_balance_minor' => 'integer',
            'has_open_discrepancies' => 'boolean',
            'issued_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (SettlementStatement $statement): bool {
            $originalStatus = $statement->getOriginal('status');

            if ($originalStatus === self::STATUS_SUPERSEDED) {
                return false;
            }

            if ($originalStatus === self::STATUS_ISSUED) {
                if (
                    $statement->status !== self::STATUS_SUPERSEDED
                    || $statement->superseded_at === null
                    || $statement->superseded_by_statement_id === null
                ) {
                    return false;
                }

                $dirtyKeys = array_keys($statement->getDirty());
                if (array_diff($dirtyKeys, self::ISSUED_MUTABLE_FIELDS) !== []) {
                    return false;
                }
            }

            return true;
        });

        static::deleting(fn () => false);
    }

    public function isHeldForDiscrepancy(): bool
    {
        return $this->status === self::STATUS_DRAFT && (bool) $this->has_open_discrepancies;
    }

    public function effectiveIssuanceState(): string
    {
        return $this->isHeldForDiscrepancy()
            ? self::ISSUANCE_STATE_HELD_DISCREPANCY
            : $this->status;
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<self, $this> */
    public function supersedesStatement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_statement_id');
    }

    /** @return BelongsTo<self, $this> */
    public function supersededByStatement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_statement_id');
    }

    /** @return BelongsTo<SupplierEarningLedgerEntry, $this> */
    public function ledgerWatermarkEntry(): BelongsTo
    {
        return $this->belongsTo(SupplierEarningLedgerEntry::class, 'ledger_watermark_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    /** @return HasMany<SettlementStatementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SettlementStatementLine::class, 'statement_id');
    }
}
