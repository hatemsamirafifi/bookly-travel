'use client';

import Link from 'next/link';
import { useLocale, useTranslations } from 'next-intl';
import { useQuery } from '@tanstack/react-query';
import { CalendarDays, CircleAlert, MessageSquare, ShieldCheck, Star } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { PartnerAnalyticsSkeleton } from '@/components/partner/layout/PartnerSkeleton';
import { ApiError } from '@/lib/api/client';
import { getOnboardingStatus, getPartnerActionCenter } from '@/lib/api/partner';
import { useAuth } from '@/lib/hooks/useAuth';

const linkClass = 'text-sm font-semibold text-[#0A2540] underline underline-offset-4 hover:decoration-2';
const cardClass = 'space-y-4 rounded-xl border border-gray-200 bg-white p-5';

const ISSUE_DESTINATIONS: Partial<Record<string, 'edit' | 'availability'>> = {
  review_requested: 'edit',
  content_incomplete: 'edit',
  closed_sales: 'availability',
  missing_schedule: 'availability',
  ended_schedule: 'availability',
  no_eligible_dates: 'availability',
};

export default function PartnerDashboardPage() {
  const t = useTranslations('partner.dashboard');
  const bookingsText = useTranslations('partner.bookings');
  const messagesText = useTranslations('bookingMessages');
  const locale = useLocale();
  const { user, sessionVersion, token } = useAuth();
  const dashboard = useQuery({
    queryKey: ['partner-action-center', user?.id, locale, sessionVersion],
    queryFn: () => getPartnerActionCenter(locale, token),
    enabled: Boolean(token),
    gcTime: 0,
    retry: false,
  });
  const denied = dashboard.error instanceof ApiError && [401, 403].includes(dashboard.error.status);
  const { data: onboarding } = useQuery({
    queryKey: ['partner-action-center-onboarding', user?.id],
    queryFn: getOnboardingStatus,
    enabled: dashboard.error instanceof ApiError && dashboard.error.status === 403,
    retry: false,
    gcTime: 0,
  });
  const data = dashboard.data?.data;
  const format = new Intl.NumberFormat(locale);
  const calendar = new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeZone: 'UTC' });
  const partner = `/${locale}/partner`;

  return (
    <div className="space-y-5">
      <h1 className="text-2xl font-bold text-[#0A2540]">{t('actionCenter.title')}</h1>
      {dashboard.isLoading ? <PartnerAnalyticsSkeleton /> : dashboard.error || !data ? (
        <section className={cardClass} role={denied ? 'status' : 'alert'}>
          <h2 className="font-semibold text-[#0A2540]">{t(denied ? 'actionCenter.denied' : 'loadError')}</h2>
          {denied && onboarding?.data.onboarding_status === 'pending' && (
            <>
              <p className="text-sm text-gray-700">{t('status.pendingDescription')}</p>
              <Link className={linkClass} href={`${partner}/onboarding`}>{t('status.viewOnboarding')}</Link>
            </>
          )}
          {denied && onboarding?.data.onboarding_status === 'rejected' && (
            <>
              <p className="text-sm text-gray-700">{onboarding.data.rejection_reason || t('status.rejectionDescription')}</p>
              <Link className={linkClass} href={`${partner}/onboarding`}>{t('status.viewOnboarding')}</Link>
            </>
          )}
          {!denied && <Button type="button" variant="outline" onClick={() => dashboard.refetch()}>{t('retry')}</Button>}
        </section>
      ) : (
        <>
          <div className="grid gap-3 sm:grid-cols-3">
            {(['today', 'upcoming_confirmed', 'participants'] as const).map((metric) => (
              <dl key={metric} className="space-y-1 rounded-xl border border-gray-200 bg-white p-4">
                <dt className="text-sm text-gray-700">{t(`actionCenter.metrics.${metric}`)}</dt>
                <dd className="text-2xl font-bold tabular-nums text-[#0A2540]">{format.format(data.bookings[metric])}</dd>
              </dl>
            ))}
          </div>
          <section className={cardClass}>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="flex items-center gap-2 font-semibold text-[#0A2540]"><CalendarDays aria-hidden size={18} />{t('actionCenter.departures')}</h2>
              {data.navigation.bookings && <Link className={linkClass} href={`${partner}/bookings?period=upcoming`}>{t('actionCenter.openBookings')}</Link>}
            </div>
            {data.bookings.departures.length === 0 ? <p className="text-sm text-gray-600">{t('actionCenter.noDepartures')}</p> : (
              <ul className="divide-y divide-gray-100">
                {data.bookings.departures.map((booking) => (
                  <li key={booking.reference} className="grid gap-1 py-3 text-sm sm:grid-cols-[1fr_auto] sm:gap-5">
                    <div className="min-w-0 space-y-1">
                      <p className="font-medium">{booking.title || bookingsText('detail.unavailable')}</p>
                      <p className="text-gray-700">
                        {data.navigation.details
                          ? <Link className={linkClass} href={`${partner}/bookings/${encodeURIComponent(booking.reference)}`}>{booking.reference}</Link>
                          : booking.reference}
                        {' · '}{bookingsText(`status.${booking.status}`)}
                        {' · '}{t('actionCenter.party', { count: booking.participants })}
                      </p>
                      {booking.missing_pickup && <p className="text-amber-900">{t('actionCenter.pickupMissing')}</p>}
                    </div>
                    <p className="text-gray-700 sm:text-right">
                      {calendar.format(new Date(booking.date))}
                      {booking.time && <span className="block">{[booking.time, booking.timezone].filter(Boolean).join(' · ')}</span>}
                    </p>
                  </li>
                ))}
              </ul>
            )}
            <ul className="space-y-1 text-sm text-gray-700">
              {data.bookings.missing_pickup > 0 && <li>{t('actionCenter.pickupCount', { count: data.bookings.missing_pickup })}</li>}
              {data.bookings.timing_unknown > 0 && <li>{t('actionCenter.unknownTiming', { count: data.bookings.timing_unknown })}</li>}
              {data.bookings.cancellation_requests > 0 && (
                <li>
                  {data.navigation.bookings
                    ? <Link className={linkClass} href={`${partner}/bookings?status=cancellation_requested`}>{t('actionCenter.cancellations', { count: data.bookings.cancellation_requests })}</Link>
                    : t('actionCenter.cancellations', { count: data.bookings.cancellation_requests })}
                </li>
              )}
            </ul>
          </section>
          {data.messages != null && (
            <section className={cardClass}>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="flex items-center gap-2 font-semibold text-[#0A2540]">
                  <MessageSquare aria-hidden size={18} />{messagesText('inboxTitle')}
                </h2>
                <Link className={linkClass} href={`${partner}/booking-messages`}>{messagesText('openInbox')}</Link>
              </div>
              <p className="text-sm text-gray-700">{messagesText('unread', { count: data.messages.unread_count })}</p>
            </section>
          )}
          {data.reviews != null && (
            <section className={cardClass}>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="flex items-center gap-2 font-semibold text-[#0A2540]">
                  <Star aria-hidden size={18} />{t('actionCenter.reviews')}
                </h2>
                <Link className={linkClass} href={`${partner}/reviews`}>{t('actionCenter.openReviews')}</Link>
              </div>
              <p className="text-sm text-gray-700">
                {data.reviews.unanswered_visible_count > 0
                  ? t('actionCenter.unansweredReviews', { count: data.reviews.unanswered_visible_count })
                  : t('actionCenter.noUnansweredReviews')}
              </p>
            </section>
          )}
          <div className="grid items-start gap-4 lg:grid-cols-[3fr_2fr]">
            <section className={cardClass}>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="flex items-center gap-2 font-semibold text-[#0A2540]"><CircleAlert aria-hidden size={18} />{t('actionCenter.products')}</h2>
                {data.navigation.products && <Link className={linkClass} href={`${partner}/tours`}>{t('actionCenter.openTours')}</Link>}
              </div>
              {data.products.warnings.length === 0 ? <p className="text-sm text-gray-600">{t('actionCenter.noWarnings')}</p> : (
                <>
                  <ul className="space-y-1 text-sm text-gray-700">
                    {Object.entries(data.products.counts).filter(([, count]) => count > 0).map(([issue, count]) => (
                      <li key={issue}>{t(`actionCenter.issues.${issue}`, { days: data.products.horizon_days })} · {format.format(count)}</li>
                    ))}
                  </ul>
                  <ul className="divide-y divide-gray-100 border-t border-gray-100 text-sm">
                    {data.products.warnings.map(({ id, title, issues }) => {
                      const name = title || t('actionCenter.untitledTour', { id });
                      return (
                        <li key={id} className="space-y-1 py-2">
                          <p className="font-medium">{name}</p>
                          <ul className="space-y-1 text-gray-700">
                            {issues.map((issue) => {
                              const destination = ISSUE_DESTINATIONS[issue];
                              const label = t(`actionCenter.issues.${issue}`, { days: data.products.horizon_days });
                              return (
                                <li key={issue}>
                                  {data.navigation.products && destination
                                    ? <Link className={linkClass} href={`${partner}/tours/${id}/${destination}`}>{label}</Link>
                                    : label}
                                </li>
                              );
                            })}
                          </ul>
                        </li>
                      );
                    })}
                  </ul>
                </>
              )}
            </section>
            <section className={cardClass}>
              <h2 className="flex items-center gap-2 font-semibold text-[#0A2540]"><ShieldCheck aria-hidden size={18} />{t('actionCenter.account')}</h2>
              <dl className="space-y-3 text-sm">
                <div><dt className="text-gray-600">{t('status.accountStatus')}</dt><dd className="font-medium">{t('actionCenter.approved')}</dd></div>
                <div><dt className="text-gray-600">{t('actionCenter.connect')}</dt><dd className="font-medium">{t(`actionCenter.stripe.${data.account.stripe ?? 'unavailable'}`)}</dd></div>
              </dl>
              <p className="text-sm text-gray-600">{t('actionCenter.financeUnavailable')}</p>
            </section>
          </div>
        </>
      )}
    </div>
  );
}
