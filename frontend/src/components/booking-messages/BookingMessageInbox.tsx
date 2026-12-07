'use client';

import { useState } from 'react';
import { useLocale, useTranslations } from 'next-intl';
import { useQuery } from '@tanstack/react-query';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useAuth } from '@/lib/hooks/useAuth';
import { getBookingMessageInbox, type BookingMessageAudience, type BookingMessageSession } from '@/lib/api/booking-messages';
import { BookingMessagePages, useBookingMessagePages } from './BookingMessagePages';
import { bookingConversationPath, bookingMessageDateFormat, bookingMessageError, bookingMessageLinkClass } from './booking-message-ui';

export function BookingMessageInbox({ audience }: { audience: BookingMessageAudience }) {
  const t = useTranslations('bookingMessages');
  const locale = useLocale();
  const { user, token, sessionVersion, isLoading } = useAuth();

  if (isLoading) return <p role="status">{t('loading')}</p>;
  if (!user || user.role !== audience || !token) return <p role="status">{t('unavailable')}</p>;

  return <Inbox key={`${user.id}:${sessionVersion}`} actorId={user.id}
    sessionVersion={sessionVersion} session={{ audience, locale, token }} />;
}

function Inbox({
  actorId, sessionVersion, session,
}: { actorId: number; sessionVersion: number; session: BookingMessageSession }) {
  const t = useTranslations('bookingMessages');
  const [entry, setEntry] = useState('');
  const [search, setSearch] = useState('');
  const pages = useBookingMessagePages();
  const { audience, locale } = session;
  const inbox = useQuery({
    queryKey: ['booking-message-inbox', audience, actorId, sessionVersion, locale, search, pages.before],
    queryFn: ({ signal }) => getBookingMessageInbox(session, { search, before: pages.before, signal }),
    gcTime: 0,
    retry: false,
    staleTime: 0,
    refetchOnWindowFocus: true,
  });

  const error = inbox.error && bookingMessageError(inbox.error);
  if (error === 'unavailable') return <p role="status">{t(error)}</p>;

  const dateFormat = bookingMessageDateFormat(locale);
  return (
    <div className="min-w-0 space-y-4 rounded-xl border border-border bg-surface p-4 sm:p-6">
      {audience === 'partner' && (
        <form role="search" aria-label={t('inboxTitle')} className="space-y-2" onSubmit={(event) => {
          event.preventDefault();
          pages.reset();
          setSearch(entry.trim());
        }}>
          <label htmlFor="booking-message-search" className="block text-sm font-medium text-primary">{t('search')}</label>
          <div className="flex flex-wrap items-center gap-2">
            <Input id="booking-message-search" type="search" value={entry} maxLength={100}
              onChange={(event) => setEntry(event.target.value)} className="w-full sm:max-w-sm" />
            <Button type="submit" variant="outline">{t('searchButton')}</Button>
            {search && <Button variant="ghost" type="button" onClick={() => {
              setEntry('');
              setSearch('');
              pages.reset();
            }}>{t('clearSearch')}</Button>}
          </div>
        </form>
      )}

      {inbox.isPending && <p role="status" className="text-sm text-text-muted">{t('loading')}</p>}
      {error ? (
        <div className="space-y-2">
          <p role="alert" className="text-sm text-error">{t(error)}</p>
          <Button type="button" variant="outline" onClick={() => void inbox.refetch()}>{t('retry')}</Button>
        </div>
      ) : inbox.data && (
        <>
          <p role="status" className="text-sm font-medium text-primary">
            {t('unread', { count: inbox.data.unread_count })}
          </p>
          {inbox.data.data.length === 0 ? (
            <p className="text-sm text-text-muted">{t(search ? 'noSearchResults' : 'emptyInbox')}</p>
          ) : (
            <ul className="divide-y divide-border border-y border-border">
              {inbox.data.data.map((row) => (
                <li key={row.booking_reference} className="grid items-center gap-1 py-3 text-sm sm:grid-cols-[minmax(0,1fr)_auto] sm:gap-4">
                  {/* Native fragment navigation keeps the anchor intact on cached booking routes. */}
                  <a href={bookingConversationPath(locale, audience, row.booking_reference)}
                    className={`${bookingMessageLinkClass} flex-col items-start justify-center break-words [overflow-wrap:anywhere]`}>
                    <span className="font-semibold">{row.title || row.booking_reference}</span>
                    {row.title && <span className="text-xs text-text-muted">{row.booking_reference}</span>}
                  </a>
                  <div className="flex flex-wrap items-center gap-x-3 gap-y-1 sm:justify-end">
                    <time dateTime={row.last_message_at} className="text-text-muted">{dateFormat.format(new Date(row.last_message_at))}</time>
                    {row.unread_count > 0 && (
                      <span className="rounded-full bg-accent/20 px-2.5 py-1 font-medium text-primary">
                        {t('unread', { count: row.unread_count })}
                      </span>
                    )}
                  </div>
                </li>
              ))}
            </ul>
          )}
        </>
      )}

      <BookingMessagePages {...pages} nextBefore={inbox.data?.next_before} />
    </div>
  );
}
