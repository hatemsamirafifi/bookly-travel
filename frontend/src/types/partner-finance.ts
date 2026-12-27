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
