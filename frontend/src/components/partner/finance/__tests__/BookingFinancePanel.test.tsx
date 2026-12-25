import { render, screen } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import enMessages from '../../../../../messages/en.json';
import { ApiError, NotFoundError } from '@/lib/api/client';
import { getPartnerBookingFinance } from '@/lib/api/partner-finance';
import { BookingFinancePanel } from '../BookingFinancePanel';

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

jest.mock('@/lib/hooks/useAuth', () => ({
  useAuth: () => ({ user: { id: 10, role: 'partner' }, sessionVersion: 1 }),
}));

jest.mock('@/lib/api/partner-finance', () => ({
  getPartnerBookingFinance: jest.fn(),
}));

const mockGet = jest.mocked(getPartnerBookingFinance);

function renderPanel(reference = 'BKO-123456') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <BookingFinancePanel reference={reference} />
    </QueryClientProvider>,
  );
}

beforeEach(() => {
  mockGet.mockReset();
});

it('displays purchased booking price separately from recorded payments, refunds, and lifecycle badges', async () => {
  mockGet.mockResolvedValue({
    data: {
      booking_reference: 'BKO-123456',
      booking_status: 'cancelled',
      booking_price: {
        amount_minor: '12000',
        currency: 'EUR',
        minor_unit_exponent: 2,
      },
      coverage: 'complete',
      coverage_reasons: [],
      payment_states: ['recorded', 'pending'],
      refund_states: ['partial_recorded'],
      currencies: [
        {
          currency: 'EUR',
          minor_unit_exponent: 2,
          customer_payments: { verified_minor: '10000', legacy_recorded_minor: '0' },
          completed_refunds: { verified_minor: '3500', legacy_recorded_minor: '0' },
        },
      ],
    },
    meta: { date_basis: 'recorded_utc' },
  });

  renderPanel();

  expect(await screen.findByText('€120.00')).toBeInTheDocument();
  expect(screen.getByText('€100.00')).toBeInTheDocument();
  expect(screen.getByText('€35.00')).toBeInTheDocument();
  expect(screen.getByText('Recorded')).toBeInTheDocument();
  expect(screen.getByText('Pending')).toBeInTheDocument();
  expect(screen.getByText('Partial refund recorded')).toBeInTheDocument();
});

it('renders 403 denied and 404 unavailable states safely', async () => {
  mockGet.mockRejectedValueOnce(new ApiError('Forbidden', 403));
  const { unmount } = renderPanel();
  expect(await screen.findByText('Booking finance access unavailable')).toBeInTheDocument();
  unmount();

  mockGet.mockRejectedValueOnce(new NotFoundError('Not found'));
  renderPanel('BKO-MISSING');
  expect(await screen.findByText('Booking financial record unavailable')).toBeInTheDocument();
});
