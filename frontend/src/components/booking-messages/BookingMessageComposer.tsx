'use client';

import { useId, useRef, useState } from 'react';
import { useTranslations } from 'next-intl';
import { useMutation } from '@tanstack/react-query';
import { Button } from '@/components/ui/button';
import { sendBookingMessage, type BookingMessageDraft, type BookingMessageSession } from '@/lib/api/booking-messages';
import { bookingMessageError } from './booking-message-ui';

const messageLimit = 2000;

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
  canSend, session, reference, onSent, onSendDenied,
}: {
  canSend: boolean | undefined;
  session: BookingMessageSession;
  reference: string;
  onSent: () => void;
  onSendDenied: () => void;
}) {
  const t = useTranslations('bookingMessages');
  const id = useId();
  const [draft, setDraft] = useState('');
  const attempt = useRef<BookingMessageDraft>(null);

  const send = useMutation({
    mutationFn: async (payload: BookingMessageDraft) => { await sendBookingMessage(session, reference, payload); },
    gcTime: 0,
    retry: false,
    onSuccess: () => {
      attempt.current = null;
      setDraft('');
      onSent();
    },
    onError: (error) => {
      const kind = bookingMessageError(error);
      if (kind === 'unavailable' || kind === 'conflict') onSendDenied();
    },
  });

  const body = draft.trim();
  const length = [...body].length;
  const error = send.error && bookingMessageError(send.error);
  const retry = send.isError && send.variables?.body === body;
  const retryable = canSend !== undefined && retry && (error === 'requestFailed' || error === 'rateLimited');
  const allowSubmit = canSend || retryable;

  if (canSend === undefined && !send.isPending && !error) return null;

  return (
    <div className="space-y-2 border-t border-border pt-4">
      {canSend === false && <p role="status" className="text-sm text-text-muted">{t('readOnly')}</p>}
      {(canSend || send.isPending || retryable) && (
        <form className="space-y-2" onSubmit={(event) => {
          event.preventDefault();
          if (send.isPending || !allowSubmit || !length || length > messageLimit) return;
          if (attempt.current?.body !== body) {
            attempt.current = { body, client_request_id: createRequestId() };
          }
          send.mutate(attempt.current);
        }}>
          <label htmlFor={id} className="block text-sm font-medium text-primary">{t('composeLabel')}</label>
          <textarea id={id} rows={4} value={draft} readOnly={!canSend || send.isPending}
            onChange={(event) => setDraft(event.target.value)} aria-describedby={`${id}-length`}
            aria-invalid={length > messageLimit || undefined}
            className="w-full rounded-lg border border-border bg-surface px-3 py-2 text-primary focus-visible:outline-2 focus-visible:outline-focus" />
          <div className="flex flex-wrap items-center justify-between gap-2">
            <p id={`${id}-length`} className={`text-sm ${length > messageLimit ? 'text-error' : 'text-text-muted'}`}>
              {t('length', { count: length, max: messageLimit })}
            </p>
            <Button type="submit" loading={send.isPending} disabled={!allowSubmit || !length || length > messageLimit}>
              {t(send.isPending ? 'sending' : retry ? 'retrySend' : 'send')}
            </Button>
          </div>
        </form>
      )}
      {error && <p role="alert" className="text-sm text-error">{t(error)}</p>}
      {send.isSuccess && <p role="status" className="text-sm text-text-muted">{t('sent')}</p>}
    </div>
  );
}
