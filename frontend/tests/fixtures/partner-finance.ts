import type {
  PartnerCommissionTermsResponse, PartnerDisputeItem, PartnerFinanceBookingsResponse,
  PartnerFinanceEarningsResponse, PartnerFinanceSummaryResponse, PartnerPayoutItem,
  PartnerStatementDetailResponse, PartnerStatementsListResponse, PartnerTransferItem, StripeConnectReadinessResponse,
} from '../../src/types/partner-finance';

const utc = '2026-12-15T10:22:01Z';
const eur = { currency: 'EUR', minor_unit_exponent: 2 } as const;
const currencyAmount = { ...eur, amount_minor: '17000' };
const provenance = 'verified_provider_effect';
const booking_reference = 'BKO-8K2M9Q';
export const financePage = { page: 1, per_page: 25, total: 1 };
const dateRange = { date_basis: 'recorded_utc', from: '2026-12-01', to_exclusive: '2027-01-01' } as const;
const ledgerEntry = { booking_reference, direction: 'debit', provenance, description: 'Ledger entry', effective_at: utc } as const;

export const summaryFixture: PartnerFinanceSummaryResponse = {
  data: { coverage: 'no_activity', coverage_reasons: [], currencies: [] },
  meta: dateRange,
};
export const readinessFixture: StripeConnectReadinessResponse = {
  data: {
    state: 'missing', observed_at: null, is_stale: false, freshness_window_hours: 24,
    capabilities: { charges_enabled: null, payouts_enabled: null, details_submitted: null, onboarding_completed: null },
    onboarding_action: { allowed: true, endpoint: '/api/partner/stripe/onboard' },
  },
};

export const earningsFixture: PartnerFinanceEarningsResponse = {
  data: {
    coverage: 'incomplete',
    coverage_reasons: ['unsupported_currency'],
    currencies: [
      {
        ...eur,
        balances: {
          pending_earnings_minor: '900719925474099399', available_earnings_minor: '100',
          held_dispute_minor: '200', transferred_to_connect_minor: '300',
          settled_bank_payout_minor: '400', platform_obligation_minor: '500',
        },
        provenance_breakdown: { verified_provider_effect_minor: '300', legacy_recorded_minor: '100', approved_manual_adjustment_minor: '0' },
      },
      {
        currency: 'JPY', minor_unit_exponent: 0,
        balances: {
          pending_earnings_minor: '1500', available_earnings_minor: '0', held_dispute_minor: '0',
          transferred_to_connect_minor: '0', settled_bank_payout_minor: '0', platform_obligation_minor: '0',
        },
        provenance_breakdown: { verified_provider_effect_minor: '1500', legacy_recorded_minor: '0', approved_manual_adjustment_minor: '0' },
      },
      { currency: 'ZZZ', minor_unit_exponent: null, balances: null, provenance_breakdown: null },
    ],
    entries: [{
      ...ledgerEntry, ...currencyAmount, id: 1042, entry_type: 'booking_commission',
      balance_bucket: 'pending_earnings', reverses_entry_id: null,
    }],
  },
  meta: { ...dateRange, ...financePage, transfer_is_not_payout_notice: true },
};

const policy = {
  commission_base_policy: 'gross_minus_supplier_discount',
  partial_refund_policy: 'proportional_commission_refund',
} as const;

export const bookingsFixture: PartnerFinanceBookingsResponse = {
  data: [{
    ...eur, booking_reference, booking_status: 'confirmed', tour_id: 14,
    tour_slug: 'giza-pyramids-private-tour', tour_date: '2026-12-20', recorded_at: utc,
    provenance, settlement_channel: 'stripe_destination_charge',
    commission_snapshot: { ...policy, rule_code: 'DEFAULT', rule_version: 1, rule_scope: 'platform_default', rate_bps: 1555 },
    amounts: {
      gross_minor: '20000', supplier_discount_minor: '0', platform_discount_minor: '0', tax_withheld_minor: '0',
      commission_minor: '3000', refund_principal_minor: '0', refund_commission_reversal_minor: '0',
      dispute_hold_minor: '0', dispute_loss_minor: '0', dispute_fee_minor: '0',
      manual_adjustment_minor: '-50', net_supplier_earnings_minor: '16950',
    },
    lifecycle: { charge_status: 'verified_captured', transfer_status: 'succeeded', payout_status: 'pending', dispute_status: 'none', reconciliation_status: 'reconciled' },
    coverage_reasons: [],
  }],
  meta: { ...dateRange, ...financePage },
};

const rule = { ...policy, rule_code: 'DEFAULT', version: 1, rate_bps: 1555, effective_from: utc, effective_until: null };
export const commissionFixture: PartnerCommissionTermsResponse = {
  data: {
    precedence_order: ['product_override', 'supplier_override', 'performance_tier', 'platform_default'],
    effective_default_rule: rule,
    active_performance_tier: null,
    active_supplier_override: null,
    active_product_overrides: [{ ...rule, tour_id: 14, rule_code: 'TOUR-14', rate_bps: 1000 }],
    upcoming_scheduled_rules: [{ ...rule, version: 2, scope_type: 'platform_default', tour_id: null, effective_from: '2027-02-01T00:00:00Z' }],
  },
  meta: { editable_by_partner: false, affects_organic_ranking: false },
};

const settlement = { ...currencyAmount, provider_event_created_at: utc, is_conflicting: false };
export const transferFixture: PartnerTransferItem = {
  ...settlement, provider_id: 'tr_example', booking_reference, object_type: 'transfer',
  status: 'succeeded', settlement_note: 'transfer_to_connected_account_not_bank_payout',
};
export const payoutFixture: PartnerPayoutItem = {
  ...settlement, provider_id: 'po_example', status: 'paid',
  arrival_date: '2026-12-16', failure_code: null, failure_message: null,
};
export const disputeFixture: PartnerDisputeItem = {
  ...settlement, provider_id: 'dp_example', booking_reference, status: 'needs_response',
  fee_minor: '2000', evidence_due_at: '2026-12-30T10:00:00Z',
};

const classification = 'settlement_statement_non_fiscal';
export const statementNumber = 'SST-2026-12-EUR-v2';
export const previousStatementNumber = 'SST-2026-12-EUR-v1';
export const statementDetailFixture: PartnerStatementDetailResponse = {
  data: {
    ...eur, statement_number: statementNumber, period_year: 2026, period_month: 12,
    period_start_utc: '2026-12-01T00:00:00Z', period_end_exclusive_utc: '2027-01-01T00:00:00Z',
    version: 2, document_type: 'monthly_statement', document_classification: classification,
    fiscal_disclaimer: 'Operational settlement statement — NOT a tax invoice or self-billing fiscal document.',
    status: 'issued', has_open_discrepancies: false, content_sha256: 'a'.repeat(64),
    supersedes_statement_number: previousStatementNumber, superseded_by_statement_number: null,
    totals: {
      opening_balance_minor: '0', gross_sales_minor: '20000', supplier_discounts_minor: '0',
      commission_minor: '3000', tax_withheld_minor: '0', refund_principal_minor: '0',
      refund_commission_reversal_minor: '0', dispute_loss_minor: '0', dispute_fee_minor: '0',
      held_dispute_minor: '0', manual_adjustments_minor: '0', transferred_to_connect_minor: '0',
      settled_bank_payout_minor: '0', closing_balance_minor: '17000',
    },
    issued_at: '2027-01-05T00:00:00Z', superseded_at: null,
    lines: [{ ...ledgerEntry, ...currencyAmount, line_number: 1, line_type: 'booking_commission' }],
  },
  meta: financePage,
};

const { lines: statementLines, ...statementHeader } = statementDetailFixture.data;
export const previousStatementFixture: PartnerStatementDetailResponse = {
  data: {
    ...statementHeader, lines: statementLines, statement_number: previousStatementNumber, version: 1,
    status: 'superseded', supersedes_statement_number: null, superseded_by_statement_number: statementNumber,
  },
  meta: financePage,
};
export const statementsFixture: PartnerStatementsListResponse = {
  data: [statementHeader],
  meta: { ...financePage, document_classification: classification },
};
