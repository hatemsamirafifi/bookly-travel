'use client';

import { useEffect, useId, useRef } from 'react';
import Link from 'next/link';
import { useLocale, useTranslations } from 'next-intl';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button } from '@/components/ui/button';
import { useAuth } from '@/lib/hooks/useAuth';
import {
  getBookingMessageThread, markBookingMessagesRead, type BookingMessageAudience, type BookingMessageSession, type BookingMessageThread,
} from '@/lib/api/booking-messages';
import { BookingMessageComposer } from './BookingMessageComposer';
import { BookingMessagePages, useBookingMessagePages } from './BookingMessagePages';
import { BookingMessageReport } from './BookingMessageReport';
import { bookingMessageDateFormat, bookingMessageError, bookingMessageInboxPath, bookingMessageLinkClass } from './booking-message-ui';

const conversationHash = '#booking-conversation';

export function BookingConversation({ audience, reference, anchorReady = true }: {
  audience: BookingMessageAudience; reference: string; anchorReady?: boolean;
}) {
  const t = useTranslations('bookingMessages');
  const locale = useLocale();
  const { user, token, sessionVersion } = useAuth();
  const id = useId();
  const section = useRef<HTMLElement>(null);
  const allowed = Boolean(reference && user?.role === audience && token);

  useEffect(() => {
    if (!allowed || !anchorReady) return;

    const frame = requestAnimationFrame(() => {
      // Next can append the fragment again when navigating a cached booking route.
      if (window.location.hash === conversationHash.repeat(2)) {
        window.history.replaceState(null, '', conversationHash);
      }
      if (window.location.hash === conversationHash) {
        section.current?.scrollIntoView?.();
        section.current?.focus({ preventScroll: true });
      }
    });
    return () => cancelAnimationFrame(frame);
  }, [allowed, anchorReady, locale, reference]);

  if (!allowed || !user || !token) return null;

  return (
    <section ref={section} id="booking-conversation" tabIndex={-1} aria-labelledby={id}
      className="min-w-0 scroll-mt-20 space-y-4 rounded-xl border border-border bg-surface p-4 focus:outline-2 focus:outline-focus sm:p-6">
      <div className="flex flex-wrap items-center justify-between gap-x-4">
        <h2 id={id} className="text-lg font-semibold text-primary">{t('conversationTitle')}</h2>
        <Link href={bookingMessageInboxPath(locale, audience)} className={bookingMessageLinkClass}>{t('inboxTitle')}</Link>
      </div>
      <Thread key={`${user.id}:${sessionVersion}:${locale}:${reference}`} reference={reference}
        actorId={user.id} sessionVersion={sessionVersion} session={{ audience, locale, token }} />
    </section>
  );
}

function Thread({
  actorId, sessionVersion, session, reference,
}: { actorId: number; sessionVersion: number; session: BookingMessageSession; reference: string }) {
  const t = useTranslations('bookingMessages');
  const queryClient = useQueryClient();
  const pages = useBookingMessagePages();
  const { audience, locale } = session;
  const threadKey = ['booking-message-thread', audience, actorId, sessionVersion, reference, locale] as const;
  const thread = useQuery({
    queryKey: [...threadKey, pages.before],
    queryFn: ({ signal }) => getBookingMessageThread(session, reference, pages.before, signal),
    gcTime: 0,
    retry: false,
    staleTime: 0,
    refetchOnWindowFocus: true,
    placeholderData: keepPreviousData,
  });

  const updateInbox = () => {
    void queryClient.invalidateQueries({ queryKey: ['booking-message-inbox', audience, actorId, sessionVersion] });
    if (audience === 'partner') {
      void queryClient.invalidateQueries({ queryKey: ['partner-action-center', actorId] });
    }
  };

  const refreshThread = () => { void thread.refetch(); };

  const markRead = useMutation({
    mutationFn: (messageId: number) => markBookingMessagesRead(session, reference, messageId),
    retry: false,
    gcTime: 0,
    onSuccess: ({ data }, messageId) => {
      queryClient.setQueriesData<{ data: BookingMessageThread }>({ queryKey: threadKey }, (previous) =>
        previous ? {
          data: {
            ...previous.data,
            unread_count: data.unread_count,
            read_through_id: Math.max(previous.data.read_through_id, messageId),
          },
        } : previous,
      );
      refreshThread();
      updateInbox();
    },
    onError: (error) => { if (bookingMessageError(error) === 'unavailable') refreshThread(); },
  });

  const problem = thread.error && bookingMessageError(thread.error);
  const threadDenied = problem === 'unavailable' || problem === 'conflict';
  const data = threadDenied ? undefined : thread.data?.data;
  const newestIncoming = data?.messages.find((message) => !message.is_mine);

  if (threadDenied) return <p role="status" className="text-sm text-text-muted">{t('unavailable')}</p>;

  const dateFormat = bookingMessageDateFormat(locale);
  return (
    <>
      {thread.isPending && <p role="status" className="text-sm text-text-muted">{t('loading')}</p>}
      {problem && <p role="alert" className="text-sm text-error">{t(problem)}</p>}
      {data && (
        <>
          <p className="rounded-lg bg-surface-alt px-3 py-2 text-sm text-primary">{t('safety')}</p>
          <div className="flex flex-wrap items-center justify-between gap-x-3">
            <p role="status" className="text-sm font-medium text-primary">{t('unread', { count: data.unread_count })}</p>
            <div className="flex flex-wrap gap-2">
              {data.can_mark_read && !thread.isPlaceholderData && newestIncoming && newestIncoming.id > data.read_through_id && (
                <Button variant="outline" size="sm" type="button" loading={markRead.isPending}
                  disabled={thread.isFetching} onClick={() => markRead.mutate(newestIncoming.id)}>{t('markRead')}</Button>
              )}
              <Button type="button" variant="ghost" size="sm" loading={thread.isFetching} onClick={refreshThread}>
                {t('refresh')}
              </Button>
            </div>
          </div>
          {markRead.error && <p role="alert" className="text-sm text-error">{t(bookingMessageError(markRead.error))}</p>}
          {data.messages.length === 0 ? (
            <p className="text-sm text-text-muted">{t('emptyThread')}</p>
          ) : (
            <ol className="space-y-3" aria-label={t('conversationTitle')} aria-busy={thread.isPlaceholderData || undefined}>
              {[...data.messages].reverse().map((message) => (
                <li key={message.id} className={`min-w-0 max-w-[95%] rounded-lg px-3 py-2 sm:max-w-[85%] ${message.is_mine ? 'ms-auto bg-accent/10' : 'bg-surface-alt'}`}>
                  <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1 text-sm [overflow-wrap:anywhere]">
                    <span className="font-semibold text-primary">{message.sender_name || t(`sender.${message.sender_type}`)}</span>
                    <time dateTime={message.created_at} className="text-xs text-text-muted">{dateFormat.format(new Date(message.created_at))}</time>
                  </div>
                  <p dir="auto" className="mt-1 whitespace-pre-wrap text-sm text-primary [overflow-wrap:anywhere]">{message.body}</p>
                  {!message.is_mine && data.can_report && !thread.isPlaceholderData && (
                    <BookingMessageReport messageId={message.id} session={session} reference={reference} onDenied={refreshThread} />
                  )}
                </li>
              ))}
            </ol>
          )}
        </>
      )}
      {!data && problem && <Button type="button" variant="outline" onClick={refreshThread}>{t('retry')}</Button>}
      <BookingMessagePages {...pages} nextBefore={thread.isPlaceholderData ? undefined : data?.next_before} />
      <BookingMessageComposer canSend={data?.can_send}
        session={session} actorId={actorId} reference={reference} onSendDenied={refreshThread}
        onSent={() => {
          pages.reset();
          void queryClient.invalidateQueries({ queryKey: threadKey });
          updateInbox();
        }}
      />
    </>
  );
}
