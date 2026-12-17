import { apiClient, buildSearchParams } from './client';

export type BookingMessageAudience = 'partner' | 'traveler';
export type BookingMessageReason = 'fraud' | 'harassment' | 'spam' | 'other';

export interface BookingMessage {
  id: number;
  body: string;
  sender_type: 'supplier' | 'traveler';
  sender_name: string | null;
  is_mine: boolean;
  created_at: string;
}

export interface BookingMessageInbox {
  data: {
    booking_reference: string;
    title: string | null;
    last_message_at: string;
    unread_count: number;
  }[];
  next_before: number | null;
  unread_count: number;
}

export interface BookingMessageThread {
  messages: BookingMessage[];
  next_before: number | null;
  can_send: boolean;
  can_mark_read: boolean;
  can_report: boolean;
  unread_count: number;
  read_through_id: number;
}

export interface BookingMessageDraft {
  body: string;
  client_request_id: string;
}

export interface BookingMessageSession {
  audience: BookingMessageAudience;
  token: string;
  locale: string;
}

const prefixes: Record<BookingMessageAudience, string> = {
  partner: '/api/partner',
  traveler: '/api/public/traveler',
};

function messageRequest<T>(
  { audience, token, locale }: BookingMessageSession,
  path: string,
  options: RequestInit = {},
) {
  return apiClient<T>(`${prefixes[audience]}${path}`, {
    ...options,
    cache: 'no-store',
    locale,
    headers: {
      Authorization: `Bearer ${token}`,
      ...(options.body ? { 'Content-Type': 'application/json' } : {}),
    },
  });
}

function threadPath(reference: string) {
  return `/bookings/${encodeURIComponent(reference)}/messages`;
}

export function getBookingMessageInbox(
  session: BookingMessageSession,
  { search, before, signal }: { search: string; before?: number; signal?: AbortSignal },
) {
  const params = buildSearchParams({ search, before }).toString();
  return messageRequest<BookingMessageInbox>(session, `/booking-messages${params && `?${params}`}`, { signal });
}

export function getBookingMessageThread(
  session: BookingMessageSession, reference: string, before?: number, signal?: AbortSignal,
) {
  return messageRequest<{ data: BookingMessageThread }>(
    session, `${threadPath(reference)}${before === undefined ? '' : `?before=${before}`}`, { signal },
  );
}

export function sendBookingMessage(session: BookingMessageSession, reference: string, draft: BookingMessageDraft) {
  return messageRequest<{ data: BookingMessage }>(session, threadPath(reference), {
    method: 'POST',
    body: JSON.stringify(draft),
  });
}

export function markBookingMessagesRead(session: BookingMessageSession, reference: string, messageId: number) {
  return messageRequest<{ data: { unread_count: number } }>(session, `${threadPath(reference)}/read`, {
    method: 'POST',
    body: JSON.stringify({ message_id: messageId }),
  });
}

export function reportBookingMessage(
  session: BookingMessageSession, reference: string, messageId: number, reason: BookingMessageReason,
) {
  return messageRequest<unknown>(session, `${threadPath(reference)}/${messageId}/report`, {
    method: 'POST',
    body: JSON.stringify({ reason }),
  });
}
