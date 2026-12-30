<?php

namespace App\Domains\Payment\Services;

use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Support\CurrencyPrecision;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Read-only, currency-segregated supplier earnings balance and booking breakdown
 * projections (Spec 028, F1).
 *
 * Guarantees:
 *   - Zero DB writes, zero Stripe API calls, zero floats.
 *   - Strictly partitioned by ISO 4217 currency (zero cross-currency grand totals).
 *   - Lossless base-10 integer string serialization (BCMath).
 *   - Unknown currencies fail closed (minor_unit_exponent = null, balances = null).
 *   - Canonical 8|8 historical recovery gaps surfaced read-only as `incomplete`.
 */
final class SupplierEarningsProjectionService
{
    public const COVERAGE_COMPLETE = 'complete';

    public const COVERAGE_NO_ACTIVITY = 'no_activity';

    public const COVERAGE_INCOMPLETE = 'incomplete';

    /**
     * @return array<string, mixed>
     */
    public function partnerBalances(
        int $partnerId,
        ?CarbonImmutable $fromUtc = null,
        ?CarbonImmutable $toExclusiveUtc = null,
        ?string $currencyFilter = null,
    ): array {
        return $this->inReadSnapshot(function () use ($partnerId, $fromUtc, $toExclusiveUtc, $currencyFilter): array {
            $query = DB::table('supplier_earning_ledger_entries')
                ->selectRaw('currency, balance_bucket, direction, provenance, SUM(amount_minor)::text AS total_minor')
                ->where('partner_id', $partnerId)
                ->groupBy('currency', 'balance_bucket', 'direction', 'provenance')
                ->orderBy('currency');

            if ($fromUtc !== null) {
                $query->where('effective_at', '>=', $fromUtc->utc());
            }

            if ($toExclusiveUtc !== null) {
                $query->where('effective_at', '<', $toExclusiveUtc->utc());
            }

            if ($currencyFilter !== null) {
                $normalizedFilter = CurrencyPrecision::normalize($currencyFilter);
                if ($normalizedFilter === null) {
                    return [
                        'data' => [
                            'coverage' => self::COVERAGE_INCOMPLETE,
                            'coverage_reasons' => ['unsupported_currency'],
                            'currencies' => [],
                        ],
                        'meta' => [
                            'date_basis' => 'recorded_utc',
                            'transfer_is_not_payout_notice' => true,
                        ],
                    ];
                }
                $query->where('currency', $normalizedFilter);
            }

            $rows = $query->get();
            $coverageReasons = [];

            if ($this->hasUnresolvedRecoveryEvent($partnerId)) {
                $coverageReasons['unresolved_recovery_event'] = true;
            }

            if ($rows->isEmpty()) {
                $reasons = array_keys($coverageReasons);
                sort($reasons);

                return [
                    'data' => [
                        'coverage' => $reasons === [] ? self::COVERAGE_NO_ACTIVITY : self::COVERAGE_INCOMPLETE,
                        'coverage_reasons' => $reasons,
                        'currencies' => [],
                    ],
                    'meta' => [
                        'date_basis' => 'recorded_utc',
                        'transfer_is_not_payout_notice' => true,
                    ],
                ];
            }

            /** @var array<string, array{balances: array<string, string>, provenance: array<string, string>, exponent: ?int}> $grouped */
            $grouped = [];

            foreach ($rows as $row) {
                $rawCurrency = (string) $row->currency;
                $currency = CurrencyPrecision::normalize($rawCurrency) ?? trim($rawCurrency);
                $exponent = CurrencyPrecision::minorUnitExponent($rawCurrency);

                if (! isset($grouped[$currency])) {
                    $grouped[$currency] = [
                        'exponent' => $exponent,
                        'balances' => [
                            SupplierEarningLedgerEntry::BUCKET_PENDING_EARNINGS => '0',
                            SupplierEarningLedgerEntry::BUCKET_AVAILABLE_EARNINGS => '0',
                            SupplierEarningLedgerEntry::BUCKET_HELD_DISPUTE => '0',
                            SupplierEarningLedgerEntry::BUCKET_TRANSFERRED_TO_CONNECT => '0',
                            SupplierEarningLedgerEntry::BUCKET_SETTLED_BANK_PAYOUT => '0',
                            SupplierEarningLedgerEntry::BUCKET_PLATFORM_OBLIGATION => '0',
                        ],
                        'provenance' => [
                            SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT => '0',
                            SupplierEarningLedgerEntry::PROVENANCE_LEGACY_RECORDED => '0',
                            SupplierEarningLedgerEntry::PROVENANCE_APPROVED_MANUAL_ADJUSTMENT => '0',
                        ],
                    ];
                }

                if ($exponent === null) {
                    $coverageReasons['unsupported_currency'] = true;

                    continue;
                }

                $amount = (string) $row->total_minor;
                $signedDelta = $row->direction === SupplierEarningLedgerEntry::DIRECTION_CREDIT
                    ? $amount
                    : bcmul($amount, '-1', 0);

                $bucket = (string) $row->balance_bucket;
                if (isset($grouped[$currency]['balances'][$bucket])) {
                    $grouped[$currency]['balances'][$bucket] = bcadd(
                        $grouped[$currency]['balances'][$bucket],
                        $signedDelta,
                        0,
                    );
                }

                $provenance = (string) $row->provenance;
                if (isset($grouped[$currency]['provenance'][$provenance])) {
                    $grouped[$currency]['provenance'][$provenance] = bcadd(
                        $grouped[$currency]['provenance'][$provenance],
                        $signedDelta,
                        0,
                    );
                }
            }

            ksort($grouped);
            $currencies = [];
            foreach ($grouped as $currency => $data) {
                if ($data['exponent'] === null) {
                    $currencies[] = [
                        'currency' => $currency,
                        'minor_unit_exponent' => null,
                        'balances' => null,
                        'provenance_breakdown' => null,
                    ];

                    continue;
                }

                $currencies[] = [
                    'currency' => $currency,
                    'minor_unit_exponent' => $data['exponent'],
                    'balances' => [
                        'pending_earnings_minor' => $data['balances'][SupplierEarningLedgerEntry::BUCKET_PENDING_EARNINGS],
                        'available_earnings_minor' => $data['balances'][SupplierEarningLedgerEntry::BUCKET_AVAILABLE_EARNINGS],
                        'held_dispute_minor' => $data['balances'][SupplierEarningLedgerEntry::BUCKET_HELD_DISPUTE],
                        'transferred_to_connect_minor' => $data['balances'][SupplierEarningLedgerEntry::BUCKET_TRANSFERRED_TO_CONNECT],
                        'settled_bank_payout_minor' => $data['balances'][SupplierEarningLedgerEntry::BUCKET_SETTLED_BANK_PAYOUT],
                        'platform_obligation_minor' => $data['balances'][SupplierEarningLedgerEntry::BUCKET_PLATFORM_OBLIGATION],
                    ],
                    'provenance_breakdown' => [
                        'verified_provider_effect_minor' => $data['provenance'][SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT],
                        'legacy_recorded_minor' => $data['provenance'][SupplierEarningLedgerEntry::PROVENANCE_LEGACY_RECORDED],
                        'approved_manual_adjustment_minor' => $data['provenance'][SupplierEarningLedgerEntry::PROVENANCE_APPROVED_MANUAL_ADJUSTMENT],
                    ],
                ];
            }

            $reasons = array_keys($coverageReasons);
            sort($reasons);

            return [
                'data' => [
                    'coverage' => $reasons === [] ? self::COVERAGE_COMPLETE : self::COVERAGE_INCOMPLETE,
                    'coverage_reasons' => $reasons,
                    'currencies' => $currencies,
                ],
                'meta' => [
                    'date_basis' => 'recorded_utc',
                    'from' => $fromUtc?->toDateString(),
                    'to_exclusive' => $toExclusiveUtc?->toDateString(),
                    'transfer_is_not_payout_notice' => true,
                ],
            ];
        });
    }

    /**
     * Zero-PII per-booking financial breakdown derived strictly from immutable
     * BookingCommissionSnapshot and append-only supplier_earning_ledger_entries.
     *
     * Returns null for pre-Phase-F bookings without a snapshot (OC-F-07).
     *
     * @return array<string, mixed>|null
     */
    public function bookingBreakdown(int $bookingId): ?array
    {
        $snapshot = BookingCommissionSnapshot::query()
            ->where('booking_id', $bookingId)
            ->first();

        if ($snapshot === null) {
            return null;
        }

        $rows = DB::table('supplier_earning_ledger_entries')
            ->selectRaw('entry_type, direction, SUM(amount_minor)::text AS total_minor')
            ->where('booking_id', $bookingId)
            ->groupBy('entry_type', 'direction')
            ->get();

        $gross = '0';
        $supplierDiscount = '0';
        $taxWithheld = '0';
        $commission = '0';
        $refundPrincipal = '0';
        $refundCommissionReversal = '0';
        $disputeHold = '0';
        $disputeLoss = '0';
        $disputeFee = '0';
        $manualAdjustment = '0';

        foreach ($rows as $row) {
            $amount = (string) $row->total_minor;
            $type = (string) $row->entry_type;
            $dir = (string) $row->direction;

            match ($type) {
                'booking_gross_earning' => $gross = bcadd($gross, $amount, 0),
                'booking_supplier_discount' => $supplierDiscount = bcadd($supplierDiscount, $amount, 0),
                'booking_tax_withholding' => $taxWithheld = bcadd($taxWithheld, $amount, 0),
                'booking_commission' => $commission = bcadd($commission, $amount, 0),
                'refund_principal' => $refundPrincipal = bcadd($refundPrincipal, $amount, 0),
                'refund_commission_reversal' => $refundCommissionReversal = bcadd($refundCommissionReversal, $amount, 0),
                'dispute_hold' => $dir === SupplierEarningLedgerEntry::DIRECTION_CREDIT
                    ? $disputeHold = bcadd($disputeHold, $amount, 0)
                    : null,
                'dispute_release' => $dir === SupplierEarningLedgerEntry::DIRECTION_DEBIT
                    ? $disputeHold = bcsub($disputeHold, $amount, 0)
                    : null,
                'dispute_loss' => [
                    $disputeLoss = bcadd($disputeLoss, $amount, 0),
                    $disputeHold = bcsub($disputeHold, $amount, 0),
                ],
                'dispute_fee' => $disputeFee = bcadd($disputeFee, $amount, 0),
                'manual_adjustment' => $manualAdjustment = $dir === SupplierEarningLedgerEntry::DIRECTION_CREDIT
                    ? bcadd($manualAdjustment, $amount, 0)
                    : bcsub($manualAdjustment, $amount, 0),
                default => null,
            };
        }

        if (bccomp($disputeHold, '0', 0) < 0) {
            $disputeHold = '0';
        }

        // Exact BCMath net supplier earnings derivation (zero floats).
        $net = $gross;
        $net = bcsub($net, $supplierDiscount, 0);
        $net = bcsub($net, $taxWithheld, 0);
        $net = bcsub($net, $commission, 0);
        $net = bcsub($net, $refundPrincipal, 0);
        $net = bcadd($net, $refundCommissionReversal, 0);
        $net = bcsub($net, $disputeLoss, 0);
        $net = bcsub($net, $disputeFee, 0);
        $net = bcadd($net, $manualAdjustment, 0);

        return [
            'booking_id' => (int) $snapshot->booking_id,
            'partner_id' => (int) $snapshot->partner_id,
            'currency' => CurrencyPrecision::normalize($snapshot->currency) ?? trim($snapshot->currency),
            'minor_unit_exponent' => (int) $snapshot->minor_unit_exponent,
            'settlement_channel' => $snapshot->settlement_channel,
            'provenance' => SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT,
            'amounts' => [
                'gross_minor' => $gross,
                'supplier_discount_minor' => $supplierDiscount,
                'platform_discount_minor' => (string) (int) $snapshot->platform_discount_minor,
                'tax_withheld_minor' => $taxWithheld,
                'commission_minor' => $commission,
                'refund_principal_minor' => $refundPrincipal,
                'refund_commission_reversal_minor' => $refundCommissionReversal,
                'dispute_hold_minor' => $disputeHold,
                'dispute_loss_minor' => $disputeLoss,
                'dispute_fee_minor' => $disputeFee,
                'manual_adjustment_minor' => $manualAdjustment,
                'net_supplier_earnings_minor' => $net,
            ],
        ];
    }

    private function hasUnresolvedRecoveryEvent(int $partnerId): bool
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return false;
        }

        return DB::table('stripe_webhook_events')
            ->whereNull('processed_at')
            ->whereRaw(
                "((financial_facts->>'booking_id') ~ '^[0-9]+$' AND (financial_facts->>'booking_id')::bigint IN (SELECT booking_id FROM booking_commission_snapshots WHERE partner_id = ?))",
                [$partnerId],
            )
            ->exists();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inReadSnapshot(callable $callback): mixed
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() === 0) {
            return DB::transaction(function () use ($callback): mixed {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

                return $callback();
            });
        }

        return $callback();
    }
}
