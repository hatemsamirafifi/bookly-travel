'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { useTranslations } from 'next-intl';
import { getPublicTourDepartures } from '@/lib/api/tours';
import type { PublicTourDeparture, TourDetail } from '@/lib/api/types';
import { formatCurrency } from '@/lib/utils';

const pageSize = 8;

export default function DatesAndPrices({ tour, locale, today }: { tour: TourDetail; locale: string; today: string }) {
  const t = useTranslations('tour.datesPrices');
  const earliest = new Date(Date.parse(`${today}T00:00:00Z`) - 86_400_000).toISOString().slice(0, 10);
  const firstOffered = tour.availability.available_dates.find((date) => date >= earliest);
  const [month, setMonth] = useState((firstOffered ?? today).slice(0, 7));
  const [party, setParty] = useState(tour.group_size.min);
  const [visible, setVisible] = useState(pageSize);
  const [result, setResult] = useState<{ month: string; party: number; dates: PublicTourDeparture[]; failed: boolean } | null>(null);

  useEffect(() => {
    let active = true;
    const monthStart = `${month}-01`;
    const lastDay = new Date(`${monthStart}T00:00:00Z`);
    lastDay.setUTCMonth(lastDay.getUTCMonth() + 1);
    lastDay.setUTCDate(0);
    getPublicTourDepartures(tour.slug, {
      date_from: monthStart < earliest ? earliest : monthStart,
      date_to: lastDay.toISOString().slice(0, 10),
      participants: party,
    }).then(({ data }) => {
      if (active) setResult({ month, party, dates: data, failed: false });
    }).catch(() => {
      if (active) setResult({ month, party, dates: [], failed: true });
    });
    return () => { active = false; };
  }, [month, party, earliest, tour.slug]);

  const current = result?.month === month && result.party === party ? result : null;
  const dateFormat = new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeZone: 'UTC' });

  return (
    <section aria-labelledby="dates-and-prices" className="space-y-4 rounded-xl border border-gray-200 bg-white p-4 sm:p-6">
      <h2 id="dates-and-prices" className="text-xl font-semibold">{t('title')}</h2>
      <div className="flex flex-wrap gap-3">
        <label className="text-sm">{t('month')}
          <input type="month" min={earliest.slice(0, 7)} className="ml-2 rounded-md border border-gray-300 p-2" value={month} onChange={(event) => {
            if (event.target.value) {
              setMonth(event.target.value);
              setVisible(pageSize);
            }
          }} />
        </label>
        <label className="text-sm">{t('travelers')}
          <select className="ml-2 rounded-md border border-gray-300 p-2" value={party} onChange={(event) => {
            setParty(Number(event.target.value));
            setVisible(pageSize);
          }}>
            {Array.from({ length: Math.max(1, tour.group_size.max - tour.group_size.min + 1) }, (_, index) => index + tour.group_size.min)
              .map((value) => <option key={value} value={value}>{value}</option>)}
          </select>
        </label>
      </div>
      {current === null && <p role="status" className="text-sm text-gray-600">{t('loading')}</p>}
      {current?.failed && <p role="alert" className="text-sm text-red-800">{t('error')}</p>}
      {current && !current.failed && current.dates.length === 0 && <p className="text-sm text-gray-600">{t('empty')}</p>}
      <ul className="divide-y divide-gray-200">
        {current?.dates.slice(0, visible).map((date) => {
          const option = tour.options?.find((candidate) => candidate.id === date.tour_option_id);
          const query = new URLSearchParams({
            tour: tour.slug, date: date.local_date, departure: String(date.id), participants: String(party),
          });
          if (date.tour_option_id !== null) query.set('option', String(date.tour_option_id));
          const start = dateFormat.format(new Date(`${date.local_date}T00:00:00Z`));
          const end = date.experience_end_date && date.experience_end_date !== date.local_date
            ? dateFormat.format(new Date(`${date.experience_end_date}T00:00:00Z`)) : '';
          return (
            <li key={date.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
              <div>
                <p className="font-medium">{start}{end ? ` – ${end}` : ''}</p>
                <p className="text-sm text-gray-600">
                  {[date.local_time.slice(0, 5), date.timezone, option?.title].filter(Boolean).join(' · ')}
                </p>
                <p className="text-sm">{t('total', { amount: formatCurrency(date.pricing.total_price_cents, date.pricing.currency, locale) })}</p>
              </div>
              {date.is_bookable ? (
                <Link href={`/${locale}/booking?${query}`} className="rounded-lg bg-blue-700 px-4 py-2 text-sm font-medium text-white">
                  {t('select')}
                </Link>
              ) : <span className="text-sm text-gray-600">{t('unavailable')}</span>}
            </li>
          );
        })}
      </ul>
      {current && current.dates.length > visible && (
        <button type="button" className="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium" onClick={() => setVisible(visible + pageSize)}>
          {t('more')}
        </button>
      )}
    </section>
  );
}
