<?php

namespace App\Domains\Payment\Services;

use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Payment\Support\CurrencyPrecision;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only B6 supplier financial projections (D1, D2, D7, D8).
 *
 * Uses verified `provider_effects` paired with matching immutable
 * `financial_ledger_entries` as primary cash authority, keeps corroborated
 * legacy recorded history separate, never mutates records or calls providers,
 * and serializes exact minor units as lossless base-10 integer strings.
 */
final class PartnerFinanceProjectionService
{
    public const COVERAGE_COMPLETE = 'complete';

    public const COVERAGE_NO_ACTIVITY = 'no_activity';

    public const COVERAGE_INCOMPLETE = 'incomplete';

    private const MAX_SUMMARY_DAYS = 366;

    /**
     * @return array<string, mixed>
     */
    public function summary(Partner $partner, CarbonImmutable $fromUtc, CarbonImmutable $toExclusiveUtc): array
    {
        if ($toExclusiveUtc->lessThanOrEqualTo($fromUtc)
            || $fromUtc->diffInDays($toExclusiveUtc) > self::MAX_SUMMARY_DAYS) {
            throw new \InvalidArgumentException('Invalid UTC summary date range.');
        }

        return $this->inReadSnapshot(function () use ($partner, $fromUtc, $toExclusiveUtc): array {
            $bookingIds = PartnerFinanceSupportAccess::authorizedBookings($partner)
                ->select('bookings.id')
                ->toBase();

            $bookingMeta = $this->loadBookingMeta($bookingIds);
            if ($bookingMeta === []) {
                return [
                    'data' => [
                        'coverage' => self::COVERAGE_NO_ACTIVITY,
                        'coverage_reasons' => [],
                        'currencies' => [],
                    ],
                    'meta' => [
                        'date_basis' => 'recorded_utc',
                        'from' => $fromUtc->toDateString(),
                        'to_exclusive' => $toExclusiveUtc->toDateString(),
                    ],
                ];
            }

            $projection = $this->projectBookings($bookingIds, $bookingMeta, $fromUtc, $toExclusiveUtc);

            return [
                'data' => [
                    'coverage' => $projection['coverage'],
                    'coverage_reasons' => $projection['coverage_reasons'],
                    'currencies' => $projection['currencies'],
                ],
                'meta' => [
                    'date_basis' => 'recorded_utc',
                    'from' => $fromUtc->toDateString(),
                    'to_exclusive' => $toExclusiveUtc->toDateString(),
                ],
            ];
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function bookingFinance(Partner $partner, string $reference): ?array
    {
        return $this->inReadSnapshot(function () use ($partner, $reference): ?array {
            $booking = PartnerFinanceSupportAccess::findAuthorizedBooking($partner, $reference);
            if ($booking === null) {
                return null;
            }

            $bookingIds = DB::table('bookings')->select('id')->where('id', $booking->id);
            $bookingMeta = [
                (int) $booking->id => [
                    'status' => (string) $booking->status,
                    'stripe_invoice_id' => is_string($booking->stripe_invoice_id) ? $booking->stripe_invoice_id : null,
                ],
            ];

            $projection = $this->projectBookings($bookingIds, $bookingMeta, null, null);
            $priceCurrency = CurrencyPrecision::normalize($booking->currency);
            $priceExponent = CurrencyPrecision::minorUnitExponent($priceCurrency);
            /** @var mixed $rawTotalPrice */
            $rawTotalPrice = $booking->getAttribute('total_price');
            $priceAmountMinor = ($priceCurrency !== null && $priceExponent !== null && $rawTotalPrice !== null)
                ? (string) (int) $rawTotalPrice
                : null;

            $reasons = array_fill_keys($projection['coverage_reasons'], true);
            if ($priceAmountMinor === null) {
                $reasons['unsupported_currency'] = true;
            }

            $coverage = $this->resolveCoverage($reasons, $projection['currencies']);

            return [
                'data' => [
                    'booking_reference' => (string) $booking->reference,
                    'booking_status' => (string) $booking->status,
                    'booking_price' => [
                        'amount_minor' => $priceAmountMinor,
                        'currency' => $priceCurrency,
                        'minor_unit_exponent' => $priceExponent,
                    ],
                    'coverage' => $coverage,
                    'coverage_reasons' => $this->sortedKeys($reasons),
                    'payment_states' => $projection['payment_states'],
                    'refund_states' => $projection['refund_states'],
                    'currencies' => $projection['currencies'],
                ],
                'meta' => [
                    'date_basis' => 'recorded_utc',
                ],
            ];
        });
    }

    /**
     * Execute read-only queries against a coherent PostgreSQL snapshot.
     *
     * When already inside an outer transaction (e.g. RefreshDatabase tests),
     * reuse that snapshot without issuing nested SET TRANSACTION statements.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function inReadSnapshot(callable $callback): mixed
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() === 0) {
            return DB::transaction(static function () use ($callback): mixed {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

                return $callback();
            });
        }

        return $callback();
    }

    /**
     * @return array<int, array{status: string, stripe_invoice_id: string|null}>
     */
    private function loadBookingMeta(QueryBuilder $bookingIds): array
    {
        $rows = DB::table('bookings')
            ->whereIn('id', $bookingIds)
            ->get(['id', 'status', 'stripe_invoice_id']);

        $meta = [];
        foreach ($rows as $row) {
            $meta[(int) $row->id] = [
                'status' => (string) $row->status,
                'stripe_invoice_id' => is_string($row->stripe_invoice_id) ? $row->stripe_invoice_id : null,
            ];
        }

        return $meta;
    }

    /**
     * Bounded batch projection across the supplied authorized booking ID set.
     *
     * @param  array<int, array{status: string, stripe_invoice_id: string|null}>  $bookingMeta
     * @return array{
     *     coverage: string,
     *     coverage_reasons: list<string>,
     *     currencies: list<array<string, mixed>>,
     *     payment_states: list<string>,
     *     refund_states: list<string>
     * }
     */
    private function projectBookings(
        QueryBuilder $bookingIds,
        array $bookingMeta,
        ?CarbonImmutable $fromUtc,
        ?CarbonImmutable $toExclusiveUtc,
    ): array {
        $inRange = static function (?CarbonImmutable $recordedAt) use ($fromUtc, $toExclusiveUtc): bool {
            if ($recordedAt === null) {
                return false;
            }
            if ($fromUtc === null || $toExclusiveUtc === null) {
                return true;
            }

            return $recordedAt->greaterThanOrEqualTo($fromUtc) && $recordedAt->lessThan($toExclusiveUtc);
        };

        // 1. Batch-load verified provider effects with linked ledger + payment rows.
        $effectRows = DB::table('provider_effects')
            ->leftJoin('financial_ledger_entries as fle', 'fle.id', '=', 'provider_effects.ledger_entry_id')
            ->leftJoin('payments as p', 'p.id', '=', 'provider_effects.payment_id')
            ->whereIn('provider_effects.booking_id', $bookingIds)
            ->orderBy('provider_effects.id')
            ->get([
                'provider_effects.id',
                'provider_effects.type',
                'provider_effects.provider_account',
                'provider_effects.livemode',
                'provider_effects.provider_id',
                'provider_effects.booking_id',
                'provider_effects.payment_id',
                'provider_effects.ledger_entry_id',
                'provider_effects.charge_effect_id',
                'provider_effects.amount',
                'provider_effects.currency',
                'fle.id as ledger_id',
                'fle.booking_id as ledger_booking_id',
                'fle.payment_id as ledger_payment_id',
                'fle.entry_type as ledger_entry_type',
                'fle.amount as ledger_amount',
                'fle.currency as ledger_currency',
                'fle.created_at as ledger_created_at',
                'p.id as linked_payment_id',
                'p.booking_id as linked_payment_booking_id',
                'p.type as linked_payment_type',
                'p.status as linked_payment_status',
                'p.stripe_payment_intent_id as linked_payment_intent_id',
                'p.stripe_refund_id as linked_payment_refund_id',
            ]);

        // 2. Batch-load all payments for authorized bookings.
        $paymentRows = DB::table('payments')
            ->whereIn('booking_id', $bookingIds)
            ->orderBy('id')
            ->get([
                'id',
                'booking_id',
                'stripe_payment_intent_id',
                'stripe_refund_id',
                'type',
                'amount',
                'currency',
                'status',
                'created_at',
            ]);

        // 3. Batch-load all ledger entries for authorized bookings.
        $ledgerRows = DB::table('financial_ledger_entries')
            ->whereIn('booking_id', $bookingIds)
            ->orderBy('id')
            ->get([
                'id',
                'booking_id',
                'payment_id',
                'entry_type',
                'amount',
                'currency',
                'created_at',
            ]);

        // 4. Batch-load refund commands, refund observations, and open payment intent requests.
        $refundCommands = DB::table('refund_commands')
            ->whereIn('booking_id', $bookingIds)
            ->get(['id', 'booking_id', 'charge_effect_id', 'status', 'last_result', 'updated_at']);

        $chargeEffectIds = [];
        foreach ($effectRows as $row) {
            if ($row->type === 'charge') {
                $chargeEffectIds[] = (int) $row->id;
            }
        }

        $refundObservations = $chargeEffectIds === [] ? collect() : DB::table('refund_observations')
            ->whereIn('charge_effect_id', $chargeEffectIds)
            ->get(['charge_effect_id', 'provider_refund_id', 'amount', 'status']);

        $openIntentRequests = DB::table('payment_intent_requests')
            ->whereIn('booking_id', $bookingIds)
            ->whereNull('resolved_at')
            ->get(['booking_id']);

        // 5. Batch-load unresolved financial recovery inbox events matching these bookings.
        $invoiceIds = [];
        foreach ($bookingMeta as $meta) {
            if ($meta['stripe_invoice_id'] !== null && $meta['stripe_invoice_id'] !== '') {
                $invoiceIds[$meta['stripe_invoice_id']] = true;
            }
        }
        $paymentIds = [];
        $intentIds = [];
        foreach ($paymentRows as $p) {
            $paymentIds[(int) $p->id] = true;
            if (is_string($p->stripe_payment_intent_id) && $p->stripe_payment_intent_id !== '') {
                $intentIds[$p->stripe_payment_intent_id] = true;
            }
        }
        $providerIds = [];
        foreach ($effectRows as $e) {
            if (is_string($e->provider_id) && $e->provider_id !== '') {
                $providerIds[$e->provider_id] = true;
            }
        }

        $unresolvedEvents = DB::table('stripe_webhook_events')
            ->whereNull('reconciled_at')
            ->where(static function (QueryBuilder $query): void {
                $query->whereIn('processing_status', ['unresolved', 'quarantined'])
                    ->orWhereNotNull('unresolved_reason')
                    ->orWhereNotNull('quarantined_at');
            })
            ->whereNotNull('financial_facts')
            ->get(['id', 'financial_facts', 'created_at']);

        // Index ledger entries by payment_id and track verified IDs to guarantee disjointness.
        /** @var array<int, list<object>> $ledgersByPayment */
        $ledgersByPayment = [];
        foreach ($ledgerRows as $ledger) {
            $ledgersByPayment[(int) $ledger->payment_id][] = $ledger;
        }

        /** @var array<int, bool> $effectPaymentIds */
        $effectPaymentIds = [];
        /** @var array<int, bool> $effectLedgerIds */
        $effectLedgerIds = [];
        /** @var array<string, bool> $seenEffectIdentities */
        $seenEffectIdentities = [];
        /** @var array<int, array{booking_id: int, amount: string, currency: string, valid: bool}> $verifiedChargesById */
        $verifiedChargesById = [];
        /** @var array<int, string> $verifiedRefundedByChargeId */
        $verifiedRefundedByChargeId = [];
        /** @var array<string, bool> $verifiedIntentCurrencies */
        $verifiedIntentCurrencies = [];
        /** @var array<string, bool> $verifiedRefundIds */
        $verifiedRefundIds = [];

        /** @var array<string, bool> $reasons */
        $reasons = [];
        /** @var array<string, array{exponent: int|null, unavailable: bool, v_pay: string, l_pay: string, v_ref: string, l_ref: string}> $buckets */
        $buckets = [];
        /** @var array<string, bool> $paymentStates */
        $paymentStates = [];
        /** @var array<string, bool> $refundStates */
        $refundStates = [];

        $initBucket = static function (string $currency, ?int $exponent) use (&$buckets): void {
            if (! isset($buckets[$currency])) {
                $buckets[$currency] = [
                    'exponent' => $exponent,
                    'unavailable' => $exponent === null,
                    'v_pay' => '0',
                    'l_pay' => '0',
                    'v_ref' => '0',
                    'l_ref' => '0',
                ];
            }
        };

        $markUnavailable = static function (string $currency, ?int $exponent) use (&$buckets, $initBucket): void {
            $initBucket($currency, $exponent);
            $buckets[$currency]['unavailable'] = true;
        };

        // Track charge validity before evaluating refund effects.
        foreach ($effectRows as $effect) {
            if ($effect->type !== 'charge') {
                continue;
            }
            $effectId = (int) $effect->id;
            $currency = CurrencyPrecision::normalize($effect->currency);
            $exponent = CurrencyPrecision::minorUnitExponent($currency);
            $ledgerCurrency = CurrencyPrecision::normalize($effect->ledger_currency);
            $valid = $effect->ledger_id !== null
                && (int) $effect->ledger_booking_id === (int) $effect->booking_id
                && (int) $effect->ledger_payment_id === (int) $effect->payment_id
                && $effect->ledger_entry_type === 'debit'
                && (int) $effect->ledger_amount === (int) $effect->amount
                && $currency !== null
                && $ledgerCurrency === $currency
                && $exponent !== null
                && $effect->linked_payment_id !== null
                && (int) $effect->linked_payment_booking_id === (int) $effect->booking_id
                && $effect->linked_payment_type === 'charge'
                && (int) $effect->amount > 0;

            $verifiedChargesById[$effectId] = [
                'booking_id' => (int) $effect->booking_id,
                'amount' => (string) (int) $effect->amount,
                'currency' => $currency ?? 'UNKNOWN',
                'valid' => $valid,
            ];
            if ($valid && is_string($effect->linked_payment_intent_id) && $effect->linked_payment_intent_id !== '') {
                $verifiedIntentCurrencies[$effect->booking_id . ':' . $effect->linked_payment_intent_id] = true;
            }
        }

        // Track whether each booking has at least one qualifying charge (lifetime).
        /** @var array<int, bool> $bookingHasCompleteCharge */
        $bookingHasCompleteCharge = [];
        /** @var array<int, bool> $bookingHasLifetimeRefund */
        $bookingHasLifetimeRefund = [];

        // Pass 1: Process verified provider effects.
        foreach ($effectRows as $effect) {
            $effectId = (int) $effect->id;
            $effectPaymentIds[(int) $effect->payment_id] = true;
            $effectLedgerIds[(int) $effect->ledger_entry_id] = true;

            $identityKey = $effect->provider_account . '|' . ($effect->livemode ? '1' : '0') . '|' . $effect->type . '|' . $effect->provider_id;
            if (isset($seenEffectIdentities[$identityKey])) {
                continue;
            }
            $seenEffectIdentities[$identityKey] = true;

            $recordedAt = $this->parseUtcTimestamp($effect->ledger_created_at);
            $currency = CurrencyPrecision::normalize($effect->currency);
            $exponent = CurrencyPrecision::minorUnitExponent($currency);
            $ledgerCurrency = CurrencyPrecision::normalize($effect->ledger_currency);
            $expectedEntryType = $effect->type === 'charge' ? 'debit' : 'credit';

            if ($effect->type === 'refund' && is_string($effect->provider_id) && $effect->provider_id !== '') {
                $verifiedRefundIds[$effect->booking_id . ':' . $effect->provider_id] = true;
            }

            if ($recordedAt === null) {
                $reasons['missing_recorded_timestamp'] = true;
                if ($effect->type === 'charge') {
                    $paymentStates['unknown'] = true;
                } else {
                    $refundStates['unknown'] = true;
                    $bookingHasLifetimeRefund[(int) $effect->booking_id] = true;
                }

                continue;
            }

            $matchesLedger = $effect->ledger_id !== null
                && (int) $effect->ledger_booking_id === (int) $effect->booking_id
                && (int) $effect->ledger_payment_id === (int) $effect->payment_id
                && $effect->ledger_entry_type === $expectedEntryType
                && (int) $effect->ledger_amount === (int) $effect->amount
                && $currency !== null
                && $ledgerCurrency === $currency
                && $effect->linked_payment_id !== null
                && (int) $effect->linked_payment_booking_id === (int) $effect->booking_id
                && $effect->linked_payment_type === $effect->type
                && (int) $effect->amount > 0;

            $inPeriod = $inRange($recordedAt);

            if ($currency === null || $exponent === null) {
                if ($inPeriod) {
                    $reasons['unsupported_currency'] = true;
                    $markUnavailable($currency ?? strtoupper(trim((string) $effect->currency)), null);
                }
                if ($effect->type === 'charge') {
                    $paymentStates['unknown'] = true;
                } else {
                    $refundStates['unknown'] = true;
                    $bookingHasLifetimeRefund[(int) $effect->booking_id] = true;
                }

                continue;
            }

            if (! $matchesLedger) {
                if ($inPeriod) {
                    $reasons['ledger_mismatch'] = true;
                    $markUnavailable($currency, $exponent);
                }
                if ($effect->type === 'charge') {
                    $paymentStates['unknown'] = true;
                } else {
                    $refundStates['unknown'] = true;
                    $bookingHasLifetimeRefund[(int) $effect->booking_id] = true;
                }

                continue;
            }

            $amountStr = (string) (int) $effect->amount;

            if ($effect->type === 'charge') {
                $bookingHasCompleteCharge[(int) $effect->booking_id] = true;
                $paymentStates['recorded'] = true;
                if ($inPeriod) {
                    $initBucket($currency, $exponent);
                    $buckets[$currency]['v_pay'] = bcadd($buckets[$currency]['v_pay'], $amountStr, 0);
                }
            } else {
                $bookingHasLifetimeRefund[(int) $effect->booking_id] = true;
                $chargeEffectId = $effect->charge_effect_id !== null ? (int) $effect->charge_effect_id : null;
                $parentCharge = $chargeEffectId !== null ? ($verifiedChargesById[$chargeEffectId] ?? null) : null;

                if ($parentCharge === null
                    || ! $parentCharge['valid']
                    || $parentCharge['booking_id'] !== (int) $effect->booking_id
                    || $parentCharge['currency'] !== $currency) {
                    if ($inPeriod) {
                        $reasons['refund_without_complete_charge_evidence'] = true;
                        $markUnavailable($currency, $exponent);
                    }
                    $refundStates['unknown'] = true;

                    continue;
                }

                $verifiedRefundedByChargeId[$chargeEffectId] = bcadd(
                    $verifiedRefundedByChargeId[$chargeEffectId] ?? '0',
                    $amountStr,
                    0,
                );
                if ($inPeriod) {
                    $initBucket($currency, $exponent);
                    $buckets[$currency]['v_ref'] = bcadd($buckets[$currency]['v_ref'], $amountStr, 0);
                }
            }
        }

        // Determine partial vs full refund lifecycle states for verified charges.
        foreach ($verifiedRefundedByChargeId as $chargeEffectId => $refundedTotal) {
            $parentCharge = $verifiedChargesById[$chargeEffectId] ?? null;
            if ($parentCharge === null) {
                $refundStates['recorded'] = true;

                continue;
            }
            $cmp = bccomp($refundedTotal, $parentCharge['amount'], 0);
            if ($cmp === 0) {
                $refundStates['full_recorded'] = true;
            } elseif ($cmp < 0) {
                $refundStates['partial_recorded'] = true;
            } else {
                $refundStates['unknown'] = true;
                $reasons['ledger_mismatch'] = true;
            }
        }

        // Pass 2: Process non-effect payments (corroborated legacy recorded vs pending/failed/unverified).
        foreach ($paymentRows as $payment) {
            $paymentId = (int) $payment->id;
            $status = (string) $payment->status;
            $type = (string) $payment->type;
            $bookingId = (int) $payment->booking_id;

            if (isset($effectPaymentIds[$paymentId])) {
                if ($type === 'charge' && $status === 'pending') {
                    $paymentStates['pending'] = true;
                } elseif ($type === 'charge' && $status === 'failed') {
                    $paymentStates['failed'] = true;
                }

                continue;
            }

            if ($type === 'charge') {
                if ($status === 'pending') {
                    $paymentStates['pending'] = true;

                    continue;
                }
                if ($status === 'failed') {
                    $paymentStates['failed'] = true;

                    continue;
                }
                if (! in_array($status, ['succeeded', 'refunded', 'disputed'], true)) {
                    $paymentStates['unknown'] = true;
                    $reasons['unverified_payment_record'] = true;

                    continue;
                }
            } elseif ($type === 'refund') {
                if ($status === 'pending') {
                    $refundStates['pending'] = true;

                    continue;
                }
                if (in_array($status, ['failed', 'canceled'], true)) {
                    $refundStates['failed'] = true;

                    continue;
                }
                if ($status !== 'refunded') {
                    $refundStates['unknown'] = true;
                    $reasons['unverified_payment_record'] = true;

                    continue;
                }
                $bookingHasLifetimeRefund[$bookingId] = true;
            } else {
                continue;
            }

            // Reject overlap with any already-verified provider effect.
            $intentId = is_string($payment->stripe_payment_intent_id) ? trim($payment->stripe_payment_intent_id) : '';
            $refundId = is_string($payment->stripe_refund_id) ? trim($payment->stripe_refund_id) : '';
            if ($type === 'charge' && $intentId !== '' && isset($verifiedIntentCurrencies[$bookingId . ':' . $intentId])) {
                $reasons['unverified_payment_record'] = true;

                continue;
            }
            if ($type === 'refund' && $refundId !== '' && isset($verifiedRefundIds[$bookingId . ':' . $refundId])) {
                continue;
            }

            $expectedEntryType = $type === 'charge' ? 'debit' : 'credit';
            $matchingLedgers = array_values(array_filter(
                $ledgersByPayment[$paymentId] ?? [],
                static fn (object $l): bool => ! isset($effectLedgerIds[(int) $l->id]) && $l->entry_type === $expectedEntryType,
            ));

            $paymentCurrency = CurrencyPrecision::normalize($payment->currency);
            $exponent = CurrencyPrecision::minorUnitExponent($paymentCurrency);
            $hasIdentity = $type === 'charge'
                ? $intentId !== ''
                : ($intentId !== '' && $refundId !== '');

            if (! $hasIdentity || count($matchingLedgers) !== 1) {
                $fallbackTime = $this->parseUtcTimestamp($payment->created_at);
                if ($fromUtc === null || $fallbackTime === null || $inRange($fallbackTime)) {
                    $reasons['unverified_payment_record'] = true;
                }
                if ($type === 'charge') {
                    $paymentStates['unknown'] = true;
                } else {
                    $refundStates['unknown'] = true;
                }

                continue;
            }

            $ledger = $matchingLedgers[0];
            $effectLedgerIds[(int) $ledger->id] = true;
            $recordedAt = $this->parseUtcTimestamp($ledger->created_at);

            if ($recordedAt === null) {
                $reasons['missing_recorded_timestamp'] = true;
                if ($type === 'charge') {
                    $paymentStates['unknown'] = true;
                } else {
                    $refundStates['unknown'] = true;
                }

                continue;
            }

            $inPeriod = $inRange($recordedAt);
            $ledgerCurrency = CurrencyPrecision::normalize($ledger->currency);

            if ($paymentCurrency === null || $exponent === null) {
                if ($inPeriod) {
                    $reasons['unsupported_currency'] = true;
                    $markUnavailable($paymentCurrency ?? strtoupper(trim((string) $payment->currency)), null);
                }
                if ($type === 'charge') {
                    $paymentStates['unknown'] = true;
                } else {
                    $refundStates['unknown'] = true;
                }

                continue;
            }

            if ((int) $ledger->booking_id !== $bookingId
                || (int) $ledger->amount !== (int) $payment->amount
                || $ledgerCurrency !== $paymentCurrency
                || (int) $payment->amount <= 0) {
                if ($inPeriod) {
                    $reasons['ledger_mismatch'] = true;
                    $markUnavailable($paymentCurrency, $exponent);
                }
                if ($type === 'charge') {
                    $paymentStates['unknown'] = true;
                } else {
                    $refundStates['unknown'] = true;
                }

                continue;
            }

            $amountStr = (string) (int) $payment->amount;
            if ($type === 'charge') {
                $bookingHasCompleteCharge[$bookingId] = true;
                $paymentStates['recorded'] = true;
                if ($inPeriod) {
                    $initBucket($paymentCurrency, $exponent);
                    $buckets[$paymentCurrency]['l_pay'] = bcadd($buckets[$paymentCurrency]['l_pay'], $amountStr, 0);
                }
            } else {
                $refundStates['recorded'] = true;
                if ($inPeriod) {
                    $initBucket($paymentCurrency, $exponent);
                    $buckets[$paymentCurrency]['l_ref'] = bcadd($buckets[$paymentCurrency]['l_ref'], $amountStr, 0);
                }
            }
        }

        // Pass 3: Detect positive lifetime refund without complete charge evidence.
        foreach (array_keys($bookingHasLifetimeRefund) as $bookingId) {
            if (! isset($bookingHasCompleteCharge[$bookingId])) {
                $reasons['refund_without_complete_charge_evidence'] = true;
            }
        }

        // Pass 4: Detect orphan immutable ledger entries (unlinked to any verified effect or corroborated legacy payment).
        foreach ($ledgerRows as $ledger) {
            if (isset($effectLedgerIds[(int) $ledger->id])) {
                continue;
            }
            $recordedAt = $this->parseUtcTimestamp($ledger->created_at);
            if ($recordedAt === null) {
                $reasons['missing_recorded_timestamp'] = true;
                $reasons['orphan_ledger_entry'] = true;
            } elseif ($inRange($recordedAt)) {
                $reasons['orphan_ledger_entry'] = true;
            }
        }

        // Pass 5: Incorporate lifecycle states from open payment intents, refund commands, and observations.
        if ($openIntentRequests->isNotEmpty()) {
            $paymentStates['pending'] = true;
        }

        foreach ($refundCommands as $command) {
            if ($command->status === 'pending') {
                $refundStates['pending'] = true;
            } elseif ($command->status === 'unresolved') {
                $refundStates['unknown'] = true;
                $cmdTime = $this->parseUtcTimestamp($command->updated_at);
                if ($fromUtc === null || $cmdTime === null || $inRange($cmdTime)) {
                    $reasons['unresolved_refund_command'] = true;
                }
            }
        }

        foreach ($refundObservations as $obs) {
            if (in_array($obs->status, ['pending', 'requires_action'], true)) {
                $refundStates['pending'] = true;
            } elseif (in_array($obs->status, ['failed', 'canceled'], true)) {
                $refundStates['failed'] = true;
            }
        }

        // Pass 6: Surface unresolved recovery inbox events (e.g. canonical 8 evidence gaps) without modifying them.
        foreach ($unresolvedEvents as $event) {
            $facts = json_decode((string) $event->financial_facts, true);
            if (! is_array($facts)) {
                continue;
            }
            $matches = (isset($facts['payment_id']) && isset($paymentIds[(int) $facts['payment_id']]))
                || (isset($facts['intent']) && is_string($facts['intent']) && isset($intentIds[$facts['intent']]))
                || (isset($facts['invoice']) && is_string($facts['invoice']) && isset($invoiceIds[$facts['invoice']]))
                || (isset($facts['id']) && is_string($facts['id']) && (
                    isset($intentIds[$facts['id']])
                    || isset($invoiceIds[$facts['id']])
                    || isset($providerIds[$facts['id']])
                ))
                || (isset($facts['charge']) && is_string($facts['charge']) && isset($providerIds[$facts['charge']]));

            if (! $matches) {
                continue;
            }

            $eventTime = $this->parseUtcTimestamp($event->created_at);
            if ($fromUtc === null || $eventTime === null || $inRange($eventTime)) {
                $reasons['unresolved_recovery_event'] = true;
                $paymentStates['unknown'] = true;
            }
        }

        ksort($buckets);
        $currencies = [];
        foreach ($buckets as $currency => $bucket) {
            $currencies[] = [
                'currency' => $currency,
                'minor_unit_exponent' => $bucket['exponent'],
                'customer_payments' => [
                    'verified_minor' => $bucket['unavailable'] ? null : $bucket['v_pay'],
                    'legacy_recorded_minor' => $bucket['unavailable'] ? null : $bucket['l_pay'],
                ],
                'completed_refunds' => [
                    'verified_minor' => $bucket['unavailable'] ? null : $bucket['v_ref'],
                    'legacy_recorded_minor' => $bucket['unavailable'] ? null : $bucket['l_ref'],
                ],
            ];
        }

        return [
            'coverage' => $this->resolveCoverage($reasons, $currencies),
            'coverage_reasons' => $this->sortedKeys($reasons),
            'currencies' => $currencies,
            'payment_states' => $this->orderedStates($paymentStates, ['recorded', 'pending', 'failed', 'unknown']),
            'refund_states' => $this->orderedStates($refundStates, ['full_recorded', 'partial_recorded', 'recorded', 'pending', 'failed', 'unknown']),
        ];
    }

    /**
     * @param  array<string, bool>  $reasons
     * @param  list<array<string, mixed>>  $currencies
     */
    private function resolveCoverage(array $reasons, array $currencies): string
    {
        if ($reasons !== []) {
            return self::COVERAGE_INCOMPLETE;
        }

        if ($currencies === []) {
            return self::COVERAGE_NO_ACTIVITY;
        }

        return self::COVERAGE_COMPLETE;
    }

    private function parseUtcTimestamp(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, bool>  $map
     * @return list<string>
     */
    private function sortedKeys(array $map): array
    {
        $keys = array_keys($map);
        sort($keys);

        return $keys;
    }

    /**
     * @param  array<string, bool>  $present
     * @param  list<string>  $order
     * @return list<string>
     */
    private function orderedStates(array $present, array $order): array
    {
        $result = [];
        foreach ($order as $state) {
            if (isset($present[$state])) {
                $result[] = $state;
            }
        }

        return $result;
    }
}
