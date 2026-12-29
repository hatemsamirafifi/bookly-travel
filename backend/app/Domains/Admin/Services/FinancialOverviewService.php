<?php

namespace App\Domains\Admin\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payment\Models\FinancialLedgerEntry;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Support\CurrencyPrecision;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Financial overview + reconciliation + ledger export (Admin 2.0, T-C01;
 * remediated in Spec 028 F8 / FR-F8-06).
 *
 * All monetary math stays in integer minor units (BCMath, zero floats). The
 * legacy `summary()` keeps its EUR compatibility keys for FinancialOverviewPage
 * while `currencySegregatedSummary()` provides the lossless per-currency
 * projection. Both charge and capture payment rows are counted. The ledger
 * export requires `export_financial_reports` OR `view_all_analytics` (legacy
 * compatibility) and writes an immutable `finance.export` governance audit
 * entry.
 */
class FinancialOverviewService
{
    public const DEFAULT_CURRENCY = 'EUR';

    public const FALLBACK_COMMISSION_BPS = 1500;

    private const CASHABLE_BOOKING_STATUSES = [
        Booking::STATUS_CONFIRMED,
        Booking::STATUS_COMPLETED,
    ];

    private const RECONCILIATION_BOOKING_STATUSES = [
        Booking::STATUS_CONFIRMED,
        Booking::STATUS_COMPLETED,
        Booking::STATUS_CANCELLED,
    ];

    /**
     * Real Stripe rows use `charge`; legacy fixtures also use `capture`.
     *
     * @var list<string>
     */
    private const CAPTURED_PAYMENT_TYPES = ['charge', 'capture'];

    public const COVERAGE_COMPLETE = 'complete';

    public const COVERAGE_NO_ACTIVITY = 'no_activity';

    public const COVERAGE_INCOMPLETE = 'incomplete';

    public const LEDGER_COLUMNS = [
        'id',
        'booking_reference',
        'payment_id',
        'entry_type',
        'amount',
        'currency',
        'actor',
        'description',
        'created_at',
    ];

    public function __construct(
        private readonly GovernanceAuditService $audit,
        private readonly AdminAuthorizationService $authz,
    ) {}

    public function canView(User $user): bool
    {
        return $this->authz->can($user, 'view_finances')
            || $this->authz->can($user, 'view_all_analytics');
    }

    /**
     * Integer-cent financial totals (plus formatted EUR strings) for the
     * Financial Overview page. `dateFrom`/`dateTo` are inclusive
     * `created_at` bounds applied to bookings, payments and ledger entries.
     *
     * @return array<string, int|string>
     */
    public function summary(?string $dateFrom = null, ?string $dateTo = null): array
    {
        $grossBookingValueCents = (int) Booking::query()
            ->whereIn('status', self::CASHABLE_BOOKING_STATUSES)
            ->where(fn (Builder $query) => $this->applyDateFilter($query, $dateFrom, $dateTo))
            ->sum('total_price');

        $capturedPaymentsCents = (int) Payment::query()
            ->whereIn('type', self::CAPTURED_PAYMENT_TYPES)
            ->where('status', 'succeeded')
            ->where(fn (Builder $query) => $this->applyDateFilter($query, $dateFrom, $dateTo))
            ->sum('amount');

        $refundedAmountCents = (int) Payment::query()
            ->where('type', 'refund')
            ->where('status', 'succeeded')
            ->where(fn (Builder $query) => $this->applyDateFilter($query, $dateFrom, $dateTo))
            ->sum('amount');

        $commissionFromLedgerCents = (int) FinancialLedgerEntry::query()
            ->where('entry_type', 'commission')
            ->where(fn (Builder $query) => $this->applyDateFilter($query, $dateFrom, $dateTo))
            ->sum('amount');

        $platformCommissionCents = $commissionFromLedgerCents > 0
            ? $commissionFromLedgerCents
            : (int) $this->fallbackCommissionMinor($grossBookingValueCents);

        $partnerPayoutLiabilityCents = max(
            0,
            $capturedPaymentsCents - $refundedAmountCents - $platformCommissionCents,
        );

        $failedPaymentsCount = (int) Payment::query()
            ->where('status', 'failed')
            ->where(fn (Builder $query) => $this->applyDateFilter($query, $dateFrom, $dateTo))
            ->count();

        return [
            'currency' => self::DEFAULT_CURRENCY,
            'gross_booking_value_cents' => $grossBookingValueCents,
            'gross_booking_value' => Booking::formatPrice($grossBookingValueCents, self::DEFAULT_CURRENCY),
            'captured_payments_cents' => $capturedPaymentsCents,
            'captured_payments' => Booking::formatPrice($capturedPaymentsCents, self::DEFAULT_CURRENCY),
            'refunded_amount_cents' => $refundedAmountCents,
            'refunded_amount' => Booking::formatPrice($refundedAmountCents, self::DEFAULT_CURRENCY),
            'platform_commission_cents' => $platformCommissionCents,
            'platform_commission' => Booking::formatPrice($platformCommissionCents, self::DEFAULT_CURRENCY),
            'partner_payout_liability_cents' => $partnerPayoutLiabilityCents,
            'partner_payout_liability' => Booking::formatPrice($partnerPayoutLiabilityCents, self::DEFAULT_CURRENCY),
            'failed_payments_count' => $failedPaymentsCount,
        ];
    }

    /**
     * Currency-segregated, integer-exact financial projection (FR-F8-06).
     *
     * Groups strictly by ISO 4217 currency with zero cross-currency sums.
     * Monetary fields are lossless base-10 integer strings. Unknown currency
     * codes return `minor_unit_exponent = null`, `coverage = incomplete`,
     * `coverage_reasons = ['unsupported_currency']` and null monetary totals.
     *
     * @return array{
     *     coverage: string,
     *     coverage_reasons: list<string>,
     *     currencies: list<array<string, mixed>>
     * }
     */
    public function currencySegregatedSummary(?string $dateFrom = null, ?string $dateTo = null): array
    {
        /** @var array<string, array{
         *     gross: string,
         *     captured: string,
         *     refunded: string,
         *     has_snapshots: bool,
         *     commission: string,
         *     failed_count: int,
         *     transferred: string,
         *     settled: string,
         *     held_dispute: string,
         *     platform_obligation: string
         * }> $grouped
         */
        $grouped = [];

        $ensure = function (string $currency) use (&$grouped): void {
            if (isset($grouped[$currency])) {
                return;
            }

            $grouped[$currency] = [
                'gross' => '0',
                'captured' => '0',
                'refunded' => '0',
                'has_snapshots' => false,
                'commission' => '0',
                'failed_count' => 0,
                'transferred' => '0',
                'settled' => '0',
                'held_dispute' => '0',
                'platform_obligation' => '0',
            ];
        };

        $bookingQuery = DB::table('bookings')
            ->selectRaw('currency, SUM(total_price)::text AS total_minor')
            ->whereIn('status', self::CASHABLE_BOOKING_STATUSES)
            ->groupBy('currency');
        $this->applyRawDateFilter($bookingQuery, $dateFrom, $dateTo);

        foreach ($bookingQuery->get() as $row) {
            $currency = $this->normalizeGroupCurrency((string) $row->currency);
            $ensure($currency);
            $grouped[$currency]['gross'] = bcadd($grouped[$currency]['gross'], (string) $row->total_minor, 0);
        }

        $capturedQuery = DB::table('payments')
            ->selectRaw('currency, SUM(amount)::text AS total_minor')
            ->whereIn('type', self::CAPTURED_PAYMENT_TYPES)
            ->where('status', 'succeeded')
            ->groupBy('currency');
        $this->applyRawDateFilter($capturedQuery, $dateFrom, $dateTo);

        foreach ($capturedQuery->get() as $row) {
            $currency = $this->normalizeGroupCurrency((string) $row->currency);
            $ensure($currency);
            $grouped[$currency]['captured'] = bcadd($grouped[$currency]['captured'], (string) $row->total_minor, 0);
        }

        $refundedQuery = DB::table('payments')
            ->selectRaw('currency, SUM(amount)::text AS total_minor')
            ->where('type', 'refund')
            ->where('status', 'succeeded')
            ->groupBy('currency');
        $this->applyRawDateFilter($refundedQuery, $dateFrom, $dateTo);

        foreach ($refundedQuery->get() as $row) {
            $currency = $this->normalizeGroupCurrency((string) $row->currency);
            $ensure($currency);
            $grouped[$currency]['refunded'] = bcadd($grouped[$currency]['refunded'], (string) $row->total_minor, 0);
        }

        $snapshotQuery = DB::table('booking_commission_snapshots')
            ->selectRaw('currency, SUM(commission_amount_minor)::text AS total_minor, COUNT(*)::int AS row_count')
            ->groupBy('currency');
        $this->applyRawDateFilter($snapshotQuery, $dateFrom, $dateTo);

        foreach ($snapshotQuery->get() as $row) {
            $currency = $this->normalizeGroupCurrency((string) $row->currency);
            $ensure($currency);
            $grouped[$currency]['has_snapshots'] = true;
            $grouped[$currency]['commission'] = bcadd($grouped[$currency]['commission'], (string) $row->total_minor, 0);
        }

        $failedQuery = DB::table('payments')
            ->selectRaw('currency, COUNT(*)::int AS failed_count')
            ->where('status', 'failed')
            ->groupBy('currency');
        $this->applyRawDateFilter($failedQuery, $dateFrom, $dateTo);

        foreach ($failedQuery->get() as $row) {
            $currency = $this->normalizeGroupCurrency((string) $row->currency);
            $ensure($currency);
            $grouped[$currency]['failed_count'] += (int) $row->failed_count;
        }

        $bucketColumnMap = [
            SupplierEarningLedgerEntry::BUCKET_TRANSFERRED_TO_CONNECT => 'transferred',
            SupplierEarningLedgerEntry::BUCKET_SETTLED_BANK_PAYOUT => 'settled',
            SupplierEarningLedgerEntry::BUCKET_HELD_DISPUTE => 'held_dispute',
            SupplierEarningLedgerEntry::BUCKET_PLATFORM_OBLIGATION => 'platform_obligation',
        ];

        $ledgerQuery = DB::table('supplier_earning_ledger_entries')
            ->selectRaw('currency, balance_bucket, direction, SUM(amount_minor)::text AS total_minor')
            ->whereIn('balance_bucket', array_keys($bucketColumnMap))
            ->groupBy('currency', 'balance_bucket', 'direction');
        $this->applyRawDateFilter($ledgerQuery, $dateFrom, $dateTo);

        foreach ($ledgerQuery->get() as $row) {
            $currency = $this->normalizeGroupCurrency((string) $row->currency);
            $ensure($currency);
            $amount = (string) $row->total_minor;
            $signed = $row->direction === SupplierEarningLedgerEntry::DIRECTION_CREDIT
                ? $amount
                : bcmul($amount, '-1', 0);
            $field = $bucketColumnMap[(string) $row->balance_bucket] ?? null;
            if ($field === null) {
                continue;
            }
            $grouped[$currency][$field] = bcadd($grouped[$currency][$field], $signed, 0);
        }

        ksort($grouped);

        $coverageReasons = [];
        $currencies = [];

        foreach ($grouped as $currency => $data) {
            $exponent = CurrencyPrecision::minorUnitExponent($currency);

            if ($exponent === null) {
                $coverageReasons['unsupported_currency'] = true;
                $currencies[] = [
                    'currency' => $currency,
                    'minor_unit_exponent' => null,
                    'coverage' => self::COVERAGE_INCOMPLETE,
                    'coverage_reasons' => ['unsupported_currency'],
                    'gross_booking_value_minor' => null,
                    'captured_payments_minor' => null,
                    'refunded_amount_minor' => null,
                    'platform_commission_minor' => null,
                    'partner_payout_liability_minor' => null,
                    'transferred_to_connect_minor' => null,
                    'settled_bank_payout_minor' => null,
                    'held_dispute_minor' => null,
                    'platform_obligation_minor' => null,
                    'failed_payments_count' => $data['failed_count'],
                ];

                continue;
            }

            $commission = $data['has_snapshots']
                ? $data['commission']
                : $this->fallbackCommissionMinor($data['gross']);

            $liability = bcsub(bcsub($data['captured'], $data['refunded'], 0), $commission, 0);
            if (bccomp($liability, '0', 0) < 0) {
                $liability = '0';
            }

            $currencies[] = [
                'currency' => $currency,
                'minor_unit_exponent' => $exponent,
                'coverage' => self::COVERAGE_COMPLETE,
                'coverage_reasons' => [],
                'gross_booking_value_minor' => $data['gross'],
                'captured_payments_minor' => $data['captured'],
                'refunded_amount_minor' => $data['refunded'],
                'platform_commission_minor' => $commission,
                'partner_payout_liability_minor' => $liability,
                'transferred_to_connect_minor' => $data['transferred'],
                'settled_bank_payout_minor' => $data['settled'],
                'held_dispute_minor' => $data['held_dispute'],
                'platform_obligation_minor' => $data['platform_obligation'],
                'failed_payments_count' => $data['failed_count'],
            ];
        }

        $reasons = array_keys($coverageReasons);
        sort($reasons);

        if ($grouped === []) {
            $coverage = self::COVERAGE_NO_ACTIVITY;
        } elseif ($reasons !== []) {
            $coverage = self::COVERAGE_INCOMPLETE;
        } else {
            $coverage = self::COVERAGE_COMPLETE;
        }

        return [
            'coverage' => $coverage,
            'coverage_reasons' => $reasons,
            'currencies' => $currencies,
        ];
    }

    /**
     * Lossless BCMath half-up fallback commission (basis points → minor units).
     * Example: 10001 @ 1500 bps = 1500; 10005 @ 1500 bps = 1501.
     */
    private function fallbackCommissionMinor(int|string $grossMinor): string
    {
        return bcdiv(
            bcadd(
                bcmul((string) $grossMinor, (string) self::FALLBACK_COMMISSION_BPS, 0),
                '5000',
                0,
            ),
            '10000',
            0,
        );
    }

    private function normalizeGroupCurrency(string $currency): string
    {
        return CurrencyPrecision::normalize($currency) ?? strtoupper(trim($currency));
    }

    private function applyRawDateFilter(
        QueryBuilder $query,
        ?string $dateFrom,
        ?string $dateTo,
    ): void {
        $query->when(
            ! empty($dateFrom),
            fn (QueryBuilder $q) => $q->whereDate('created_at', '>=', $dateFrom),
        )->when(
            ! empty($dateTo),
            fn (QueryBuilder $q) => $q->whereDate('created_at', '<=', $dateTo),
        );
    }

    /**
     * Reconcile bookings (confirmed/completed/cancelled) against payment and
     * ledger state. Data comes from three sources:
     * `bookings` (booking_total_cents), `payments` (succeeded capture/refund
     * sums) and `financial_ledger_entries` (net = debits − credits).
     *
     * @return array{
     *     total_checked: int,
     *     matched_count: int,
     *     discrepancies: list<array{
     *         booking_reference: string,
     *         issue: string,
     *         booking_total_cents: int,
     *         payment_total_cents: int,
     *         ledger_net_cents: int,
     *     }>
     * }
     */
    public function reconciliationReport(?string $dateFrom = null, ?string $dateTo = null): array
    {
        $paymentsByBooking = Payment::query()
            ->selectRaw("booking_id, SUM(CASE WHEN type IN ('charge', 'capture') AND status = 'succeeded' THEN amount ELSE 0 END) as captured_total, SUM(CASE WHEN type = 'refund' AND status = 'succeeded' THEN amount ELSE 0 END) as refunded_total")
            ->groupBy('booking_id')
            ->get()
            ->keyBy('booking_id');

        $ledgerByBooking = FinancialLedgerEntry::query()
            ->selectRaw("booking_id, SUM(CASE WHEN entry_type = 'debit' THEN amount WHEN entry_type = 'credit' THEN -amount ELSE 0 END) as ledger_net")
            ->groupBy('booking_id')
            ->get()
            ->keyBy('booking_id');

        $totalChecked = 0;
        $matchedCount = 0;
        $discrepancies = [];

        Booking::query()
            ->whereIn('status', self::RECONCILIATION_BOOKING_STATUSES)
            ->where(fn (Builder $query) => $this->applyDateFilter($query, $dateFrom, $dateTo))
            ->get()
            ->each(function (Booking $booking) use ($paymentsByBooking, $ledgerByBooking, &$totalChecked, &$matchedCount, &$discrepancies): void {
                $totalChecked++;

                $paymentTotal = (int) ($paymentsByBooking[$booking->id]->captured_total ?? 0);
                $refundedTotal = (int) ($paymentsByBooking[$booking->id]->refunded_total ?? 0);
                $ledgerNet = (int) ($ledgerByBooking[$booking->id]->ledger_net ?? 0);

                $expectedPaymentTotal = $booking->status === Booking::STATUS_CANCELLED
                    ? $refundedTotal
                    : (int) $booking->total_price;

                $issue = null;

                if ($booking->status !== Booking::STATUS_CANCELLED && $paymentTotal === 0) {
                    $issue = 'no_succeeded_capture';
                } elseif ($paymentTotal !== $expectedPaymentTotal) {
                    $issue = 'payment_total_mismatch';
                } elseif ($ledgerNet !== $paymentTotal - $refundedTotal) {
                    $issue = 'ledger_net_mismatch';
                }

                if ($issue === null) {
                    $matchedCount++;

                    return;
                }

                $discrepancies[] = [
                    'booking_reference' => (string) $booking->reference,
                    'issue' => $issue,
                    'booking_total_cents' => (int) $booking->total_price,
                    'payment_total_cents' => $paymentTotal,
                    'ledger_net_cents' => $ledgerNet,
                ];
            });

        return [
            'total_checked' => $totalChecked,
            'matched_count' => $matchedCount,
            'discrepancies' => $discrepancies,
        ];
    }

    /**
     * CSV export of `financial_ledger_entries` (`finance.export`).
     *
     * @param  array<string, mixed>  $filters  entry_type, booking_id, date_from, date_to
     */
    public function exportLedgerCsv(User $actor, array $filters = []): string
    {
        if (! $this->canExport($actor)) {
            abort(403, 'You are not authorized to export financial ledger data.');
        }

        $rows = $this->ledgerQuery($filters)->get();

        $handle = fopen('php://temp', 'rb+');
        try {
            fputcsv($handle, self::LEDGER_COLUMNS);

            foreach ($rows as $entry) {
                fputcsv($handle, [
                    $entry->id,
                    $entry->booking->reference ?? '',
                    $entry->payment_id,
                    $entry->entry_type,
                    $entry->amount,
                    $entry->currency,
                    $entry->actor,
                    $entry->description,
                    (string) $entry->created_at,
                ]);
            }

            rewind($handle);

            $this->audit->log(
                $actor,
                'finance.export',
                null,
                null,
                null,
                ['filters' => $filters, 'row_count' => $rows->count()],
                'financial_ledger_entry',
            );

            return (string) stream_get_contents($handle);
        } finally {
            fclose($handle);
        }
    }

    public function downloadLedgerCsv(User $actor, array $filters = []): StreamedResponse
    {
        $csv = $this->exportLedgerCsv($actor, $filters);

        return response()->streamDownload(function () use ($csv): void {
            echo "\xEF\xBB\xBF";
            echo $csv;
        }, 'financial-ledger-export-' . now()->format('Ymd-His') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function canExport(User $user): bool
    {
        return $this->authz->can($user, 'export_financial_reports')
            || $this->authz->can($user, 'view_all_analytics');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<FinancialLedgerEntry>
     */
    private function ledgerQuery(array $filters): Builder
    {
        $query = FinancialLedgerEntry::query()->with('booking:id,reference');

        if (! empty($filters['entry_type']) && is_string($filters['entry_type'])) {
            $query->where('entry_type', (string) Str::of($filters['entry_type'])->trim());
        }

        if (! empty($filters['booking_id']) && is_numeric($filters['booking_id'])) {
            $query->where('booking_id', (int) $filters['booking_id']);
        }

        return $query
            ->when(! empty($filters['date_from']), fn (Builder $q) => $q->whereDate('created_at', '>=', $filters['date_from']))
            ->when(! empty($filters['date_to']), fn (Builder $q) => $q->whereDate('created_at', '<=', $filters['date_to']))
            ->orderBy('created_at')
            ->orderBy('id');
    }

    private function applyDateFilter(Builder $query, ?string $dateFrom, ?string $dateTo): void
    {
        $query->when(
            ! empty($dateFrom),
            fn (Builder $q) => $q->whereDate('created_at', '>=', $dateFrom),
        )->when(
            ! empty($dateTo),
            fn (Builder $q) => $q->whereDate('created_at', '<=', $dateTo),
        );
    }
}
