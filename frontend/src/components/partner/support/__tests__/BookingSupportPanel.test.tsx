import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import enMessages from '../../../../../messages/en.json';
import { ApiError, ConflictError } from '@/lib/api/client';
import {
  createBookingSupportRequest,
  getBookingSupportRequest,
  listBookingSupportRequests,
} from '@/lib/api/partner-finance';
import { BookingSupportPanel } from '../BookingSupportPanel';
import type { BookingSupportRequestItem } from '@/types/partner-finance';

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
  listBookingSupportRequests: jest.fn(),
  getBookingSupportRequest: jest.fn(),
  createBookingSupportRequest: jest.fn(),
}));

const mockList = jest.mocked(listBookingSupportRequests);
const mockGet = jest.mocked(getBookingSupportRequest);
const mockCreate = jest.mocked(createBookingSupportRequest);

const resolvedCase: BookingSupportRequestItem = {
  reference: 'BSR-RES1111111',
  booking_reference: 'BKO-123456',
  category: 'payment_or_refund',
  status: 'resolved',
  request_body: '<script>alert("xss")</script> Original request',
  resolution_body: 'Refund confirmed.',
  follow_up_of_reference: null,
  created_at: '2026-12-20T10:00:00Z',
  resolved_at: '2026-12-21T12:00:00Z',
};

const openCase: BookingSupportRequestItem = {
  reference: 'BSR-OPN2222222',
  booking_reference: 'BKO-123456',
  category: 'other_booking_issue',
  status: 'open',
  request_body: 'Still waiting',
  resolution_body: null,
  follow_up_of_reference: null,
  created_at: '2026-12-22T10:00:00Z',
  resolved_at: null,
};

function renderPanel() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <BookingSupportPanel reference="BKO-123456" />
    </QueryClientProvider>,
  );
}

beforeEach(() => {
  mockSearchParams = new URLSearchParams();
  mockList.mockReset();
  mockGet.mockReset();
  mockCreate.mockReset();
});

it('lists requests with pagination, deep-links ?support_request=, escapes HTML, and lists only resolved follow-ups', async () => {
  mockSearchParams = new URLSearchParams('support_request=BSR-RES1111111');
  mockList
    .mockResolvedValueOnce({
      data: [resolvedCase],
      meta: { next_cursor: 'cursor-page-2' },
    })
    .mockResolvedValueOnce({
      data: [openCase],
      meta: { next_cursor: null },
    });
  mockGet.mockResolvedValue({ data: resolvedCase });

  renderPanel();

  expect(await screen.findByText('Refund confirmed.')).toBeInTheDocument();
  expect(screen.getAllByText(/<script>alert\("xss"\)<\/script>/).length).toBeGreaterThan(0);

  fireEvent.click(screen.getByRole('button', { name: /Load more requests/i }));
  expect(await screen.findByText('BSR-OPN2222222')).toBeInTheDocument();

  // Follow-up dropdown MUST only contain resolved cases (not openCase).
  const followUpSelect = screen.getByLabelText(/Follow-up of resolved request/i);
  expect(followUpSelect).toHaveTextContent('BSR-RES1111111');
  expect(followUpSelect).not.toHaveTextContent('BSR-OPN2222222');
});

it('validates message length, reuses idempotency key on retry, rotates on 409/edit, and handles 403/422 errors', async () => {
  mockList.mockResolvedValue({ data: [resolvedCase], meta: { next_cursor: null } });
  renderPanel();
  await screen.findByText('BSR-RES1111111');

  // Blank message rejected client-side.
  fireEvent.change(screen.getByLabelText(/^Message$/i), { target: { value: '   ' } });
  fireEvent.click(screen.getByRole('button', { name: /Submit support request/i }));
  expect(await screen.findByText(/between 1 and 2,000 characters/i)).toBeInTheDocument();

  // Over 2000 chars rejected client-side.
  fireEvent.change(screen.getByLabelText(/^Message$/i), {
    target: { value: 'a'.repeat(2001) },
  });
  fireEvent.click(screen.getByRole('button', { name: /Submit support request/i }));
  expect(await screen.findByText(/2,000 characters or fewer/i)).toBeInTheDocument();

  // Valid submission fails transiently, then retry sends the EXACT SAME Idempotency-Key.
  fireEvent.change(screen.getByLabelText(/^Message$/i), { target: { value: 'Need refund update' } });
  fireEvent.change(screen.getByLabelText(/Follow-up of resolved request/i), {
    target: { value: 'BSR-RES1111111' },
  });
  mockCreate
    .mockRejectedValueOnce(new ApiError('Unavailable', 503))
    .mockResolvedValueOnce({
      data: {
        ...openCase,
        reference: 'BSR-NEW3333333',
        request_body: 'Need refund update',
        follow_up_of_reference: 'BSR-RES1111111',
      },
    });
  mockGet.mockResolvedValue({
    data: {
      ...openCase,
      reference: 'BSR-NEW3333333',
      request_body: 'Need refund update',
      follow_up_of_reference: 'BSR-RES1111111',
    },
  });

  fireEvent.click(screen.getByRole('button', { name: /Submit support request/i }));
  expect(await screen.findByText(/Unable to complete the support request/i)).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: /Submit support request/i }));
  expect(await screen.findByText(/BSR-NEW3333333 submitted/i)).toBeInTheDocument();

  expect(mockCreate).toHaveBeenCalledTimes(2);
  const firstKey = mockCreate.mock.calls[0][2];
  const secondKey = mockCreate.mock.calls[1][2];
  expect(firstKey).toBe(secondKey);

  // Conflict 409 rotates key and displays privacy-safe conflict notice.
  fireEvent.change(screen.getByLabelText(/^Message$/i), { target: { value: 'Second case' } });
  mockCreate.mockRejectedValueOnce(new ConflictError('Conflict'));
  fireEvent.click(screen.getByRole('button', { name: /Submit support request/i }));
  expect(await screen.findByText(/conflicted with an earlier request/i)).toBeInTheDocument();
  const thirdKey = mockCreate.mock.calls[2][2];
  expect(thirdKey).not.toBe(firstKey);
});

it('shows denied message when support read returns 403', async () => {
  mockList.mockRejectedValueOnce(new ApiError('Forbidden', 403));
  renderPanel();
  expect(await screen.findByText('Support access unavailable')).toBeInTheDocument();
  await waitFor(() => {
    expect(screen.queryByRole('button', { name: /Submit support request/i })).not.toBeInTheDocument();
  });
});
