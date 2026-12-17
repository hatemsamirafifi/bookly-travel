'use client';

import { use, useCallback, useEffect, useState, type FormEvent } from 'react';
import Link from 'next/link';
import { useLocale, useTranslations } from 'next-intl';
import { SchedulePreview } from '@/components/partner/tours/SchedulePreview';
import {
  cancelPartnerDeparture,
  createPartnerAvailabilityException,
  createPartnerAvailabilityRule,
  createPartnerDeparture,
  deletePartnerAvailabilityException,
  deletePartnerAvailabilityRule,
  generatePartnerDepartures,
  getPartnerAvailability,
  getPartnerDepartures,
  previewPartnerSchedule,
  setPartnerAvailability,
  updatePartnerDeparture,
  type PartnerSchedulePreview,
  type PartnerSchedulePreviewInput,
} from '@/lib/api/partner';
import type { PartnerAvailabilityData, PartnerDeparturesResponse } from '@/lib/api/types';

type Mode = 'specific' | 'date_range' | 'entire_month' | 'ongoing';
type Withdrawal = { kind: 'date' | 'rule'; id: number };

const modes: Mode[] = ['specific', 'date_range', 'entire_month', 'ongoing'];
const weekdayOrder = [1, 2, 3, 4, 5, 6, 0];
const control = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm';
const primary = 'rounded-lg bg-blue-700 px-4 py-2 text-sm font-medium text-white disabled:opacity-60';
const secondary = 'rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium disabled:opacity-60';

function isoDate() {
  return new Date().toISOString().slice(0, 10);
}

export default function AvailabilityPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const locale = useLocale();
  const t = useTranslations('partner.tours.schedule');
  const [schedule, setSchedule] = useState<PartnerAvailabilityData | null>(null);
  const [departures, setDepartures] = useState<PartnerDeparturesResponse | null>(null);
  const [mode, setMode] = useState<Mode>('specific');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [preview, setPreview] = useState<PartnerSchedulePreview | null>(null);
  const [withdrawal, setWithdrawal] = useState<Withdrawal | null>(null);
  const [cutoffEdit, setCutoffEdit] = useState<number | null>(null);
  const [month, setMonth] = useState(() => isoDate().slice(0, 7));
  const weekdays = new Intl.DateTimeFormat(locale, { weekday: 'short', timeZone: 'UTC' });

  const load = useCallback(async () => {
    const start = `${month}-01`;
    const next = new Date(`${start}T00:00:00Z`);
    next.setUTCMonth(next.getUTCMonth() + 1);
    next.setUTCDate(0);
    const [rules, dates] = await Promise.all([
      getPartnerAvailability(id),
      getPartnerDepartures(id, { date_from: start, date_to: next.toISOString().slice(0, 10) }),
    ]);
    return { rules: rules.data, dates };
  }, [id, month]);

  useEffect(() => {
    let active = true;
    load().then(({ rules, dates }) => {
      if (active) {
        setSchedule(rules);
        setDepartures(dates);
      }
    }).catch(() => { if (active) setError(t('loadError')); });
    return () => { active = false; };
  }, [load, t]);

  async function mutate(action: () => Promise<unknown>) {
    setBusy(true);
    setError('');
    setNotice('');
    try {
      await action();
      const { rules, dates } = await load();
      setSchedule(rules);
      setDepartures(dates);
      setNotice(t('saved'));
    } catch (reason) {
      setError(reason instanceof Error && reason.message ? reason.message : t('saveError'));
    } finally {
      setBusy(false);
    }
  }

  async function submitSchedule(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const submitter = (event.nativeEvent as SubmitEvent).submitter;
    const value = (field: string) => String(form.get(field) ?? '');
    const timezone = value('timezone');
    const localTime = value('time');
    const startDate = value('start');
    const optionId = value('option');
    const calendarDays = value('calendarDays');

    const duration = calendarDays ? { calendar_days: Number(calendarDays) } : {};
    const departure = {
      tour_option_id: optionId ? Number(optionId) : null,
      local_date: startDate,
      local_time: localTime,
      timezone,
      booking_cutoff_hours: Number(value('cutoff')),
      ...duration,
    };
    const payload: PartnerSchedulePreviewInput = mode === 'specific'
      ? { schedule_mode: mode, ...departure }
      : {
        schedule_mode: mode,
        days_of_week: form.getAll('weekday').map(Number),
        start_time: localTime,
        timezone,
        ...duration,
        ...(mode === 'entire_month' ? { month: value('month') } : { start_date: startDate }),
        ...(mode === 'date_range' ? { end_date: value('end') } : {}),
      };

    setPreview(null);
    if (submitter instanceof HTMLButtonElement && submitter.value === 'preview') {
      setBusy(true);
      setError('');
      setNotice('');
      try {
        setPreview(await previewPartnerSchedule(id, payload));
      } catch {
        setError(t('previewError'));
      } finally {
        setBusy(false);
      }
      return;
    }
    await mutate(() => payload.schedule_mode === 'specific'
      ? createPartnerDeparture(id, departure)
      : createPartnerAvailabilityRule(id, payload));
  }

  function generateDates() {
    const start = `${month}-01`;
    const end = new Date(`${start}T00:00:00Z`);
    end.setUTCMonth(end.getUTCMonth() + 1);
    end.setUTCDate(0);
    void mutate(() => generatePartnerDepartures(id, {
      start_date: start,
      end_date: end.toISOString().slice(0, 10),
      timezone: departures?.data[0]?.timezone ?? 'UTC',
    }));
  }

  async function confirmWithdrawal(selection: Withdrawal) {
    await mutate(() => selection.kind === 'date'
      ? cancelPartnerDeparture(id, selection.id, { confirm_booked_cancellation: true })
      : deletePartnerAvailabilityRule(id, selection.id, true));
    setWithdrawal(null);
  }

  const options = departures?.meta.options ?? [];
  const timezone = schedule?.rules.find((rule) => rule.timezone)?.timezone
    ?? departures?.data[0]?.timezone ?? 'UTC';

  return (
    <div className="mx-auto max-w-5xl space-y-6 px-4 py-6 sm:px-6">
      <header className="space-y-2">
        <Link className="text-sm font-medium text-blue-700 underline" href={`/${locale}/partner/tours`}>{t('back')}</Link>
        <h1 className="text-2xl font-semibold text-gray-900">{t('title')}</h1>
      </header>

      {error && <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-800">{error}</p>}
      {notice && <p role="status" className="rounded-lg bg-green-50 p-3 text-sm text-green-800">{notice}</p>}

      <section aria-labelledby="commercial-availability" className="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-gray-200 bg-white p-5">
        <div className="max-w-xl space-y-1">
          <h2 id="commercial-availability" className="font-semibold">{t('commercial')}</h2>
          <p className="text-sm text-gray-600">{t('resourceNote')}</p>
        </div>
        <button
          type="button"
          role="switch"
          aria-checked={schedule?.availability_enabled ?? false}
          aria-labelledby="commercial-availability"
          className={schedule?.availability_enabled ? primary : secondary}
          disabled={busy || !schedule}
          onClick={() => void mutate(() => setPartnerAvailability(id, !schedule?.availability_enabled))}
        >
          {schedule?.availability_enabled ? t('available') : t('unavailable')}
        </button>
      </section>

      {schedule && departures ? (
        <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.25fr)]">
          <form onSubmit={submitSchedule} onChange={() => setPreview(null)} className="space-y-4 rounded-xl border border-gray-200 bg-white p-5">
            <h2 className="font-semibold">{t('addDates')}</h2>
            <fieldset disabled={busy} className="space-y-4">
              <label className="block text-sm">{t('mode')}
                <select className={control} value={mode} onChange={(event) => setMode(event.target.value as Mode)}>
                  {modes.map((value) => <option key={value} value={value}>{t(value)}</option>)}
                </select>
              </label>
              {mode === 'specific' && options.length > 0 && (
                <label className="block text-sm">{t('option')}
                  <select name="option" className={control} required>
                    {options.map((option) => <option key={option.id} value={option.id}>{option.title}</option>)}
                  </select>
                </label>
              )}
              <div className="grid grid-cols-2 gap-3">
                {mode === 'entire_month' ? (
                  <label className="text-sm">{t('month')}<input name="month" type="month" className={control} defaultValue={month} required /></label>
                ) : (
                  <label className="text-sm">{mode === 'specific' ? t('date') : t('startDate')}
                    <input name="start" type="date" className={control} min={isoDate()} required />
                  </label>
                )}
                {mode === 'date_range' && (
                  <label className="text-sm">{t('endDate')}<input name="end" type="date" className={control} required /></label>
                )}
                <label className="text-sm">{t('time')}<input name="time" type="time" className={control} defaultValue="09:00" required /></label>
                <label className="text-sm">{t('timezone')}<input name="timezone" className={control} defaultValue={timezone} required /></label>
                <label className="text-sm">{t('calendarDays')}<input name="calendarDays" className={control} type="number" min="1" max="365" /></label>
                {mode === 'specific' && <label className="text-sm">{t('cutoff')}<input name="cutoff" className={control} type="number" min="0" max="8760" defaultValue="2" required /></label>}
              </div>
              {mode !== 'specific' && (
                <fieldset className="space-y-2">
                  <legend className="text-sm">{t('weekdays')}</legend>
                  <div className="flex flex-wrap gap-2">
                    {weekdayOrder.map((weekday) => (
                      <label key={weekday} className="flex items-center gap-1 rounded-lg border border-gray-200 px-2 py-1 text-sm">
                        <input name="weekday" type="checkbox" value={weekday} />
                        {weekdays.format(new Date(Date.UTC(2026, 0, 4 + weekday)))}
                      </label>
                    ))}
                  </div>
                </fieldset>
              )}
              <div className="flex flex-wrap gap-2">
                <button type="submit" className={primary} disabled={busy}>{t('save')}</button>
                <button type="submit" value="preview" className={secondary} disabled={busy}>{t('preview')}</button>
              </div>
            </fieldset>
            {preview && <SchedulePreview preview={preview} options={options} />}
          </form>

          <section className="space-y-3 rounded-xl border border-gray-200 bg-white p-5">
            <div className="flex flex-wrap items-end justify-between gap-3">
              <h2 className="font-semibold">{t('offeredDates')}</h2>
              <div className="flex flex-wrap items-end gap-2">
                <label className="text-sm">{t('month')}<input type="month" className={control} value={month} onChange={(event) => { if (event.target.value) setMonth(event.target.value); }} /></label>
                <button type="button" className={secondary} disabled={busy} onClick={generateDates}>{t('generate')}</button>
              </div>
            </div>
            {departures.data.length === 0 && <p className="text-sm text-gray-600">{t('empty')}</p>}
            <ul className="divide-y divide-gray-200">
              {departures.data.map((item) => (
                <li key={item.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                  <div>
                    <p className="font-medium">{item.local_date} · {item.local_time.slice(0, 5)} ({item.timezone})</p>
                    <p className="text-gray-600">{[item.option_title, t(item.status)].filter(Boolean).join(' · ')}</p>
                  </div>
                  {item.status === 'active' && cutoffEdit !== item.id && (
                    <div className="flex flex-wrap gap-2">
                      <button type="button" className={secondary} disabled={busy} onClick={() => setCutoffEdit(item.id)}>{t('cutoff')}</button>
                      <button type="button" className={secondary} disabled={busy} onClick={() => setWithdrawal({ kind: 'date', id: item.id })}>{t('withdraw')}</button>
                    </div>
                  )}
                  {cutoffEdit === item.id && (
                    <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
                      event.preventDefault();
                      const hours = Number(new FormData(event.currentTarget).get('hours'));
                      void mutate(() => updatePartnerDeparture(id, item.id, { booking_cutoff_hours: hours }));
                      setCutoffEdit(null);
                    }}>
                      <label>{t('cutoff')}<input name="hours" type="number" className={control} min="0" max="8760" defaultValue={item.booking_cutoff_hours} required /></label>
                      <button className={secondary} disabled={busy}>{t('save')}</button>
                    </form>
                  )}
                </li>
              ))}
            </ul>
          </section>

          <section className="space-y-3 rounded-xl border border-gray-200 bg-white p-5">
            <h2 className="font-semibold">{t('rules')}</h2>
            <ul className="divide-y divide-gray-200">
              {schedule.rules.map((rule) => (
                <li key={rule.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                  <span>{rule.start_date?.slice(0, 10) ?? '–'} – {rule.end_date?.slice(0, 10) ?? t('ongoing')} · {rule.start_time}</span>
                  <button type="button" className={secondary} disabled={busy} onClick={() => setWithdrawal({ kind: 'rule', id: rule.id })}>{t('withdraw')}</button>
                </li>
              ))}
            </ul>
          </section>

          <section className="space-y-3 rounded-xl border border-gray-200 bg-white p-5">
            <h2 className="font-semibold">{t('exceptions')}</h2>
            <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
              event.preventDefault();
              const data = new FormData(event.currentTarget);
              void mutate(() => createPartnerAvailabilityException(id, {
                exception_type: 'block', date: String(data.get('date')), start_time: null, price_multiplier: 1, note: null,
              }));
            }}>
              <label className="text-sm">{t('date')}<input name="date" type="date" className={control} required /></label>
              <button className={secondary} disabled={busy}>{t('block')}</button>
            </form>
            <ul className="divide-y divide-gray-200">
              {schedule.exceptions.map((exception) => (
                <li key={exception.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                  <span>{exception.date.slice(0, 10)} · {exception.exception_type === 'price_multiplier' ? t('priceAdjustment') : t('blocked')}</span>
                  <button type="button" className={secondary} disabled={busy} onClick={() => void mutate(() => deletePartnerAvailabilityException(id, exception.id))}>{t('remove')}</button>
                </li>
              ))}
            </ul>
          </section>
        </div>
      ) : !error && <p role="status">{t('loading')}</p>}

      {withdrawal && (
        <section role="alert" className="rounded-xl border border-amber-400 bg-amber-50 p-4 text-sm">
          <p>{t('withdrawNotice')}</p>
          <div className="mt-3 flex gap-2">
            <button type="button" className={primary} disabled={busy} onClick={() => void confirmWithdrawal(withdrawal)}>{t('withdraw')}</button>
            <button type="button" className={secondary} disabled={busy} onClick={() => setWithdrawal(null)}>{t('keep')}</button>
          </div>
        </section>
      )}
    </div>
  );
}
