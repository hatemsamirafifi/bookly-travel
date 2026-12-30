<?php

namespace App\Domains\Payment\Services;

use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Models\PartnerPerformanceTier;
use App\Domains\Payment\Models\SettlementStatement;
use App\Domains\Payment\Models\SettlementStatementLine;
use App\Domains\Payment\Models\StripeSettlementObject;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Support\CurrencyPrecision;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only query and serialization service for Phase F partner finance APIs
 * (Spec 028, F-T07, closing E1 OC-E1-02d).
 *
 * Guarantees:
 *   - Zero DB writes, zero Stripe API calls, zero floating-point math.
 *   - Strict historical accepted-supplier ownership on booking index (AC-F-11).
 *   - Strict zero-PII / zero-messages column selection on finance bookings index.
 *   - Lossless base-10 integer string serialization for all *_minor fields.
 *   - Strict tenant isolation and non-fiscal statement visibility (issued/superseded only).
 */
final class PartnerFinanceApiQueryService
{
    /** @var list<string> */
    public const ZERO_PII_BLOCKLIST = [
        'traveler_id',
        'traveler_name',
        'traveler_email',
        'traveler_phone',
        'guest_identity_id',
        'billing_address',
        'pickup_instructions',
        'cancellation_reason',
        'messages',
        'support_requests',
        'card_last_four',
    ];

    /** @var list<string> */
    private const VISIBLE_STATEMENT_STATUSES = [
        SettlementStatement::STATUS_ISSUED,
        SettlementStatement::STATUS_SUPERSEDED,
    ];

    /** @var list<string> */
    private const OPEN_EXCEPTION_STATUSES = [
        FinancialReconciliationException::STATUS_OPEN,
        FinancialReconciliationException::STATUS_INVESTIGATING,
    ];

    public function __construct(
        private readonly SupplierEarningsProjectionService $earningsProjection,
        private readonly CommissionRuleResolver $ruleResolver,
    ) {}

    /**
     * E1 OC-E1-02d zero-PII finance booking breakdown index.
     *
     * @param  array<string, string|null>  $filters
     * @return array<string, mixed>
     */
    public function bookingsIndex(
        Partner $partner,
        CarbonImmutable $fromUtc,
        CarbonImmutable $toExclusiveUtc,
        array $filters,
        int $page,
        int $perPage,
    ): array {
        return $this->inReadSnapshot(function () use ($partner, $fromUtc, $toExclusiveUtc, $filters, $page, $perPage): array {
            $baseQuery = PartnerFinanceSupportAccess::authorizedBookings($partner)
                ->toBase()
                ->leftJoin('tours', 'tours.id', '=', 'bookings.tour_id')
                ->leftJoin('booking_commission_snapshots as bcs', 'bcs.booking_id', '=', 'bookings.id')
                ->whereRaw('COALESCE(bcs.calculated_at, bookings.created_at) >= ?', [$fromUtc->utc()->toDateTimeString()])
                ->whereRaw('COALESCE(bcs.calculated_at, bookings.created_at) < ?', [$toExclusiveUtc->utc()->toDateTimeString()]);

            $currency = $filters['currency'] ?? null;
            if ($currency !== null && $currency !== '') {
                $baseQuery->whereRaw('UPPER(BTRIM(COALESCE(bcs.currency, bookings.currency))) = ?', [strtoupper(trim($currency))]);
            }

            $bookingStatus = $filters['booking_status'] ?? null;
            if ($bookingStatus !== null && $bookingStatus !== '') {
                $baseQuery->where('bookings.status', $bookingStatus);
            }

            $settlementChannel = $filters['settlement_channel'] ?? null;
            if ($settlementChannel === 'pre_phase_f') {
                $baseQuery->whereNull('bcs.id');
            } elseif ($settlementChannel !== null && $settlementChannel !== '') {
                $baseQuery->where('bcs.settlement_channel', $settlementChannel);
            }

            $search = $filters['search'] ?? null;
            if ($search !== null && trim($search) !== '') {
                $escapedPrefix = $this->escapeLikePrefix(strtoupper(trim($search))) . '%';
                $baseQuery->whereRaw("UPPER(bookings.reference) LIKE ? ESCAPE '\\'", [$escapedPrefix]);
            }

            $reconciliationStatus = $filters['reconciliation_status'] ?? null;
            if ($reconciliationStatus !== null && $reconciliationStatus !== '') {
                $this->applyReconciliationFilter($baseQuery, $reconciliationStatus);
            }

            $total = (clone $baseQuery)->count('bookings.id');

            $rows = (clone $baseQuery)
                ->select([
                    'bookings.id as booking_id',
                    'bookings.reference as booking_reference',
                    'bookings.status as booking_status',
                    'bookings.tour_id as tour_id',
                    'tours.slug as tour_slug',
                    'bookings.tour_date as tour_date',
                    'bookings.currency as booking_currency',
                    'bookings.created_at as booking_created_at',
                    'bcs.id as snapshot_id',
                    'bcs.rule_code',
                    'bcs.rule_version',
                    'bcs.rule_scope',
                    'bcs.rate_bps',
                    'bcs.commission_base_policy',
                    'bcs.partial_refund_policy',
                    'bcs.settlement_channel',
                    'bcs.currency as snapshot_currency',
                    'bcs.minor_unit_exponent as snapshot_exponent',
                    'bcs.platform_discount_minor',
                    'bcs.calculated_at as snapshot_calculated_at',
                ])
                ->orderByRaw('COALESCE(bcs.calculated_at, bookings.created_at) DESC')
                ->orderByDesc('bookings.id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get();

            $bookingIds = $rows->pluck('booking_id')->map(static fn ($id): int => (int) $id)->all();

            $ledgerByBooking = $this->loadLedgerAggregates($bookingIds);
            $settlementsByBooking = $this->loadLatestSettlementObjects($bookingIds);
            $exceptionBookingIds = $this->loadOpenExceptionBookingIds($bookingIds);
            $unresolvedWebhookBookingIds = $this->loadUnresolvedWebhookBookingIds($bookingIds);

            $items = [];
            foreach ($rows as $row) {
                $bookingId = (int) $row->booking_id;
                $hasSnapshot = $row->snapshot_id !== null;
                $rawCurrency = $hasSnapshot ? (string) $row->snapshot_currency : (string) $row->booking_currency;
                $normalizedCurrency = CurrencyPrecision::normalize($rawCurrency);
                $exponent = CurrencyPrecision::minorUnitExponent($rawCurrency);

                $ledgerData = $ledgerByBooking[$bookingId] ?? ['rows' => [], 'has_gross' => false, 'provenance' => null];
                $settlements = $settlementsByBooking[$bookingId] ?? [
                    'transfer' => null,
                    'payout' => null,
                    'dispute' => null,
                    'has_conflict' => false,
                ];

                $coverageReasons = [];
                if (! $hasSnapshot) {
                    $coverageReasons['pre_phase_f_booking'] = true;
                }
                if ($exponent === null) {
                    $coverageReasons['unsupported_currency'] = true;
                }
                if (isset($unresolvedWebhookBookingIds[$bookingId])) {
                    $coverageReasons['unresolved_recovery_event'] = true;
                }
                if (isset($exceptionBookingIds[$bookingId])) {
                    $coverageReasons['open_reconciliation_exception'] = true;
                }
                if ($settlements['has_conflict']) {
                    $coverageReasons['conflicting_settlement_object'] = true;
                }

                $reasonsList = array_keys($coverageReasons);
                sort($reasonsList);

                $hasDiscrepancy = isset($exceptionBookingIds[$bookingId]) || $settlements['has_conflict'];
                $isIncomplete = ! $hasSnapshot || $exponent === null || isset($unresolvedWebhookBookingIds[$bookingId]);
                $reconciledState = $hasDiscrepancy
                    ? 'discrepancy'
                    : ($isIncomplete ? 'incomplete' : ($ledgerData['has_gross'] ? 'reconciled' : 'pending'));

                $amounts = null;
                if ($hasSnapshot && $exponent !== null) {
                    $amounts = $this->computeBookingAmounts(
                        $ledgerData['rows'],
                        (string) (int) ($row->platform_discount_minor ?? 0),
                    );
                }

                $commissionSnapshot = $hasSnapshot ? [
                    'rule_code' => (string) $row->rule_code,
                    'rule_version' => (int) $row->rule_version,
                    'rule_scope' => (string) $row->rule_scope,
                    'rate_bps' => (int) $row->rate_bps,
                    'commission_base_policy' => (string) $row->commission_base_policy,
                    'partial_refund_policy' => (string) $row->partial_refund_policy,
                ] : null;

                $provenance = $hasSnapshot
                    ? ($ledgerData['provenance'] ?? SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT)
                    : SupplierEarningLedgerEntry::PROVENANCE_LEGACY_RECORDED;

                $recordedAt = $this->formatUtcTimestamp($row->snapshot_calculated_at ?? $row->booking_created_at);
                $tourDate = $row->tour_date !== null
                    ? CarbonImmutable::parse((string) $row->tour_date, 'UTC')->toDateString()
                    : null;

                $chargeStatus = $ledgerData['has_gross']
                    ? 'verified_captured'
                    : ($hasSnapshot ? 'pending' : 'legacy_unverified');
                $transferStatus = $settlements['transfer'] ?? 'none';
                // Transfer to Stripe Connect is NEVER treated as bank payout paid.
                $payoutStatus = $settlements['payout'] ?? 'pending';
                $disputeStatus = $settlements['dispute'] ?? 'none';

                $items[] = [
                    'booking_reference' => (string) $row->booking_reference,
                    'booking_status' => (string) $row->booking_status,
                    'tour_id' => $row->tour_id !== null ? (int) $row->tour_id : null,
                    'tour_slug' => $row->tour_slug !== null ? (string) $row->tour_slug : null,
                    'tour_date' => $tourDate,
                    'recorded_at' => $recordedAt,
                    'currency' => $normalizedCurrency ?? trim($rawCurrency),
                    'minor_unit_exponent' => $exponent,
                    'provenance' => $provenance,
                    'settlement_channel' => $hasSnapshot
                        ? (string) $row->settlement_channel
                        : 'pre_phase_f',
                    'commission_snapshot' => $commissionSnapshot,
                    'amounts' => $amounts,
                    'lifecycle' => [
                        'charge_status' => $chargeStatus,
                        'transfer_status' => $transferStatus,
                        'payout_status' => $payoutStatus,
                        'dispute_status' => $disputeStatus,
                        'reconciliation_status' => $reconciledState,
                    ],
                    'coverage_reasons' => $reasonsList,
                ];
            }

            return [
                'data' => $items,
                'meta' => [
                    'date_basis' => 'recorded_utc',
                    'from' => $fromUtc->toDateString(),
                    'to_exclusive' => $toExclusiveUtc->toDateString(),
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                ],
            ];
        });
    }

    /**
     * F1 currency-segregated earnings balances and paginated ledger history.
     *
     * @param  array<string, string|null>  $filters
     * @return array<string, mixed>
     */
    public function earningsIndex(
        Partner $partner,
        CarbonImmutable $fromUtc,
        CarbonImmutable $toExclusiveUtc,
        array $filters,
        int $page,
        int $perPage,
    ): array {
        return $this->inReadSnapshot(function () use ($partner, $fromUtc, $toExclusiveUtc, $filters, $page, $perPage): array {
            $currencyFilter = $filters['currency'] ?? null;
            $balances = $this->earningsProjection->partnerBalances(
                (int) $partner->getKey(),
                $fromUtc,
                $toExclusiveUtc,
                $currencyFilter,
            );

            $query = DB::table('supplier_earning_ledger_entries as sele')
                ->leftJoin('bookings', 'bookings.id', '=', 'sele.booking_id')
                ->where('sele.partner_id', (int) $partner->getKey())
                ->where('sele.effective_at', '>=', $fromUtc->utc()->toDateTimeString())
                ->where('sele.effective_at', '<', $toExclusiveUtc->utc()->toDateTimeString());

            if ($currencyFilter !== null && $currencyFilter !== '') {
                $normalized = CurrencyPrecision::normalize($currencyFilter);
                if ($normalized !== null) {
                    $query->where('sele.currency', $normalized);
                } else {
                    $query->whereRaw('1 = 0');
                }
            }

            $bucket = $filters['bucket'] ?? null;
            if ($bucket !== null && $bucket !== '') {
                $query->where('sele.balance_bucket', $bucket);
            }

            $entryType = $filters['entry_type'] ?? null;
            if ($entryType !== null && $entryType !== '') {
                $query->where('sele.entry_type', $entryType);
            }

            $total = (clone $query)->count('sele.id');

            $rows = (clone $query)
                ->select([
                    'sele.id',
                    'bookings.reference as booking_reference',
                    'sele.entry_type',
                    'sele.direction',
                    'sele.balance_bucket',
                    'sele.amount_minor',
                    'sele.currency',
                    'sele.provenance',
                    'sele.reverses_entry_id',
                    'sele.description',
                    'sele.effective_at',
                ])
                ->orderByDesc('sele.effective_at')
                ->orderByDesc('sele.id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get();

            $entries = [];
            foreach ($rows as $row) {
                $rawCurrency = (string) $row->currency;
                $exponent = CurrencyPrecision::minorUnitExponent($rawCurrency);

                $entries[] = [
                    'id' => (int) $row->id,
                    'booking_reference' => $row->booking_reference !== null ? (string) $row->booking_reference : null,
                    'entry_type' => (string) $row->entry_type,
                    'direction' => (string) $row->direction,
                    'balance_bucket' => (string) $row->balance_bucket,
                    'amount_minor' => $exponent !== null ? (string) (int) $row->amount_minor : null,
                    'currency' => CurrencyPrecision::normalize($rawCurrency) ?? trim($rawCurrency),
                    'minor_unit_exponent' => $exponent,
                    'provenance' => (string) $row->provenance,
                    'reverses_entry_id' => $row->reverses_entry_id !== null ? (int) $row->reverses_entry_id : null,
                    'description' => (string) $row->description,
                    'effective_at' => $this->formatUtcTimestamp($row->effective_at),
                ];
            }

            /** @var array<string, mixed> $balanceData */
            $balanceData = $balances['data'];

            return [
                'data' => [
                    'coverage' => $balanceData['coverage'],
                    'coverage_reasons' => $balanceData['coverage_reasons'],
                    'currencies' => $balanceData['currencies'],
                    'entries' => $entries,
                ],
                'meta' => [
                    'date_basis' => 'recorded_utc',
                    'from' => $fromUtc->toDateString(),
                    'to_exclusive' => $toExclusiveUtc->toDateString(),
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'transfer_is_not_payout_notice' => true,
                ],
            ];
        });
    }

    /**
     * F2 read-only commission terms for the partner (SCOPE-08 compliant).
     *
     * @return array<string, mixed>
     */
    public function commissionTerms(Partner $partner): array
    {
        return $this->inReadSnapshot(function () use ($partner): array {
            $nowUtc = CarbonImmutable::now('UTC');
            $partnerId = (int) $partner->getKey();

            $defaultRule = CommissionRule::query()
                ->where('status', CommissionRule::STATUS_ACTIVE)
                ->where('scope_type', CommissionRule::SCOPE_PLATFORM_DEFAULT)
                ->where('effective_from', '<=', $nowUtc)
                ->where(function ($w) use ($nowUtc): void {
                    $w->whereNull('effective_until')->orWhere('effective_until', '>', $nowUtc);
                })
                ->orderByDesc('version')
                ->orderByDesc('id')
                ->first();

            $effectiveDefault = $defaultRule !== null
                ? $this->serializeRule($defaultRule)
                : [
                    'rule_code' => CommissionRuleResolver::FALLBACK_RULE_CODE,
                    'version' => 1,
                    'rate_bps' => $this->ruleResolver->defaultFallbackRateBps(),
                    'commission_base_policy' => CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
                    'partial_refund_policy' => CommissionRule::REFUND_PROPORTIONAL,
                    'effective_from' => null,
                    'effective_until' => null,
                ];

            $activeTier = PartnerPerformanceTier::query()
                ->where('status', PartnerPerformanceTier::STATUS_ACTIVE)
                ->where('partner_id', $partnerId)
                ->where('effective_from', '<=', $nowUtc)
                ->where(function ($w) use ($nowUtc): void {
                    $w->whereNull('effective_until')->orWhere('effective_until', '>', $nowUtc);
                })
                ->orderByDesc('id')
                ->first();

            $activeTierPayload = null;
            if ($activeTier !== null) {
                $tierRule = CommissionRule::query()
                    ->where('status', CommissionRule::STATUS_ACTIVE)
                    ->where('scope_type', CommissionRule::SCOPE_PERFORMANCE_TIER)
                    ->where('tier_code', $activeTier->tier_code)
                    ->where('effective_from', '<=', $nowUtc)
                    ->where(function ($w) use ($nowUtc): void {
                        $w->whereNull('effective_until')->orWhere('effective_until', '>', $nowUtc);
                    })
                    ->orderByDesc('version')
                    ->orderByDesc('id')
                    ->first();

                $activeTierPayload = [
                    'tier_code' => $activeTier->tier_code,
                    'evaluation_period_start' => $activeTier->evaluation_period_start->utc()->toIso8601String(),
                    'evaluation_period_end' => $activeTier->evaluation_period_end->utc()->toIso8601String(),
                    'effective_from' => $activeTier->effective_from->utc()->toIso8601String(),
                    'effective_until' => $activeTier->effective_until?->utc()->toIso8601String(),
                    'rule' => $tierRule !== null ? $this->serializeRule($tierRule) : null,
                ];
            }

            $supplierOverride = CommissionRule::query()
                ->where('status', CommissionRule::STATUS_ACTIVE)
                ->where('scope_type', CommissionRule::SCOPE_SUPPLIER_OVERRIDE)
                ->where('partner_id', $partnerId)
                ->where('effective_from', '<=', $nowUtc)
                ->where(function ($w) use ($nowUtc): void {
                    $w->whereNull('effective_until')->orWhere('effective_until', '>', $nowUtc);
                })
                ->orderByDesc('version')
                ->orderByDesc('id')
                ->first();

            $partnerTourIds = DB::table('tours')
                ->where('partner_id', $partnerId)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $productOverrides = $partnerTourIds === []
                ? []
                : CommissionRule::query()
                    ->where('status', CommissionRule::STATUS_ACTIVE)
                    ->where('scope_type', CommissionRule::SCOPE_PRODUCT_OVERRIDE)
                    ->whereIn('tour_id', $partnerTourIds)
                    ->where('effective_from', '<=', $nowUtc)
                    ->where(function ($w) use ($nowUtc): void {
                        $w->whereNull('effective_until')->orWhere('effective_until', '>', $nowUtc);
                    })
                    ->orderBy('tour_id')
                    ->orderByDesc('version')
                    ->get()
                    ->map(fn (CommissionRule $rule): array => array_merge(
                        $this->serializeRule($rule),
                        ['tour_id' => $rule->tour_id !== null ? (int) $rule->tour_id : null],
                    ))
                    ->values()
                    ->all();

            $partnerTierCodes = PartnerPerformanceTier::query()
                ->where('status', PartnerPerformanceTier::STATUS_ACTIVE)
                ->where('partner_id', $partnerId)
                ->where(function ($w) use ($nowUtc): void {
                    $w->whereNull('effective_until')->orWhere('effective_until', '>', $nowUtc);
                })
                ->pluck('tier_code')
                ->unique()
                ->values()
                ->all();

            $upcomingRules = CommissionRule::query()
                ->where('status', CommissionRule::STATUS_ACTIVE)
                ->where('effective_from', '>', $nowUtc)
                ->where(function ($scope) use ($partnerId, $partnerTourIds, $partnerTierCodes): void {
                    $scope->where('scope_type', CommissionRule::SCOPE_PLATFORM_DEFAULT)
                        ->orWhere(function ($q) use ($partnerId): void {
                            $q->where('scope_type', CommissionRule::SCOPE_SUPPLIER_OVERRIDE)
                                ->where('partner_id', $partnerId);
                        });

                    if ($partnerTourIds !== []) {
                        $scope->orWhere(function ($q) use ($partnerTourIds): void {
                            $q->where('scope_type', CommissionRule::SCOPE_PRODUCT_OVERRIDE)
                                ->whereIn('tour_id', $partnerTourIds);
                        });
                    }

                    if ($partnerTierCodes !== []) {
                        $scope->orWhere(function ($q) use ($partnerTierCodes): void {
                            $q->where('scope_type', CommissionRule::SCOPE_PERFORMANCE_TIER)
                                ->whereIn('tier_code', $partnerTierCodes);
                        });
                    }
                })
                ->orderBy('effective_from')
                ->orderBy('id')
                ->get()
                ->map(fn (CommissionRule $rule): array => array_merge(
                    $this->serializeRule($rule),
                    [
                        'scope_type' => $rule->scope_type,
                        'tour_id' => $rule->tour_id !== null ? (int) $rule->tour_id : null,
                    ],
                ))
                ->values()
                ->all();

            return [
                'data' => [
                    'precedence_order' => [
                        CommissionRule::SCOPE_PRODUCT_OVERRIDE,
                        CommissionRule::SCOPE_SUPPLIER_OVERRIDE,
                        CommissionRule::SCOPE_PERFORMANCE_TIER,
                        CommissionRule::SCOPE_PLATFORM_DEFAULT,
                    ],
                    'effective_default_rule' => $effectiveDefault,
                    'active_performance_tier' => $activeTierPayload,
                    'active_supplier_override' => $supplierOverride !== null ? $this->serializeRule($supplierOverride) : null,
                    'active_product_overrides' => $productOverrides,
                    'upcoming_scheduled_rules' => $upcomingRules,
                ],
                'meta' => [
                    'editable_by_partner' => false,
                    'affects_organic_ranking' => false,
                ],
            ];
        });
    }

    /**
     * F3 transfers & transfer reversals read endpoint (zero live Stripe calls).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function settlementsTransfers(Partner $partner, array $filters, int $page, int $perPage): array
    {
        return $this->querySettlementObjects(
            $partner,
            [StripeSettlementObject::TYPE_TRANSFER, StripeSettlementObject::TYPE_TRANSFER_REVERSAL],
            $filters,
            $page,
            $perPage,
            static function (object $row, ?int $exponent): array {
                $rawCurrency = (string) $row->currency;

                return [
                    'provider_id' => (string) $row->provider_id,
                    'object_type' => (string) $row->object_type,
                    'booking_reference' => $row->booking_reference !== null ? (string) $row->booking_reference : null,
                    'status' => (string) $row->status,
                    'amount_minor' => $exponent !== null ? (string) (int) $row->amount_minor : null,
                    'currency' => CurrencyPrecision::normalize($rawCurrency) ?? trim($rawCurrency),
                    'minor_unit_exponent' => $exponent,
                    'provider_event_created_at' => self::staticFormatUtcTimestamp($row->provider_event_created_at),
                    'is_conflicting' => (bool) $row->is_conflicting,
                    'settlement_note' => 'transfer_to_connected_account_not_bank_payout',
                ];
            },
        );
    }

    /**
     * F3 connected-account bank payouts read endpoint (zero live Stripe calls).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function settlementsPayouts(Partner $partner, array $filters, int $page, int $perPage): array
    {
        return $this->querySettlementObjects(
            $partner,
            [StripeSettlementObject::TYPE_PAYOUT],
            $filters,
            $page,
            $perPage,
            static function (object $row, ?int $exponent): array {
                $rawCurrency = (string) $row->currency;

                return [
                    'provider_id' => (string) $row->provider_id,
                    'status' => (string) $row->status,
                    'amount_minor' => $exponent !== null ? (string) (int) $row->amount_minor : null,
                    'currency' => CurrencyPrecision::normalize($rawCurrency) ?? trim($rawCurrency),
                    'minor_unit_exponent' => $exponent,
                    'arrival_date' => $row->arrival_date !== null
                        ? CarbonImmutable::parse((string) $row->arrival_date, 'UTC')->toDateString()
                        : null,
                    'failure_code' => $row->failure_code !== null ? (string) $row->failure_code : null,
                    'failure_message' => $row->failure_message !== null ? (string) $row->failure_message : null,
                    'provider_event_created_at' => self::staticFormatUtcTimestamp($row->provider_event_created_at),
                    'is_conflicting' => (bool) $row->is_conflicting,
                ];
            },
        );
    }

    /**
     * F3 disputes read endpoint (zero live Stripe calls).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function settlementsDisputes(Partner $partner, array $filters, int $page, int $perPage): array
    {
        return $this->querySettlementObjects(
            $partner,
            [StripeSettlementObject::TYPE_DISPUTE],
            $filters,
            $page,
            $perPage,
            static function (object $row, ?int $exponent): array {
                $rawCurrency = (string) $row->currency;

                return [
                    'provider_id' => (string) $row->provider_id,
                    'booking_reference' => $row->booking_reference !== null ? (string) $row->booking_reference : null,
                    'status' => (string) $row->status,
                    'amount_minor' => $exponent !== null ? (string) (int) $row->amount_minor : null,
                    'fee_minor' => $exponent !== null && $row->fee_minor !== null ? (string) (int) $row->fee_minor : null,
                    'currency' => CurrencyPrecision::normalize($rawCurrency) ?? trim($rawCurrency),
                    'minor_unit_exponent' => $exponent,
                    'evidence_due_at' => $row->evidence_due_at !== null
                        ? self::staticFormatUtcTimestamp($row->evidence_due_at)
                        : null,
                    'provider_event_created_at' => self::staticFormatUtcTimestamp($row->provider_event_created_at),
                    'is_conflicting' => (bool) $row->is_conflicting,
                ];
            },
        );
    }

    /**
     * F4 partner-visible settlement statements index (issued & superseded only).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function statementsIndex(Partner $partner, array $filters, int $page, int $perPage, string $locale = 'en'): array
    {
        return $this->inReadSnapshot(function () use ($partner, $filters, $page, $perPage, $locale): array {
            $query = SettlementStatement::query()
                ->with(['supersedesStatement:id,statement_number', 'supersededByStatement:id,statement_number'])
                ->where('partner_id', (int) $partner->getKey())
                ->whereIn('status', self::VISIBLE_STATEMENT_STATUSES);

            if (isset($filters['currency']) && is_string($filters['currency']) && $filters['currency'] !== '') {
                $query->where('currency', $filters['currency']);
            }

            if (isset($filters['year'])) {
                $query->where('period_year', (int) $filters['year']);
            }

            if (isset($filters['month'])) {
                $query->where('period_month', (int) $filters['month']);
            }

            if (isset($filters['document_type']) && is_string($filters['document_type']) && $filters['document_type'] !== '') {
                $query->where('document_type', $filters['document_type']);
            }

            $total = (clone $query)->count();

            $statements = $query
                ->orderByDesc('period_year')
                ->orderByDesc('period_month')
                ->orderBy('currency')
                ->orderByDesc('version')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get();

            return [
                'data' => $statements
                    ->map(fn (SettlementStatement $s): array => $this->serializeStatementHeader($s, $locale))
                    ->values()
                    ->all(),
                'meta' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'document_classification' => SettlementStatement::CLASSIFICATION_NON_FISCAL,
                ],
            ];
        });
    }

    /**
     * F4 partner-visible statement detail + paginated lines.
     * Returns null (404) for drafts or other partners' statements.
     *
     * @return array<string, mixed>|null
     */
    public function statementShow(
        Partner $partner,
        string $statementNumber,
        int $page,
        int $perPage,
        string $locale = 'en',
    ): ?array {
        return $this->inReadSnapshot(function () use ($partner, $statementNumber, $page, $perPage, $locale): ?array {
            $statement = $this->findVisibleStatement($partner, $statementNumber);
            if ($statement === null) {
                return null;
            }

            $statement->loadMissing(['supersedesStatement:id,statement_number', 'supersededByStatement:id,statement_number']);

            $linesQuery = SettlementStatementLine::query()
                ->where('statement_id', $statement->id);

            $totalLines = (clone $linesQuery)->count();

            $lines = $linesQuery
                ->orderBy('line_number')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get()
                ->map(static function (SettlementStatementLine $line): array {
                    $exponent = CurrencyPrecision::minorUnitExponent($line->currency);

                    return [
                        'line_number' => (int) $line->line_number,
                        'booking_reference' => $line->booking_reference,
                        'line_type' => $line->line_type,
                        'direction' => $line->direction,
                        'amount_minor' => $exponent !== null ? (string) (int) $line->amount_minor : null,
                        'currency' => CurrencyPrecision::normalize($line->currency) ?? trim($line->currency),
                        'minor_unit_exponent' => $exponent,
                        'provenance' => $line->provenance,
                        'description' => $line->description,
                        'effective_at' => $line->effective_at->utc()->toIso8601String(),
                    ];
                })
                ->values()
                ->all();

            return [
                'data' => array_merge(
                    $this->serializeStatementHeader($statement, $locale),
                    ['lines' => $lines],
                ),
                'meta' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $totalLines,
                ],
            ];
        });
    }

    public function findVisibleStatement(Partner $partner, string $statementNumber): ?SettlementStatement
    {
        return SettlementStatement::query()
            ->where('partner_id', (int) $partner->getKey())
            ->where('statement_number', $statementNumber)
            ->whereIn('status', self::VISIBLE_STATEMENT_STATUSES)
            ->first();
    }

    /**
     * @param  list<string>  $objectTypes
     * @param  array<string, mixed>  $filters
     * @param  callable(object, ?int): array<string, mixed>  $mapper
     * @return array<string, mixed>
     */
    private function querySettlementObjects(
        Partner $partner,
        array $objectTypes,
        array $filters,
        int $page,
        int $perPage,
        callable $mapper,
    ): array {
        return $this->inReadSnapshot(function () use ($partner, $objectTypes, $filters, $page, $perPage, $mapper): array {
            $query = DB::table('stripe_settlement_objects as sso')
                ->leftJoin('bookings', 'bookings.id', '=', 'sso.booking_id')
                ->where('sso.partner_id', (int) $partner->getKey())
                ->whereIn('sso.object_type', $objectTypes);

            if (isset($filters['from']) && $filters['from'] instanceof CarbonImmutable) {
                $query->where('sso.provider_event_created_at', '>=', $filters['from']->utc()->toDateTimeString());
            }

            if (isset($filters['to_exclusive']) && $filters['to_exclusive'] instanceof CarbonImmutable) {
                $query->where('sso.provider_event_created_at', '<', $filters['to_exclusive']->utc()->toDateTimeString());
            }

            if (isset($filters['currency']) && is_string($filters['currency']) && $filters['currency'] !== '') {
                $query->where('sso.currency', $filters['currency']);
            }

            if (isset($filters['status']) && is_string($filters['status']) && $filters['status'] !== '') {
                $query->where('sso.status', $filters['status']);
            }

            $total = (clone $query)->count('sso.id');

            $rows = $query
                ->select([
                    'sso.provider_id',
                    'sso.object_type',
                    'bookings.reference as booking_reference',
                    'sso.status',
                    'sso.amount_minor',
                    'sso.fee_minor',
                    'sso.currency',
                    'sso.arrival_date',
                    'sso.failure_code',
                    'sso.failure_message',
                    'sso.evidence_due_at',
                    'sso.provider_event_created_at',
                    'sso.is_conflicting',
                ])
                ->orderByDesc('sso.provider_event_created_at')
                ->orderByDesc('sso.id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get();

            $items = [];
            foreach ($rows as $row) {
                $exponent = CurrencyPrecision::minorUnitExponent((string) $row->currency);
                $items[] = $mapper($row, $exponent);
            }

            return [
                'data' => $items,
                'meta' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                ],
            ];
        });
    }

    /** @return array<string, mixed> */
    private function serializeRule(CommissionRule $rule): array
    {
        return [
            'rule_code' => $rule->rule_code,
            'version' => (int) $rule->version,
            'rate_bps' => (int) $rule->rate_bps,
            'commission_base_policy' => $rule->commission_base_policy,
            'partial_refund_policy' => $rule->partial_refund_policy,
            'effective_from' => $rule->effective_from->utc()->toIso8601String(),
            'effective_until' => $rule->effective_until?->utc()->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeStatementHeader(SettlementStatement $statement, string $locale): array
    {
        $exponent = CurrencyPrecision::minorUnitExponent($statement->currency);

        return [
            'statement_number' => $statement->statement_number,
            'currency' => CurrencyPrecision::normalize($statement->currency) ?? trim($statement->currency),
            'minor_unit_exponent' => $exponent,
            'period_year' => (int) $statement->period_year,
            'period_month' => (int) $statement->period_month,
            'period_start_utc' => $statement->period_start_utc->utc()->toIso8601String(),
            'period_end_exclusive_utc' => $statement->period_end_exclusive_utc->utc()->toIso8601String(),
            'version' => (int) $statement->version,
            'document_type' => $statement->document_type,
            'document_classification' => $statement->document_classification,
            'fiscal_disclaimer' => SettlementStatementExportService::localizedDisclaimer($locale),
            'status' => $statement->status,
            'has_open_discrepancies' => (bool) $statement->has_open_discrepancies,
            'content_sha256' => $statement->content_sha256,
            'supersedes_statement_number' => $statement->supersedesStatement?->statement_number,
            'superseded_by_statement_number' => $statement->supersededByStatement?->statement_number,
            'totals' => $exponent !== null ? [
                'opening_balance_minor' => (string) (int) $statement->opening_balance_minor,
                'gross_sales_minor' => (string) (int) $statement->gross_sales_minor,
                'supplier_discounts_minor' => (string) (int) $statement->supplier_discounts_minor,
                'commission_minor' => (string) (int) $statement->commission_minor,
                'tax_withheld_minor' => (string) (int) $statement->tax_withheld_minor,
                'refund_principal_minor' => (string) (int) $statement->refund_principal_minor,
                'refund_commission_reversal_minor' => (string) (int) $statement->refund_commission_reversal_minor,
                'dispute_loss_minor' => (string) (int) $statement->dispute_loss_minor,
                'dispute_fee_minor' => (string) (int) $statement->dispute_fee_minor,
                'held_dispute_minor' => (string) (int) $statement->held_dispute_minor,
                'manual_adjustments_minor' => (string) (int) $statement->manual_adjustments_minor,
                'transferred_to_connect_minor' => (string) (int) $statement->transferred_to_connect_minor,
                'settled_bank_payout_minor' => (string) (int) $statement->settled_bank_payout_minor,
                'closing_balance_minor' => (string) (int) $statement->closing_balance_minor,
            ] : null,
            'issued_at' => $statement->issued_at?->utc()->toIso8601String(),
            'superseded_at' => $statement->superseded_at?->utc()->toIso8601String(),
        ];
    }

    private function applyReconciliationFilter(QueryBuilder $query, string $state): void
    {
        $discrepancyCondition = function (QueryBuilder $sub): void {
            $sub->whereExists(function (QueryBuilder $exc): void {
                $exc->selectRaw('1')
                    ->from('financial_reconciliation_exceptions as fre')
                    ->whereColumn('fre.booking_id', 'bookings.id')
                    ->whereIn('fre.status', self::OPEN_EXCEPTION_STATUSES);
            })->orWhereExists(function (QueryBuilder $sso): void {
                $sso->selectRaw('1')
                    ->from('stripe_settlement_objects as sso_c')
                    ->whereColumn('sso_c.booking_id', 'bookings.id')
                    ->where('sso_c.is_conflicting', true);
            });
        };

        $supportedCurrencies = array_keys(array_filter(
            array_combine(
                $codes = [
                    'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
                    'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND',
                    'AED', 'ARS', 'AUD', 'BGN', 'BRL', 'CAD', 'CHF', 'CNY', 'COP', 'CZK', 'DKK', 'EGP', 'EUR', 'GBP', 'HKD', 'HRK',
                    'HUF', 'IDR', 'ILS', 'INR', 'KES', 'MAD', 'MXN', 'MYR', 'NGN', 'NOK', 'NZD', 'PEN', 'PHP', 'PLN', 'QAR', 'RON',
                    'SAR', 'SEK', 'SGD', 'THB', 'TRY', 'TWD', 'TZS', 'UAH', 'USD', 'ZAR',
                ],
                $codes,
            ),
        ));

        $incompleteCondition = function (QueryBuilder $sub) use ($supportedCurrencies): void {
            $placeholders = implode(',', array_fill(0, count($supportedCurrencies), '?'));
            $sub->whereNull('bcs.id')
                ->orWhereRaw("UPPER(BTRIM(COALESCE(bcs.currency, bookings.currency))) NOT IN ({$placeholders})", $supportedCurrencies);

            if (DB::connection()->getDriverName() === 'pgsql') {
                $sub->orWhereExists(function (QueryBuilder $swe): void {
                    $swe->selectRaw('1')
                        ->from('stripe_webhook_events as swe')
                        ->whereNull('swe.processed_at')
                        ->whereRaw("(swe.financial_facts->>'booking_id') ~ '^[0-9]+$' AND (swe.financial_facts->>'booking_id')::bigint = bookings.id");
                });
            }
        };

        $hasGrossCondition = function (QueryBuilder $sub): void {
            $sub->selectRaw('1')
                ->from('supplier_earning_ledger_entries as sele_g')
                ->whereColumn('sele_g.booking_id', 'bookings.id')
                ->where('sele_g.entry_type', 'booking_gross_earning');
        };

        if ($state === 'discrepancy') {
            $query->where($discrepancyCondition);
        } elseif ($state === 'incomplete') {
            $query->whereNot($discrepancyCondition)
                ->where($incompleteCondition);
        } elseif ($state === 'reconciled') {
            $query->whereNot($discrepancyCondition)
                ->whereNot($incompleteCondition)
                ->whereExists($hasGrossCondition);
        } elseif ($state === 'pending') {
            $query->whereNot($discrepancyCondition)
                ->whereNot($incompleteCondition)
                ->whereNotExists($hasGrossCondition);
        }
    }

    /**
     * @param  list<int>  $bookingIds
     * @return array<int, array{rows: list<object>, has_gross: bool, provenance: ?string}>
     */
    private function loadLedgerAggregates(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }

        $rows = DB::table('supplier_earning_ledger_entries')
            ->selectRaw('booking_id, entry_type, direction, provenance, SUM(amount_minor)::text AS total_minor')
            ->whereIn('booking_id', $bookingIds)
            ->groupBy('booking_id', 'entry_type', 'direction', 'provenance')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $bookingId = (int) $row->booking_id;
            if (! isset($grouped[$bookingId])) {
                $grouped[$bookingId] = ['rows' => [], 'has_gross' => false, 'provenance' => null];
            }
            $grouped[$bookingId]['rows'][] = $row;
            if ((string) $row->entry_type === 'booking_gross_earning') {
                $grouped[$bookingId]['has_gross'] = true;
                $grouped[$bookingId]['provenance'] = (string) $row->provenance;
            }
        }

        return $grouped;
    }

    /**
     * @param  list<object>  $rows
     * @return array<string, string>
     */
    private function computeBookingAmounts(array $rows, string $platformDiscountMinor): array
    {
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
            'gross_minor' => $gross,
            'supplier_discount_minor' => $supplierDiscount,
            'platform_discount_minor' => $platformDiscountMinor,
            'tax_withheld_minor' => $taxWithheld,
            'commission_minor' => $commission,
            'refund_principal_minor' => $refundPrincipal,
            'refund_commission_reversal_minor' => $refundCommissionReversal,
            'dispute_hold_minor' => $disputeHold,
            'dispute_loss_minor' => $disputeLoss,
            'dispute_fee_minor' => $disputeFee,
            'manual_adjustment_minor' => $manualAdjustment,
            'net_supplier_earnings_minor' => $net,
        ];
    }

    /**
     * @param  list<int>  $bookingIds
     * @return array<int, array{transfer: ?string, payout: ?string, dispute: ?string, has_conflict: bool}>
     */
    private function loadLatestSettlementObjects(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }

        $rows = DB::table('stripe_settlement_objects')
            ->select(['booking_id', 'object_type', 'status', 'status_rank', 'is_conflicting', 'provider_event_created_at', 'id'])
            ->whereIn('booking_id', $bookingIds)
            ->whereIn('object_type', [
                StripeSettlementObject::TYPE_TRANSFER,
                StripeSettlementObject::TYPE_PAYOUT,
                StripeSettlementObject::TYPE_DISPUTE,
            ])
            ->orderByDesc('status_rank')
            ->orderByDesc('provider_event_created_at')
            ->orderByDesc('id')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $bookingId = (int) $row->booking_id;
            if (! isset($result[$bookingId])) {
                $result[$bookingId] = ['transfer' => null, 'payout' => null, 'dispute' => null, 'has_conflict' => false];
            }
            if ((bool) $row->is_conflicting) {
                $result[$bookingId]['has_conflict'] = true;
            }
            $type = (string) $row->object_type;
            if ($result[$bookingId][$type] === null) {
                $result[$bookingId][$type] = (string) $row->status;
            }
        }

        return $result;
    }

    /**
     * @param  list<int>  $bookingIds
     * @return array<int, true>
     */
    private function loadOpenExceptionBookingIds(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }

        $ids = DB::table('financial_reconciliation_exceptions')
            ->whereIn('booking_id', $bookingIds)
            ->whereIn('status', self::OPEN_EXCEPTION_STATUSES)
            ->pluck('booking_id');

        $set = [];
        foreach ($ids as $id) {
            $set[(int) $id] = true;
        }

        return $set;
    }

    /**
     * @param  list<int>  $bookingIds
     * @return array<int, true>
     */
    private function loadUnresolvedWebhookBookingIds(array $bookingIds): array
    {
        if ($bookingIds === [] || DB::connection()->getDriverName() !== 'pgsql') {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($bookingIds), '?'));
        $rows = DB::select(
            "SELECT DISTINCT (financial_facts->>'booking_id')::bigint AS booking_id
             FROM stripe_webhook_events
             WHERE processed_at IS NULL
               AND (financial_facts->>'booking_id') ~ '^[0-9]+$'
               AND (financial_facts->>'booking_id')::bigint IN ({$placeholders})",
            $bookingIds,
        );

        $set = [];
        foreach ($rows as $row) {
            $set[(int) $row->booking_id] = true;
        }

        return $set;
    }

    private function escapeLikePrefix(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function formatUtcTimestamp(mixed $value): ?string
    {
        return self::staticFormatUtcTimestamp($value);
    }

    private static function staticFormatUtcTimestamp(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601String();
        }

        return CarbonImmutable::parse((string) $value, 'UTC')->utc()->toIso8601String();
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
            return DB::transaction(static function () use ($callback): mixed {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

                return $callback();
            });
        }

        return $callback();
    }
}
