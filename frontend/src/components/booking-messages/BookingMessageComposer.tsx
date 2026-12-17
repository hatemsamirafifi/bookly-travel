'use client';

import { useId, useState, useSyncExternalStore } from 'react';
import { useTranslations } from 'next-intl';
import { useMutation } from '@tanstack/react-query';
import { Button } from '@/components/ui/button';
import { sendBookingMessage, type BookingMessageSession } from '@/lib/api/booking-messages';
import {
  getBookingMessageAttempt, replaceBookingMessageAttempt, subscribeBookingMessageAttempts,
  type BookingMessageAttempt,
} from '@/lib/booking-messages/send-attempts';
import { bookingMessageError } from './booking-message-ui';

const messageLimit = 2000;
const noServerAttempt = () => null;

function createRequestId() {
  if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();

  // randomUUID is restricted to secure contexts. Local HTTP still provides getRandomValues.
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

export function BookingMessageComposer({
  canSend, session, actorId, reference, onSent, onSendDenied,
}: {
  canSend: boolean | undefined;
  session: BookingMessageSession;
  actorId: number;
  reference: string;
  onSent: () => void;
  onSendDenied: () => void;
}) {
  const t = useTranslations('bookingMessages');
  const id = useId();
  const [draft, setDraft] = useState('');
  const scope = { actorId, audience: session.audience, token: session.token };
  const attempt = useSyncExternalStore(
    subscribeBookingMessageAttempts,
    () => getBookingMessageAttempt(scope, reference),
    noServerAttempt,
  );

  const send = useMutation({
    mutationFn: async ({ payload }: BookingMessageAttempt & { status: 'sending' }) => {
      await sendBookingMessage(session, reference, payload);
    },
    gcTime: 0,
    retry: false,
    onSuccess: (_, pending) => {
      if (!replaceBookingMessageAttempt(scope, reference, pending, null)) return;
      setDraft((current) => current.trim() === pending.payload.body ? '' : current);
      onSent();
    },
    onError: (error, pending) => {
      const kind = bookingMessageError(error);
      const failed: BookingMessageAttempt | null = kind === 'requestFailed' || kind === 'rateLimited' || (kind === 'unavailable' && pending.retrying)
        ? { payload: pending.payload, status: 'failed', error: kind }
        : null;
      if (!replaceBookingMessageAttempt(scope, reference, pending, failed)) return;
      if (kind === 'unavailable' || kind === 'conflict') onSendDenied();
    },
  });

  const body = draft.trim();
  const length = [...body].length;
  const pending = attempt?.status === 'sending';
  const failed = attempt?.status === 'failed' ? attempt : null;
  const error = pending ? null : failed?.error ?? (send.error && bookingMessageError(send.error));

  const sendMessage = () => {
    if (!canSend || attempt || !length || length > messageLimit) return;
    const next = {
      payload: { body, client_request_id: createRequestId() },
      status: 'sending' as const,
      retrying: false,
    };
    if (replaceBookingMessageAttempt(scope, reference, null, next)) send.mutate(next);
  };

  const retryMessage = () => {
    if (!failed || canSend === undefined) return;
    const next = { payload: failed.payload, status: 'sending' as const, retrying: true };
    if (replaceBookingMessageAttempt(scope, reference, failed, next)) send.mutate(next);
  };

  if (canSend === undefined) return null;

  return (
    <div className="space-y-2 border-t border-border pt-4">
      {canSend === false && <p role="status" className="text-sm text-text-muted">{t('readOnly')}</p>}
      {error && <p role="alert" className="text-sm text-error">{t(error)}</p>}
      {failed && (
        <div className="space-y-2 rounded-lg bg-surface-alt p-3">
          <p className="text-sm font-medium text-primary">{t('previousMessage')}</p>
          <p dir="auto" className="whitespace-pre-wrap text-sm text-primary [overflow-wrap:anywhere]">{failed.payload.body}</p>
          <Button type="button" variant="outline" onClick={retryMessage}>{t('retrySend')}</Button>
        </div>
      )}
      {canSend && (
        <form className="space-y-2" onSubmit={(event) => { event.preventDefault(); sendMessage(); }}>
          <label htmlFor={id} className="block text-sm font-medium text-primary">{t('composeLabel')}</label>
          <textarea id={id} rows={4} value={draft}
            onChange={(event) => setDraft(event.target.value)} aria-describedby={`${id}-length`}
            aria-invalid={length > messageLimit || undefined}
            className="w-full rounded-lg border border-border bg-surface px-3 py-2 text-primary focus-visible:outline-2 focus-visible:outline-focus" />
          <div className="flex flex-wrap items-center justify-between gap-2">
            <p id={`${id}-length`} className={`text-sm ${length > messageLimit ? 'text-error' : 'text-text-muted'}`}>
              {t('length', { count: length, max: messageLimit })}
            </p>
            <Button type="submit" loading={pending} disabled={Boolean(failed) || !length || length > messageLimit}>
              {t(pending ? 'sending' : 'send')}
            </Button>
          </div>
        </form>
      )}
      {pending && <p role="status" className={canSend ? 'sr-only' : 'text-sm text-text-muted'}>{t('sending')}</p>}
      {send.isSuccess && !attempt && <p role="status" className="text-sm text-text-muted">{t('sent')}</p>}
    </div>
  );
}
