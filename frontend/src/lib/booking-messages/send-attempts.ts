import type { BookingMessageAudience, BookingMessageDraft } from '@/lib/api/booking-messages';

export interface BookingMessageScope {
  actorId: number;
  audience: BookingMessageAudience;
  token: string;
}

type FailedSendReason = 'requestFailed' | 'rateLimited' | 'unavailable';

export type BookingMessageAttempt = {
  payload: BookingMessageDraft;
} & (
  | { status: 'sending'; retrying: boolean }
  | { status: 'failed'; error: FailedSendReason }
);

const listeners = new Set<() => void>();
const attempts = new Map<string, BookingMessageAttempt>();
let activeScope: BookingMessageScope | null = null;

function sameScope(first: BookingMessageScope | null, second: BookingMessageScope) {
  return first?.actorId === second.actorId && first.audience === second.audience && first.token === second.token;
}

function notify() {
  listeners.forEach((listener) => listener());
}

export function setBookingMessageScope(scope: BookingMessageScope | null) {
  if (scope && sameScope(activeScope, scope)) return;

  activeScope = scope;
  if (attempts.size > 0) {
    attempts.clear();
    notify();
  }
}

export function subscribeBookingMessageAttempts(listener: () => void) {
  listeners.add(listener);
  return () => { listeners.delete(listener); };
}

export function getBookingMessageAttempt(scope: BookingMessageScope, reference: string) {
  return sameScope(activeScope, scope) ? attempts.get(reference) ?? null : null;
}

export function replaceBookingMessageAttempt(
  scope: BookingMessageScope,
  reference: string,
  previous: BookingMessageAttempt | null,
  next: BookingMessageAttempt | null,
) {
  // Ignore a result from a signed-out session or a request that has since been replaced.
  if (!sameScope(activeScope, scope) || getBookingMessageAttempt(scope, reference) !== previous) return false;

  if (next) attempts.set(reference, next);
  else attempts.delete(reference);
  notify();
  return true;
}
