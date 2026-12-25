import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import enMessages from '../../../../../messages/en.json';
import { ApiError } from '@/lib/api/client';
import {
  getPartnerConnectReadiness,
  getPartnerFinanceSummary,
  initiatePartnerStripeOnboarding,
} from '@/lib/api/partner-finance';
import { PartnerFinanceOverview } from '../PartnerFinanceOverview';
import type {
  ConnectReadinessState,
  PartnerFinanceSummaryResponse,
  StripeConnectReadinessResponse,
} from '@/types/partner-finance';

function lookupMessage(root: unknown, path: string): string {
  const parts = path.split('.');
  let cur: unknown = root;
  for (const part of parts) {
    if (typeof cur !== 'object' || cur === null || !(part in cur)) {
      return path;
    }
    cur = (cur as Record<string, unknown>)[part];
  }
  return typeof cur === 'string' ? cur : path;
}

jest.mock('next-intl', () => ({
  useLocale: () => 'en',
  useTranslations: (namespace?: string) => (key: string, values?: Record<string, string | number>) => {
    const full = namespace ? `${namespace}.${key}` : key;
    let text = lookupMessage(enMessages, full);
    if (values) {
      for (const [k, v] of Object.entries(values)) {
        text = text.replaceAll(`{${k}}`, String(v));
      }
    }
    return text;
  },
}));

let mockSearchParams = new URLSearchParams();

jest.mock('next/navigation', () => ({
  useSearchParams: () => mockSearchParams,
}));

jest.mock('@/lib/hooks/useAuth', () => ({
  useAuth: () => ({ user: { id: 10, role: 'partner' }, sessionVersion: 1 }),
}));

jest.mock('@/lib/api/partner-finance', () => ({
  getPartnerFinanceSummary: jest.fn(),
  getPartnerConnectReadiness: jest.fn(),
  initiatePartnerStripeOnboarding: jest.fn(),
}));

const mockSummary = jest.mocked(getPartnerFinanceSummary);
const mockReadiness = jest.mocked(getPartnerConnectReadiness);
const mockOnboard = jest.mocked(initiatePartnerStripeOnboarding);

function renderOverview() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={client}>
      <PartnerFinanceOverview />
    </QueryClientProvider>,
  );
}

const sampleReadiness = (
  state: ConnectReadinessState,
  allowed = true,
): StripeConnectReadinessResponse => ({
  data: {
    state,
    observed_at: state === 'missing' ? null : '2026-12-25T10:00:00Z',
    is_stale: state === 'stale',
    freshness_window_hours: 24,
    capabilities:
      state === 'ready'
        ? {
            charges_enabled: true,
            payouts_enabled: true,
            details_submitted: true,
            onboarding_completed: true,
          }
        : state === 'restricted'
          ? {
              charges_enabled: true,
              payouts_enabled: false,
              details_submitted: true,
              onboarding_completed: false,
            }
          : {
              charges_enabled: null,
              payouts_enabled: null,
              details_submitted: null,
              onboarding_completed: null,
            },
    onboarding_action: {
      allowed,
      endpoint: '/api/partner/stripe/onboard',
    },
  },
});

const incompleteSummary: PartnerFinanceSummaryResponse = {
  data: {
    coverage: 'incomplete',
    coverage_reasons: ['unresolved_recovery_event', 'unverified_payment_record'],
    currencies: [
      {
        currency: 'EUR',
        minor_unit_exponent: 2,
        customer_payments: { verified_minor: '10000', legacy_recorded_minor: '5000' },
        completed_refunds: { verified_minor: '2500', legacy_recorded_minor: '0' },
      },
      {
        currency: 'JPY',
        minor_unit_exponent: 0,
        customer_payments: { verified_minor: '15000', legacy_recorded_minor: null },
        completed_refunds: { verified_minor: '0', legacy_recorded_minor: '0' },
      },
    ],
  },
  meta: {
    date_basis: 'recorded_utc',
    from: '2026-11-26',
    to_exclusive: '2026-12-26',
  },
};

beforeEach(() => {
  mockSearchParams = new URLSearchParams();
  mockSummary.mockReset();
  mockReadiness.mockReset();
  mockOnboard.mockReset();
});

it('renders currency-segregated verified vs legacy amounts, coverage reasons, and omits earnings/grand totals', async () => {
  mockSummary.mockResolvedValue(incompleteSummary);
  mockReadiness.mockResolvedValue(sampleReadiness('ready', false));

  renderOverview();

  expect(await screen.findByText('€100.00')).toBeInTheDocument();
  expect(screen.getByText('€50.00')).toBeInTheDocument();
  expect(screen.getByText('€25.00')).toBeInTheDocument();
  expect(screen.getByText('¥15,000')).toBeInTheDocument();
  expect(screen.getByText('Unavailable')).toBeInTheDocument();

  // Coverage notice and reasons rendered explicitly.
  expect(screen.getByText(/One or more historical payment events remain unresolved/i)).toBeInTheDocument();
  expect(screen.getByText(/lacks complete corroborating verification/i)).toBeInTheDocument();
  expect(screen.getByText(/No cross-currency grand total is calculated/i)).toBeInTheDocument();

  // Never display combined verified+legacy subtotal or payout balances.
  expect(screen.queryByText('€150.00')).not.toBeInTheDocument();
  expect(screen.queryByRole('button', { name: /Start or continue Stripe onboarding/i })).not.toBeInTheDocument();
});

it('validates UTC date range filter and refetches valid ranges', async () => {
  mockSummary.mockResolvedValue(incompleteSummary);
  mockReadiness.mockResolvedValue(sampleReadiness('ready', true));

  renderOverview();
  await screen.findByText('€100.00');

  fireEvent.change(screen.getByLabelText(/From \(UTC, inclusive\)/i), {
    target: { value: '2025-01-01' },
  });
  fireEvent.change(screen.getByLabelText(/To \(UTC, exclusive\)/i), {
    target: { value: '2026-01-03' },
  });
  fireEvent.click(screen.getByRole('button', { name: /Apply range/i }));
  expect(await screen.findByText(/cannot exceed 366 UTC calendar days/i)).toBeInTheDocument();

  fireEvent.change(screen.getByLabelText(/To \(UTC, exclusive\)/i), {
    target: { value: '2025-12-31' },
  });
  fireEvent.click(screen.getByRole('button', { name: /Apply range/i }));

  await waitFor(() => {
    expect(mockSummary).toHaveBeenCalledWith(
      { from: '2025-01-01', to_exclusive: '2025-12-31' },
      expect.any(AbortSignal),
    );
  });
});

it.each<ConnectReadinessState>(['ready', 'restricted', 'stale', 'unknown', 'missing'])(
  'renders Connect readiness state "%s" accurately',
  async (state) => {
    mockSummary.mockResolvedValue({
      data: { coverage: 'no_activity', coverage_reasons: [], currencies: [] },
      meta: { date_basis: 'recorded_utc', from: '2026-11-26', to_exclusive: '2026-12-26' },
    });
    mockReadiness.mockResolvedValue(sampleReadiness(state, true));

    renderOverview();

    const labels: Record<ConnectReadinessState, string> = {
      ready: 'Ready',
      restricted: 'Restricted',
      stale: 'Stale',
      unknown: 'Unknown',
      missing: 'Not connected',
    };
    expect(await screen.findByText(labels[state])).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Start or continue Stripe onboarding/i })).toBeInTheDocument();
  },
);

it('initiates explicit onboarding when allowed and surfaces return banner disclaimer', async () => {
  mockSearchParams = new URLSearchParams('onboarding=return');
  mockSummary.mockResolvedValue({
    data: { coverage: 'no_activity', coverage_reasons: [], currencies: [] },
    meta: { date_basis: 'recorded_utc', from: '2026-11-26', to_exclusive: '2026-12-26' },
  });
  mockReadiness.mockResolvedValue(sampleReadiness('restricted', true));
  mockOnboard.mockRejectedValueOnce(new ApiError('Forbidden', 403));

  renderOverview();

  expect(await screen.findByText(/Returning to this page does not update readiness/i)).toBeInTheDocument();
  fireEvent.click(await screen.findByRole('button', { name: /Start or continue Stripe onboarding/i }));

  await waitFor(() => {
    expect(mockOnboard).toHaveBeenCalledWith({
      return_url: `${window.location.origin}/en/partner/finance?onboarding=return`,
      refresh_url: `${window.location.origin}/en/partner/finance?onboarding=refresh`,
    });
  });
  expect(await screen.findByText(/do not have permission to start Stripe onboarding/i)).toBeInTheDocument();
});

it('handles 403 unauthorized/denied and transient errors with retry', async () => {
  mockSummary
    .mockRejectedValueOnce(new ApiError('Forbidden', 403))
    .mockResolvedValueOnce(incompleteSummary);
  mockReadiness.mockRejectedValueOnce(new ApiError('Down', 503));

  renderOverview();

  expect(await screen.findByText('Finance access unavailable')).toBeInTheDocument();
  expect(await screen.findByText('Unable to load readiness status')).toBeInTheDocument();
});
