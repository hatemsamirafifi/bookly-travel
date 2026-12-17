import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ApiError } from '@/lib/api/client';
import { getPartnerActionCenter } from '@/lib/api/partner';
import type { PartnerActionCenter } from '@/types/partner';
import PartnerDashboardPage from '../page';

jest.mock('@/lib/hooks/useAuth', () => ({
  useAuth: () => ({ user: { id: 1 }, token: 'partner-fixture', sessionVersion: 1 }),
}));

jest.mock('@/lib/api/partner', () => ({
  getPartnerActionCenter: jest.fn(),
  getOnboardingStatus: jest.fn().mockResolvedValue({ data: null }),
}));

jest.mock('@/components/partner/layout/PartnerSkeleton', () => ({
  PartnerAnalyticsSkeleton: () => <div data-testid="analytics-skeleton" />,
}));

jest.mock('next-intl', () => ({
  useLocale: () => 'en',
  useTranslations: () => (key: string, values?: { count: number }) =>
    key === 'unread' ? `unread:${values?.count}` : key,
}));

const getDashboard = jest.mocked(getPartnerActionCenter);

const data: PartnerActionCenter = {
  bookings: {
    today: 1, upcoming_confirmed: 9, participants: 25,
    missing_pickup: 0, timing_unknown: 0, cancellation_requests: 0,
    departures: [{
      reference: 'BKO-TEST02', title: 'Rome private tour', status: 'confirmed',
      participants: 2, date: '2026-12-07', time: '14:00', timezone: 'Europe/Rome', missing_pickup: false,
    }],
  },
  products: { counts: {}, warnings: [], horizon_days: 90 },
  account: { approval: 'approved', stripe: 'ready' },
  messages: null,
  navigation: { bookings: true, details: true, products: true },
};

function renderPage() {
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <PartnerDashboardPage />
    </QueryClientProvider>,
  );
}

beforeEach(() => {
  getDashboard.mockReset();
});

it('shows the loading skeleton while the action center loads', () => {
  getDashboard.mockReturnValue(new Promise(() => {}));
  renderPage();
  expect(screen.getByTestId('analytics-skeleton')).toBeInTheDocument();
});

it('shows recorded counts and links to an authorized owned booking', async () => {
  getDashboard.mockResolvedValue({ data });
  renderPage();
  expect(await screen.findByText('9')).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'BKO-TEST02' })).toHaveAttribute('href', '/en/partner/bookings/BKO-TEST02');
  expect(screen.getByText('14:00 · Europe/Rome')).toBeInTheDocument();
});

it('shows an error with a retry that reloads the dashboard', async () => {
  getDashboard.mockRejectedValueOnce(new ApiError('Unavailable', 503)).mockResolvedValue({ data });
  renderPage();
  expect(await screen.findByRole('alert')).toBeInTheDocument();
  fireEvent.click(screen.getByText('retry'));
  await waitFor(() => expect(getDashboard).toHaveBeenCalledTimes(2));
  expect(await screen.findByText('9')).toBeInTheDocument();
});

it('shows an access denied state without loading booking information', async () => {
  getDashboard.mockRejectedValue(new ApiError('Forbidden', 403));
  renderPage();
  expect(await screen.findByText('actionCenter.denied')).toBeInTheDocument();
  expect(screen.queryByRole('link', { name: 'BKO-TEST02' })).not.toBeInTheDocument();
});

it.each([0, 4])('shows the authoritative messaging count %s and permits inbox navigation', async (unread_count) => {
  getDashboard.mockResolvedValue({ data: { ...data, messages: { unread_count } } });
  renderPage();
  expect(await screen.findByText(`unread:${unread_count}`)).toBeInTheDocument();
  expect(getDashboard).toHaveBeenCalledWith('en', 'partner-fixture');
  expect(screen.getByRole('link', { name: 'openInbox' })).toHaveAttribute('href', '/en/partner/booking-messages');
});

it('omits the messaging card when access is unavailable', async () => {
  getDashboard.mockResolvedValue({ data });
  renderPage();
  await screen.findByText('9');
  expect(screen.queryByRole('link', { name: 'openInbox' })).not.toBeInTheDocument();
});
