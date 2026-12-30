export type ProvenanceAmounts = {
  verified_minor: string | null;
  legacy_recorded_minor: string | null;
};

export type CurrencyBucket = {
  currency: string;
  minor_unit_exponent: number | null;
  customer_payments: ProvenanceAmounts;
  completed_refunds: ProvenanceAmounts;
};

export type CoverageStatus = 'complete' | 'no_activity' | 'incomplete';

export type CoverageReason =
  | 'ledger_mismatch'
  | 'missing_recorded_timestamp'
  | 'orphan_ledger_entry'
  | 'refund_without_complete_charge_evidence'
  | 'unresolved_recovery_event'
  | 'unresolved_refund_command'
  | 'unsupported_currency'
  | 'unverified_payment_record'
  | (string & {});

export type PartnerFinanceSummaryResponse = {
  data: {
    coverage: CoverageStatus;
    coverage_reasons: CoverageReason[];
    currencies: CurrencyBucket[];
  };
  meta: {
    date_basis: 'recorded_utc';
    from: string;
    to_exclusive: string;
  };
};

export type PaymentLifecycleState = 'recorded' | 'pending' | 'failed' | 'unknown';

export type RefundLifecycleState =
  | 'full_recorded'
  | 'partial_recorded'
  | 'recorded'
  | 'pending'
  | 'failed'
  | 'unknown';

export type BookingFinanceResponse = {
  data: {
    booking_reference: string;
    booking_status: string;
    booking_price: {
      amount_minor: string | null;
      currency: string | null;
      minor_unit_exponent: number | null;
    };
    coverage: CoverageStatus;
    coverage_reasons: CoverageReason[];
    payment_states: PaymentLifecycleState[];
    refund_states: RefundLifecycleState[];
    currencies: CurrencyBucket[];
  };
  meta: {
    date_basis: 'recorded_utc';
  };
};

export type ConnectReadinessState =
  | 'missing'
  | 'unknown'
  | 'restricted'
  | 'stale'
  | 'ready';

export type StripeConnectReadinessResponse = {
  data: {
    state: ConnectReadinessState;
    observed_at: string | null;
    is_stale: boolean;
    freshness_window_hours: number;
    capabilities: {
      charges_enabled: boolean | null;
      payouts_enabled: boolean | null;
      details_submitted: boolean | null;
      onboarding_completed: boolean | null;
    };
    onboarding_action: {
      allowed: boolean;
      endpoint: string;
    };
  };
};

export type BookingSupportCategory =
  | 'payment_or_refund'
  | 'booking_or_cancellation'
  | 'other_booking_issue';

export type BookingSupportStatus = 'open' | 'resolved';

export type BookingSupportRequestItem = {
  reference: string;
  booking_reference: string;
  category: BookingSupportCategory;
  status: BookingSupportStatus;
  request_body: string;
  resolution_body: string | null;
  follow_up_of_reference: string | null;
  created_at: string;
  resolved_at: string | null;
};

export type BookingSupportListResponse = {
  data: BookingSupportRequestItem[];
  meta: {
    next_cursor: string | null;
  };
};

export type BookingSupportDetailResponse = {
  data: BookingSupportRequestItem;
};

export type CreateBookingSupportPayload = {
  category: BookingSupportCategory;
  request_body: string;
  follow_up_of_reference?: string | null;
};

export const BOOKING_SUPPORT_CATEGORIES: readonly BookingSupportCategory[] = [
  'payment_or_refund',
  'booking_or_cancellation',
  'other_booking_issue',
] as const;

export const BOOKING_SUPPORT_MAX_LENGTH = 2000;

type FinanceCurrency = { currency: string; minor_unit_exponent: 0 | 2 | 3 | null };
export type FinancePageParams = { page?: number; per_page?: number };
export type FinancePageMeta = Required<FinancePageParams> & { total: number };
type FinanceDateParams = { from?: string; to_exclusive?: string; currency?: string };
type RecordedFinanceMeta = FinancePageMeta & {
  date_basis: 'recorded_utc';
  from: string;
  to_exclusive: string;
};
type MinorAmounts<Key extends string> = Record<`${Key}_minor`, string>;

export type FinanceProvenance =
  | 'verified_provider_effect' | 'legacy_recorded' | 'approved_manual_adjustment';
export type FinanceBalanceBucket =
  | 'pending_earnings' | 'available_earnings' | 'held_dispute'
  | 'transferred_to_connect' | 'settled_bank_payout' | 'platform_obligation';
export type FinanceLedgerEntryType =
  | 'booking_gross_earning' | 'booking_supplier_discount' | 'booking_commission'
  | 'booking_tax_withholding' | 'refund_principal' | 'refund_commission_reversal'
  | 'transfer_to_connect' | 'transfer_reversal' | 'bank_payout_settled'
  | 'dispute_hold' | 'dispute_release' | 'dispute_loss' | 'dispute_fee'
  | 'manual_adjustment' | 'reversal';
type FinanceSettlementChannel = 'stripe_destination_charge' | 'platform_held_untransferred' | 'pre_phase_f';
type FinanceReconciliationStatus = 'reconciled' | 'pending' | 'discrepancy' | 'incomplete';
type FinanceCommissionScope = 'product_override' | 'supplier_override' | 'performance_tier' | 'platform_default';
type FinanceCommissionPolicy = {
  commission_base_policy: 'gross_minus_supplier_discount' | 'gross_price' | 'gross_minus_stripe_fee';
  partial_refund_policy: 'proportional_commission_refund' | 'non_refundable_on_partial_refund_on_full' | 'strictly_non_refundable_platform_fee';
};

export type PartnerFinanceBookingItem = FinanceCurrency & {
  booking_reference: string;
  booking_status: string;
  tour_id: number | null;
  tour_slug: string | null;
  tour_date: string | null;
  recorded_at: string | null;
  provenance: FinanceProvenance;
  settlement_channel: FinanceSettlementChannel;
  commission_snapshot: (FinanceCommissionPolicy & {
    rule_code: string;
    rule_version: number;
    rule_scope: FinanceCommissionScope;
    rate_bps: number;
  }) | null;
  amounts: MinorAmounts<
    'gross' | 'supplier_discount' | 'platform_discount' | 'tax_withheld' | 'commission'
    | 'refund_principal' | 'refund_commission_reversal' | 'dispute_hold' | 'dispute_loss'
    | 'dispute_fee' | 'manual_adjustment' | 'net_supplier_earnings'
  > | null;
  lifecycle: {
    charge_status: 'verified_captured' | 'pending' | 'legacy_unverified';
    transfer_status: string;
    payout_status: string;
    dispute_status: string;
    reconciliation_status: FinanceReconciliationStatus;
  };
  coverage_reasons: CoverageReason[];
};
export type PartnerFinanceBookingsResponse = { data: PartnerFinanceBookingItem[]; meta: RecordedFinanceMeta };
export type PartnerFinanceBookingsParams = FinancePageParams & FinanceDateParams & {
  booking_status?: string;
  settlement_channel?: FinanceSettlementChannel;
  reconciliation_status?: FinanceReconciliationStatus;
  search?: string;
};

export type PartnerEarningsCurrencyBucket = FinanceCurrency & {
  balances: MinorAmounts<FinanceBalanceBucket> | null;
  provenance_breakdown: MinorAmounts<FinanceProvenance> | null;
};
export type PartnerEarningsLedgerEntry = FinanceCurrency & {
  id: number;
  booking_reference: string | null;
  entry_type: FinanceLedgerEntryType;
  direction: 'credit' | 'debit';
  balance_bucket: FinanceBalanceBucket;
  amount_minor: string | null;
  provenance: FinanceProvenance;
  reverses_entry_id: number | null;
  description: string;
  effective_at: string | null;
};
export type PartnerFinanceEarningsResponse = {
  data: {
    coverage: CoverageStatus;
    coverage_reasons: CoverageReason[];
    currencies: PartnerEarningsCurrencyBucket[];
    entries: PartnerEarningsLedgerEntry[];
  };
  meta: RecordedFinanceMeta & { transfer_is_not_payout_notice: true };
};
export type PartnerFinanceEarningsParams = FinancePageParams & FinanceDateParams & {
  bucket?: FinanceBalanceBucket;
  entry_type?: FinanceLedgerEntryType;
};

export type PartnerCommissionRuleSummary = FinanceCommissionPolicy & {
  rule_code: string;
  version: number;
  rate_bps: number;
  effective_from: string | null;
  effective_until: string | null;
};
export type PartnerPerformanceTierSummary = {
  tier_code: string;
  evaluation_period_start: string;
  evaluation_period_end: string;
  effective_from: string;
  effective_until: string | null;
  rule: PartnerCommissionRuleSummary | null;
};
type ProductCommissionRule = PartnerCommissionRuleSummary & { tour_id: number | null };
export type PartnerCommissionTermsResponse = {
  data: {
    precedence_order: FinanceCommissionScope[];
    effective_default_rule: PartnerCommissionRuleSummary;
    active_performance_tier: PartnerPerformanceTierSummary | null;
    active_supplier_override: PartnerCommissionRuleSummary | null;
    active_product_overrides: ProductCommissionRule[];
    upcoming_scheduled_rules: (ProductCommissionRule & { scope_type: FinanceCommissionScope })[];
  };
  meta: { editable_by_partner: false; affects_organic_ranking: false };
};

type FinanceSettlementItem = FinanceCurrency & {
  provider_id: string;
  status: string;
  amount_minor: string | null;
  provider_event_created_at: string | null;
  is_conflicting: boolean;
};
export type PartnerTransferItem = FinanceSettlementItem & {
  object_type: 'transfer' | 'transfer_reversal';
  booking_reference: string | null;
  settlement_note: 'transfer_to_connected_account_not_bank_payout';
};
export type PartnerPayoutItem = FinanceSettlementItem & {
  status: 'pending' | 'in_transit' | 'paid' | 'failed' | 'canceled';
  arrival_date: string | null;
  failure_code: string | null;
  failure_message: string | null;
};
export type PartnerDisputeItem = FinanceSettlementItem & {
  booking_reference: string | null;
  fee_minor: string | null;
  evidence_due_at: string | null;
};
export type PartnerSettlementsResponse<T> = { data: T[]; meta: FinancePageMeta };
export type PartnerSettlementsParams = FinancePageParams & FinanceDateParams & { status?: string };

type StatementClassification = 'settlement_statement_non_fiscal';
type StatementDocumentType = 'monthly_statement' | 'adjustment_statement' | 'credit_adjustment';
export type PartnerStatementHeader = FinanceCurrency & {
  statement_number: string;
  period_year: number;
  period_month: number;
  period_start_utc: string;
  period_end_exclusive_utc: string;
  version: number;
  document_type: StatementDocumentType;
  document_classification: StatementClassification;
  fiscal_disclaimer: string;
  status: 'issued' | 'superseded';
  has_open_discrepancies: boolean;
  content_sha256: string | null;
  supersedes_statement_number: string | null;
  superseded_by_statement_number: string | null;
  totals: MinorAmounts<
    'opening_balance' | 'gross_sales' | 'supplier_discounts' | 'commission' | 'tax_withheld'
    | 'refund_principal' | 'refund_commission_reversal' | 'dispute_loss' | 'dispute_fee'
    | 'held_dispute' | 'manual_adjustments' | 'transferred_to_connect'
    | 'settled_bank_payout' | 'closing_balance'
  > | null;
  issued_at: string | null;
  superseded_at: string | null;
};
export type PartnerStatementLine = FinanceCurrency & {
  line_number: number;
  booking_reference: string | null;
  line_type: string;
  direction: 'credit' | 'debit';
  amount_minor: string | null;
  provenance: FinanceProvenance;
  description: string;
  effective_at: string;
};
export type PartnerStatementsListResponse = {
  data: PartnerStatementHeader[];
  meta: FinancePageMeta & { document_classification: StatementClassification };
};
export type PartnerStatementDetailResponse = {
  data: PartnerStatementHeader & { lines: PartnerStatementLine[] };
  meta: FinancePageMeta;
};
export type PartnerStatementDetailParams = FinancePageParams & { locale?: string };
export type PartnerStatementsParams = PartnerStatementDetailParams & {
  currency?: string;
  year?: number;
  month?: number;
  document_type?: StatementDocumentType;
};
export type DownloadedStatementFile = {
  blob: Blob;
  filename: string;
  contentType: string | null;
  classification: string | null;
};
