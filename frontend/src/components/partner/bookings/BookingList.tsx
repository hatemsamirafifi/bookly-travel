'use client';

import { useState } from 'react';
import Link from 'next/link';
import { useTranslations, useLocale } from 'next-intl';
import { useQuery } from '@tanstack/react-query';
import { getBookings } from '@/lib/api/partner';
import { ApiError } from '@/lib/api/client';
import { useAuth } from '@/lib/hooks/useAuth';
import type { BookingPeriod, BookingStatus, PartnerBookingListItem } from '@/types/partner';
import { PartnerBookingListSkeleton } from '@/components/partner/layout/PartnerSkeleton';
import { Button } from '@/components/ui/button';
import { BookingFilters, type BookingFilterValues } from './BookingFilters';

const statusStyles: Record<BookingStatus, string> = {
  confirmed: 'bg-blue-50 text-blue-800',
  completed: 'bg-emerald-50 text-emerald-800',
  cancellation_requested: 'bg-amber-50 text-amber-900',
  cancelled: 'bg-red-50 text-red-800',
  pending_payment: 'bg-gray-100 text-gray-800',
  expired: 'bg-gray-100 text-gray-800',
  no_show: 'bg-gray-100 text-gray-800',
};

const periods: BookingPeriod[] = ['all', 'upcoming', 'history'];

export function BookingList({
  initialPeriod = 'all',
  initialStatus,
}: {
  initialPeriod?: BookingPeriod;
  initialStatus?: BookingStatus;
}) {
  const t = useTranslations('partner.bookings');
  const locale = useLocale();
  const { user } = useAuth();
  const [period, setPeriod] = useState(initialPeriod);
  const [draft, setDraft] = useState<BookingFilterValues>({ status: initialStatus });
  const [filters, setFilters] = useState(draft);
  const [page, setPage] = useState(1);
  const { data, isLoading, isFetching, error, refetch } = useQuery({
    queryKey: ['partner-bookings', user?.id, filters, period, page],
    queryFn: () => getBookings({ ...filters, period, page }),
    gcTime: 0,
    retry: false,
  });

  function link(booking: PartnerBookingListItem) {
    return data?.can_open_details ? (
      <Link className="font-semibold text-[#0A2540] underline underline-offset-2" href={`/${locale}/partner/bookings/${encodeURIComponent(booking.reference)}`}>
        {booking.reference}
      </Link>
    ) : booking.reference;
  }

  function statusBadge(status: BookingStatus) {
    const key = `status.${status}`;
    return (
      <span className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium ${statusStyles[status] ?? 'bg-gray-100 text-gray-800'}`}>
        {t.has(key) ? t(key) : t('detail.unavailable')}
      </span>
    );
  }

  function facts(booking: PartnerBookingListItem) {
    return {
      tour: booking.tour.title || t('detail.unavailable'),
      option: booking.option?.title,
      date: new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeZone: 'UTC' }).format(new Date(booking.tour_date)),
      time: [booking.tour_time, booking.departure?.timezone].filter(Boolean).join(' · '),
      amount: new Intl.NumberFormat(locale, { style: 'currency', currency: booking.total_price.currency }).format(booking.total_price.amount / 100),
      payment: booking.payment_status && t.has(`payment.${booking.payment_status}`)
        ? t(`payment.${booking.payment_status}`)
        : undefined,
    };
  }

  const denied = error instanceof ApiError && (error.status === 403 || error.status === 401);
  const bookings = data?.data ?? [];

  return (
    <div className="space-y-5">
      <h1 className="text-2xl font-bold text-[#0A2540]">{t('title')}</h1>
      <div className="flex flex-wrap gap-2" role="group" aria-label={t('filters.period')}>
        {periods.map((value) => (
          <Button key={value} type="button" variant={period === value ? 'default' : 'outline'} aria-pressed={period === value}
            onClick={() => { setPeriod(value); setPage(1); }}>
            {t(`period.${value}`)}
          </Button>
        ))}
      </div>
      <BookingFilters filters={draft} tours={data?.tours ?? []} onFiltersChange={setDraft}
        onApply={() => { setFilters(draft); setPage(1); }}
        onClear={() => { setDraft({}); setFilters({}); setPage(1); }} />

      {isLoading ? <PartnerBookingListSkeleton /> : error ? (
        <div className="space-y-3 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
          <p>{t(denied ? 'denied' : 'loadError')}</p>
          {!denied && <Button type="button" variant="outline" onClick={() => refetch()}>{t('detailPage.retry')}</Button>}
        </div>
      ) : (
        <section aria-busy={isFetching} aria-label={t('resultsLabel')} className="space-y-3">
          <p className="text-sm text-gray-600" role="status">{t('results', { count: data?.meta.total ?? 0 })}</p>
          {bookings.length === 0 ? (
            <div className="rounded-xl border border-gray-200 bg-white p-8 text-center">
              <h2 className="font-semibold text-[#0A2540]">{t('noBookings')}</h2>
              <p className="mt-1 text-sm text-gray-600">{t('noBookingsSubtitle')}</p>
            </div>
          ) : (
            <>
              <div className="hidden overflow-x-auto rounded-xl border border-gray-200 bg-white lg:block">
                <table className="w-full text-left text-sm">
                  <thead className="border-b border-gray-200 bg-gray-50 text-gray-700">
                    <tr>
                      {(['reference', 'tour', 'date', 'participants', 'total', 'status'] as const).map((key) => (
                        <th key={key} scope="col" className="px-4 py-3 font-semibold">{t(`detail.${key}`)}</th>
                      ))}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-gray-100">
                    {bookings.map((booking) => {
                      const row = facts(booking);
                      return (
                        <tr key={booking.id}>
                          <th scope="row" className="px-4 py-3 font-mono font-medium">{link(booking)}</th>
                          <td className="px-4 py-3">{row.tour}<span className="block text-xs text-gray-600">{row.option}</span></td>
                          <td className="px-4 py-3">{row.date}<span className="block text-xs text-gray-600">{row.time}</span></td>
                          <td className="px-4 py-3">{booking.total_participants}</td>
                          <td className="whitespace-nowrap px-4 py-3 font-medium">{row.amount}</td>
                          <td className="px-4 py-3">{statusBadge(booking.status)}<span className="block text-xs text-gray-600">{row.payment}</span></td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
              <ul className="space-y-3 lg:hidden">
                {bookings.map((booking) => {
                  const row = facts(booking);
                  return (
                    <li key={booking.id} className="space-y-2 rounded-xl border border-gray-200 bg-white p-4 text-sm">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="font-mono">{link(booking)}</span><span>{statusBadge(booking.status)}</span>
                      </div>
                      <h2 className="text-base font-semibold text-[#0A2540]">{row.tour}</h2>
                      {row.option && <p className="text-gray-700">{row.option}</p>}
                      <p className="text-gray-700">{[row.date, row.time].filter(Boolean).join(' · ')}</p>
                      <dl className="grid grid-cols-2 gap-2 border-t border-gray-100 pt-2">
                        <div><dt className="text-gray-600">{t('detail.participants')}</dt><dd>{booking.total_participants}</dd></div>
                        <div><dt className="text-gray-600">{t('detail.total')}</dt><dd>{row.amount}</dd></div>
                        {row.payment && <div><dt className="text-gray-600">{t('detail.paymentStatus')}</dt><dd>{row.payment}</dd></div>}
                      </dl>
                    </li>
                  );
                })}
              </ul>
            </>
          )}
          {data && data.meta.last_page > 1 && (
            <nav className="flex flex-wrap items-center justify-between gap-3" aria-label={t('pagination.label')}>
              <Button type="button" variant="outline" disabled={page <= 1 || isFetching} onClick={() => setPage(page - 1)}>{t('pagination.previous')}</Button>
              <span className="text-sm">{t('pagination.page', { page: data.meta.current_page, pages: data.meta.last_page })}</span>
              <Button type="button" variant="outline" disabled={page >= data.meta.last_page || isFetching} onClick={() => setPage(page + 1)}>{t('pagination.next')}</Button>
            </nav>
          )}
        </section>
      )}
    </div>
  );
}
