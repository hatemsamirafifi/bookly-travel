'use client';

import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useTranslations, useLocale } from 'next-intl';
import { updateBookingStatus, requestBookingCancellation } from '@/lib/api/partner';
import { Button } from '@/components/ui/button';
import type { PartnerBooking } from '@/types/partner';

interface BookingDetailProps {
  booking: PartnerBooking;
}

export function BookingDetail({ booking }: BookingDetailProps) {
  const t = useTranslations('partner.bookings');
  const locale = useLocale();
  const queryClient = useQueryClient();
  const [cancellationOpen, setCancellationOpen] = useState(false);
  const [reason, setReason] = useState('');

  const canMarkCompleted = booking.can_complete ?? (
    booking.can_manage !== false && booking.status === 'confirmed'
      && booking.tour_date < new Date().toISOString().slice(0, 10)
  );
  const canRequestCancellation = booking.can_request_cancellation
    ?? (booking.can_manage !== false && booking.status === 'confirmed');

  const markCompletedMutation = useMutation({
    mutationFn: () => updateBookingStatus(booking.reference, 'completed'),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['partner-bookings'] });
      queryClient.invalidateQueries({ queryKey: ['partner-booking'] });
      queryClient.invalidateQueries({ queryKey: ['partner-action-center'] });
    },
  });

  const requestCancellationMutation = useMutation({
    mutationFn: (reason: string) =>
      requestBookingCancellation(booking.reference, reason),
    onSuccess: () => {
      setCancellationOpen(false);
      setReason('');
      queryClient.invalidateQueries({ queryKey: ['partner-bookings'] });
      queryClient.invalidateQueries({ queryKey: ['partner-booking'] });
      queryClient.invalidateQueries({ queryKey: ['partner-action-center'] });
    },
  });

  const handleMarkCompleted = () => {
    markCompletedMutation.mutate();
  };

  const statusKey = `status.${booking.status}`;
  const statusLabel = t.has(statusKey) ? t(statusKey) : t('detail.unavailable');
  const statusStyle: Record<string, string> = {
    confirmed: 'bg-blue-50 text-blue-700 border-blue-200',
    completed: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    cancelled: 'bg-red-50 text-red-700 border-red-200',
    cancellation_requested: 'bg-amber-50 text-amber-700 border-amber-200',
    pending_payment: 'bg-gray-50 text-gray-700 border-gray-200',
    expired: 'bg-gray-50 text-gray-500 border-gray-200',
    no_show: 'bg-gray-50 text-gray-500 border-gray-200',
  };

  const dateFormat = new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeZone: 'UTC' });
  const formatDate = (date: string) => dateFormat.format(new Date(date));
  const formatTime = (date: string, timeZone?: string) =>
    new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short', timeZone }).format(new Date(date));
  const price = /^[A-Z]{3}$/.test(booking.currency ?? '')
    ? new Intl.NumberFormat(locale, { style: 'currency', currency: booking.currency })
    : null;
  const paymentLabel = booking.payment_status && t.has(`payment.${booking.payment_status}`)
    ? t(`payment.${booking.payment_status}`) : t('detail.unavailable');

  return (
    <div className="bg-white rounded-xl border border-gray-200 overflow-hidden">
      {/* Header with status badge */}
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-4 sm:px-6">
        <div className="flex items-center gap-3">
          <h1 className="text-lg font-semibold text-[#0A2540]">{t('detail.title')}</h1>
          <span
            className={`inline-flex px-2.5 py-0.5 rounded-full text-xs font-medium border ${
              statusStyle[booking.status] ?? 'bg-gray-50 text-gray-700 border-gray-200'
            }`}
          >
            {statusLabel}
          </span>
        </div>
        <span className="font-mono text-sm text-gray-500">{booking.reference}</span>
      </div>

      <div className="space-y-5 p-4 sm:p-6">
        {/* Tour info */}
        <div className="space-y-1">
          <p className="text-xs font-medium text-gray-600 uppercase tracking-wide">{t('detail.tour')}</p>
          <p className="text-sm font-semibold text-[#0A2540]">{booking.tour.title}</p>
        </div>

        {/* Date & time */}
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div className="space-y-1">
            <p className="text-xs font-medium text-gray-600 uppercase tracking-wide">{t('detail.date')}</p>
            <p className="text-sm text-[#0A2540]">{formatDate(booking.departure?.local_date ?? booking.tour_date)}</p>
          </div>
          {(booking.departure?.local_time || booking.tour_time) && (
            <div className="space-y-1">
              <p className="text-xs font-medium text-gray-600 uppercase tracking-wide">
                {booking.departure ? t('detail.departureTime') : t('detail.time')}
              </p>
              <p className="text-sm text-[#0A2540]">
                {[booking.departure?.local_time?.slice(0, 5) ?? booking.tour_time,
                  booking.departure?.timezone && `(${booking.departure.timezone})`].filter(Boolean).join(' ')}
              </p>
            </div>
          )}
          {booking.departure?.experience_end_date && (
            <div className="space-y-1">
              <p className="text-xs font-medium uppercase tracking-wide text-gray-600">{t('detail.endDate')}</p>
              <p className="text-sm">{booking.departure.experience_ends_at && booking.departure.timezone
                ? formatTime(booking.departure.experience_ends_at, booking.departure.timezone)
                : formatDate(booking.departure.experience_end_date)}</p>
            </div>
          )}
        </div>

        {/* Option */}
        {booking.option && (
          <div className="space-y-1">
            <p className="text-xs font-medium text-gray-600 uppercase tracking-wide">{t('detail.option')}</p>
            <p className="text-sm font-semibold text-[#0A2540]">{booking.option.title}</p>
            {booking.option.pickup_instructions && (
              <p className="text-xs text-gray-600">{booking.option.pickup_instructions}</p>
            )}
          </div>
        )}

        {booking.traveler && <div className="space-y-1">
          <p className="text-xs font-medium text-gray-600 uppercase tracking-wide">{t('detail.traveler')}</p>
          <p className="text-sm font-medium text-[#0A2540]">{booking.traveler.name}</p>
          <p className="text-sm text-gray-600">{booking.traveler.email}</p>
          {booking.traveler.phone && (
            <p className="text-sm text-gray-600">{booking.traveler.phone}</p>
          )}
        </div>}

        {/* Participants */}
        <div className="space-y-1">
          <p className="text-xs font-medium text-gray-600 uppercase tracking-wide">
            {t('detail.participants')} ({booking.total_participants})
          </p>
          {booking.participants && booking.participants.length > 0 ? (
            <div className="space-y-1">
              {booking.participants.map((p, idx) => (
                <div key={idx} className="flex items-center justify-between text-sm">
                  <span className="text-gray-700">{p.tier_name}</span>
                  <span className="text-gray-600">
                    {p.count} x {price?.format(p.price_per_person) ?? t('detail.unavailable')}
                  </span>
                </div>
              ))}
            </div>
          ) : (
            <p className="text-sm text-gray-600">{booking.total_participants}</p>
          )}
        </div>

        {/* Total amount */}
        <div className="flex items-center justify-between pt-3 border-t border-gray-100">
          <span className="text-sm font-medium text-gray-600">{t('detail.total')}</span>
          <span className="text-lg font-bold text-[#0A2540]">
            {price?.format(booking.total_amount_minor !== undefined ? booking.total_amount_minor / 100 : booking.total_amount)
              ?? t('detail.unavailable')}
          </span>
        </div>

        <dl className="grid gap-3 border-t border-gray-100 pt-3 text-sm sm:grid-cols-2">
          <div><dt className="text-gray-600">{t('detail.paymentStatus')}</dt><dd>{paymentLabel}</dd></div>
          <div>
            <dt className="text-gray-600">{t('detail.confirmation')}</dt>
            <dd>{booking.confirmation ? t(`delivery.${booking.confirmation.status}`) : t('detail.unavailable')}</dd>
            {booking.confirmation?.sent_at && <dd>{formatTime(booking.confirmation.sent_at)}</dd>}
          </div>
        </dl>

        {/* Special requests */}
        {booking.special_requests && (
          <div className="space-y-1 pt-3 border-t border-gray-100">
            <p className="text-xs font-medium text-gray-600 uppercase tracking-wide">{t('detail.specialRequests')}</p>
            <p className="text-sm text-gray-700 bg-gray-50 rounded-lg p-3">{booking.special_requests}</p>
          </div>
        )}

        {/* Cancellation reason */}
        {(booking.cancellation_reason || booking.cancelled_at) && (
          <div className="space-y-1 pt-3 border-t border-gray-100">
            <p className="text-xs font-medium text-gray-600 uppercase tracking-wide">{t('detail.cancellationReason')}</p>
            {booking.cancellation_reason && <p className="rounded-lg bg-red-50 p-3 text-sm text-red-800">{booking.cancellation_reason}</p>}
            {booking.cancelled_at && <p className="text-sm text-gray-700">{formatTime(booking.cancelled_at)}</p>}
          </div>
        )}
        {booking.audit && (
          <section className="space-y-2 border-t border-gray-100 pt-3">
            <h2 className="font-semibold text-[#0A2540]">{t('detail.audit')}</h2>
            {booking.audit.events.length === 0 ? <p className="text-sm text-gray-700">{t('detail.auditEmpty')}</p> : (
              <ol className="divide-y divide-gray-100 text-sm">
                {booking.audit.events.map((event, index) => {
                  const label = t.has(`auditActions.${event.action}`) ? t(`auditActions.${event.action}`) : t('detail.auditOther');
                  const status = event.after_state && t.has(`status.${event.after_state}`) ? t(`status.${event.after_state}`) : null;
                  return (
                    <li key={index} className="flex flex-wrap justify-between gap-2 py-2">
                      <span>{[label, status].filter(Boolean).join(' · ')}</span>
                      {event.occurred_at && <time dateTime={event.occurred_at} className="text-gray-700">{formatTime(event.occurred_at)}</time>}
                    </li>
                  );
                })}
              </ol>
            )}
            {booking.audit.has_more && <p className="text-sm text-gray-700">{t('detail.auditMore')}</p>}
          </section>
        )}
      </div>

      {/* Action buttons */}
      {(canMarkCompleted || canRequestCancellation) && (
        <div className="flex flex-wrap items-center gap-3 border-t border-gray-100 px-4 py-4 sm:px-6">
          {canMarkCompleted && (
            <Button
              onClick={handleMarkCompleted}
              disabled={markCompletedMutation.isPending}
              className="bg-emerald-600 hover:bg-emerald-700 text-white font-semibold"
            >
              {markCompletedMutation.isPending ? t('detail.marking') : t('detail.markCompleted')}
            </Button>
          )}
          {canRequestCancellation && (
            <Button
              variant="outline"
              onClick={() => {
                requestCancellationMutation.reset();
                setCancellationOpen(!cancellationOpen);
              }}
              aria-expanded={cancellationOpen}
              aria-controls="booking-cancellation-form"
              disabled={requestCancellationMutation.isPending}
              className="border-red-200 text-red-600 hover:bg-red-50"
            >
              {t('detail.requestCancellation')}
            </Button>
          )}
        </div>
      )}
      {markCompletedMutation.isError && (
        <p role="alert" className="px-4 pb-3 text-sm text-red-800 sm:px-6">{t('detail.actionFailed')}</p>
      )}
      <form
        id="booking-cancellation-form"
        hidden={!cancellationOpen || !canRequestCancellation}
        className="space-y-3 px-4 pb-4 sm:px-6"
        onSubmit={(event) => {
          event.preventDefault();
          if (reason.trim()) requestCancellationMutation.mutate(reason.trim());
        }}
      >
        <label className="block space-y-1 text-sm">
          <span>{t('detail.cancellationReason')}</span>
          <textarea className="block w-full rounded-md border border-gray-300 p-2" required maxLength={2000}
            value={reason} onChange={(event) => setReason(event.target.value)} />
        </label>
        <Button type="submit" disabled={!reason.trim() || requestCancellationMutation.isPending}>
          {requestCancellationMutation.isPending ? t('detail.requesting') : t('detail.submitCancellation')}
        </Button>
        {requestCancellationMutation.isError && <p role="alert" className="text-sm text-red-800">{t('detail.actionFailed')}</p>}
      </form>
    </div>
  );
}