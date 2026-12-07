import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { useAuth } from '@/lib/hooks/useAuth';
import type { BookingMessage, BookingMessageThread } from '@/lib/api/booking-messages';
import { BookingConversation } from '../BookingConversation';
import { BookingMessageInbox } from '../BookingMessageInbox';

jest.mock('@/lib/hooks/useAuth', () => ({ useAuth: jest.fn() }));
jest.mock('next-intl', () => ({
  useLocale: () => 'en',
  useTranslations: () => (key: string, values?: { count: number }) =>
    key === 'unread' ? `unread:${values?.count}` : key,
}));

const mockAuth = useAuth as jest.Mock;
const originalFetch = global.fetch;
const request = jest.fn<ReturnType<typeof fetch>, Parameters<typeof fetch>>();
const incoming: BookingMessage = {
  id: 12, body: '<strong>Meet at the gate</strong> https://example.test/payment',
  sender_name: null, sender_type: 'supplier', is_mine: false,
  created_at: '2026-12-07T12:15:00Z',
};
const outgoing: BookingMessage = {
  id: 13, body: 'I will be there.', sender_name: 'Test traveler', sender_type: 'traveler',
  is_mine: true, created_at: '2026-12-07T12:17:00Z',
};

function reply(body: unknown, status = 200) {
  return { status, ok: status >= 200 && status < 300, json: async () => body } as Response;
}

function thread(overrides: Partial<BookingMessageThread> = {}) {
  return reply({
    data: {
      messages: [], unread_count: 0, next_before: null,
      can_send: true, can_mark_read: true, can_report: true, ...overrides,
    },
  });
}

function view(node: ReactNode) {
  const queryClient = new QueryClient();
  const wrap = (child: ReactNode) => <QueryClientProvider client={queryClient}>{child}</QueryClientProvider>;
  const rendered = render(wrap(node));
  return { ...rendered, replace: (child: ReactNode) => rendered.rerender(wrap(child)) };
}

beforeEach(() => {
  global.fetch = request;
  request.mockReset();
  mockAuth.mockReturnValue({ user: { id: 1, role: 'traveler' }, token: 'traveler-fixture', sessionVersion: 1 });
});

afterEach(() => {
  global.fetch = originalFetch;
  window.history.replaceState({}, '', '/');
});

it('sends trimmed text, keeps the same UUID for an ambiguous retry, and accepts a server replay', async () => {
  const conversation = '/api/public/traveler/bookings/BOOK-1/messages';
  let complete: (response: Response) => void = () => {};
  request
    .mockResolvedValueOnce(thread())
    .mockRejectedValueOnce(new TypeError('Network interrupted'))
    .mockImplementationOnce(() => new Promise((resolve) => { complete = resolve; }))
    .mockResolvedValueOnce(thread({ messages: [outgoing] }));

  view(<BookingConversation audience="traveler" reference="BOOK-1" />);
  fireEvent.change(await screen.findByRole('textbox', { name: 'composeLabel' }), { target: { value: ' I will be there.  ' } });
  fireEvent.click(screen.getByRole('button', { name: 'send' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('requestFailed');
  const first = request.mock.calls[1][1];
  expect(request.mock.calls[1][0]).toEqual(expect.stringContaining(conversation));
  expect(first).toMatchObject({
    method: 'POST', cache: 'no-store',
    headers: { Authorization: 'Bearer traveler-fixture', 'Content-Type': 'application/json' },
  });
  expect(JSON.parse(first?.body as string)).toEqual({
    body: 'I will be there.',
    client_request_id: expect.stringMatching(/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/),
  });

  fireEvent.click(screen.getByRole('button', { name: 'retrySend' }));
  expect(await screen.findByRole('button', { name: 'sending' })).toBeDisabled();
  expect(request.mock.calls[2][1]?.body).toBe(first?.body);
  await act(async () => complete(reply({ data: outgoing })));
  expect(await screen.findByText('sent')).toBeInTheDocument();
  expect(await screen.findByText(outgoing.body)).toBeInTheDocument();
});

it('renders text literally and lets a read-only traveler advance the incoming read cursor', async () => {
  request.mockImplementation(async (resource, options) => {
    const url = String(resource);
    if (url.endsWith('/read')) return reply({ data: { unread_count: 0 } });
    const alreadyRead = request.mock.calls.some(([readUrl]) => String(readUrl).endsWith('/read'));
    expect(options?.headers).toMatchObject({ Authorization: 'Bearer traveler-fixture' });
    return thread({ messages: [outgoing, incoming], can_send: false, unread_count: alreadyRead ? 0 : 1 });
  });
  window.history.replaceState({}, '', '/en/my-bookings/BOOK-1#booking-conversation');
  const { container } = view(<BookingConversation audience="traveler" reference="BOOK-1" />);
  expect(await screen.findByText(incoming.body)).toBeInTheDocument();
  expect(container.querySelector('strong')).not.toBeInTheDocument();
  expect(screen.queryByRole('link', { name: 'https://example.test/payment' })).not.toBeInTheDocument();
  expect(screen.getByRole('region', { name: 'conversationTitle' })).toHaveFocus();
  expect(screen.getByText('sender.supplier')).toBeInTheDocument();
  expect(screen.getByText('readOnly')).toBeInTheDocument();
  expect(screen.queryByRole('textbox', { name: 'composeLabel' })).not.toBeInTheDocument();

  fireEvent.click(screen.getByRole('button', { name: 'markRead' }));
  expect(await screen.findByText('unread:0')).toBeInTheDocument();
  expect(request).toHaveBeenCalledWith(expect.stringMatching(/\/messages\/read$/),
    expect.objectContaining({ method: 'POST', body: JSON.stringify({ message_id: 12 }) }));
});

it('reports only an incoming message with the selected controlled reason', async () => {
  request
    .mockResolvedValueOnce(thread({ messages: [outgoing, incoming], can_send: false }))
    .mockResolvedValueOnce(reply({ data: {} }, 201));
  view(<BookingConversation audience="traveler" reference="BOOK-1" />);
  const trigger = await screen.findByRole('button', { name: 'report' });
  expect(screen.getAllByRole('button', { name: 'report' })).toHaveLength(1);
  trigger.focus();
  fireEvent.click(trigger);
  const dialog = screen.getByRole('dialog', { name: 'report' });
  fireEvent.change(within(dialog).getByLabelText('reportReason'), { target: { value: 'fraud' } });
  fireEvent.click(within(dialog).getByRole('button', { name: 'submitReport' }));
  expect(await within(dialog).findByRole('status')).toHaveTextContent('reported');
  expect(request).toHaveBeenLastCalledWith(expect.stringMatching(/\/messages\/12\/report$/),
    expect.objectContaining({ method: 'POST', body: JSON.stringify({ reason: 'fraud' }) }));
  fireEvent.keyDown(dialog, { key: 'Escape' });
  expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  expect(trigger).toHaveFocus();
});

it('removes private history after a scoped refresh returns 404', async () => {
  request.mockResolvedValueOnce(thread({ messages: [incoming] })).mockResolvedValueOnce(reply({}, 404));
  view(<BookingConversation audience="traveler" reference="BOOK-1" />);
  expect(await screen.findByText(incoming.body)).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'refresh' }));
  expect(await screen.findByText('unavailable')).toBeInTheDocument();
  expect(screen.queryByText(incoming.body)).not.toBeInTheDocument();
});

it('clears prior private history when the same user switches to credentials without a messaging grant', async () => {
  request.mockResolvedValueOnce(thread({ messages: [incoming] })).mockResolvedValueOnce(reply({}, 403));
  const component = <BookingConversation audience="traveler" reference="BOOK-1" />;
  const rendered = view(component);
  expect(await screen.findByText(incoming.body)).toBeInTheDocument();
  mockAuth.mockReturnValue({ user: { id: 1, role: 'traveler' }, token: 'restricted-fixture', sessionVersion: 2 });
  rendered.replace(<BookingConversation audience="traveler" reference="BOOK-1" />);
  expect(screen.queryByText(incoming.body)).not.toBeInTheDocument();
  expect(await screen.findByText('unavailable')).toBeInTheDocument();
  expect(request).toHaveBeenLastCalledWith(expect.any(String),
    expect.objectContaining({ headers: expect.objectContaining({ Authorization: 'Bearer restricted-fixture' }) }));
});

it('searches and pages suppliers through server cursors while using the authoritative total', async () => {
  mockAuth.mockReturnValue({ user: { id: 2, role: 'partner' }, token: 'supplier-fixture', sessionVersion: 1 });
  const row = { booking_reference: 'BOOK-1', title: 'Rome & ruins', last_message_at: incoming.created_at, unread_count: 1 };
  request
    .mockResolvedValueOnce(reply({ data: [row], next_before: null, unread_count: 4 }))
    .mockResolvedValueOnce(reply({ data: [row], next_before: 12, unread_count: 4 }))
    .mockResolvedValueOnce(reply({ data: [], next_before: null, unread_count: 4 }));
  view(<BookingMessageInbox audience="partner" />);
  expect(await screen.findByText('unread:4')).toBeInTheDocument();
  expect(screen.getByRole('link', { name: /Rome & ruins/ })).toHaveAttribute(
    'href', '/en/partner/bookings/BOOK-1#booking-conversation',
  );
  fireEvent.change(screen.getByRole('searchbox', { name: 'search' }), { target: { value: ' Rome & ruins ' } });
  fireEvent.click(screen.getByRole('button', { name: 'searchButton' }));
  fireEvent.click(await screen.findByRole('button', { name: 'older' }));
  expect(await screen.findByText('noSearchResults')).toBeInTheDocument();
  const urls = request.mock.calls.map(([url]) => new URL(String(url)));
  expect(urls.map((url) => url.pathname)).toEqual(Array(3).fill('/api/partner/booking-messages'));
  expect(urls[1].searchParams.get('search')).toBe('Rome & ruins');
  expect(urls[2].searchParams.get('search')).toBe('Rome & ruins');
  expect(urls[2].searchParams.get('before')).toBe('12');
  await waitFor(() => expect(screen.getByText('unread:4')).toBeInTheDocument());
});
