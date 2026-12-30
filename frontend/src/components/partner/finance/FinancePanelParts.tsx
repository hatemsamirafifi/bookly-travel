import { useState, type FormEvent, type ReactNode } from 'react';
import { useQuery, type UseQueryResult } from '@tanstack/react-query';
import { useLocale, useTranslations } from 'next-intl';
import { ApiError } from '@/lib/api/client';
import { useAuth } from '@/lib/hooks/useAuth';
import { formatMinorAmount, formatUtcTimestamp, validateUtcRange } from '@/lib/partner-finance/money';
import type { FinancePageMeta } from '@/types/partner-finance';

export const financeCard = 'min-w-0 rounded-xl border border-border bg-surface p-4 sm:p-5';
export const financeButton = 'inline-flex min-h-11 items-center justify-center rounded-lg border border-border px-3 py-2 text-sm font-semibold text-primary outline-offset-2 hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-primary disabled:opacity-60';
export const financeHeading = 'text-lg font-semibold text-primary';

export function useFinanceQuery<T>(key: readonly unknown[], read: (signal: AbortSignal) => Promise<T>) {
  const { user, sessionVersion } = useAuth();
  return useQuery({
    queryKey: ['phase-f-partner-finance', user?.id, sessionVersion, ...key],
    queryFn: ({ signal }) => read(signal),
    gcTime: 0,
    retry: false,
  });
}

export function useFinanceDisplay() {
  const locale = useLocale();
  const t = useTranslations('partner.finance.phaseF');
  const unavailable = t('unavailable');
  const dateFormatter = new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeZone: 'UTC' });

  return {
    label(value: string | null) {
      return value && t.has(`labels.${value}`) ? t(`labels.${value}`) : unavailable;
    },
    date(value: string | null) {
      const date = value ? new Date(value) : null;
      return date && !isNaN(date.getTime()) ? dateFormatter.format(date) : unavailable;
    },
    timestamp(value: string | null) {
      return formatUtcTimestamp(value, locale) ?? unavailable;
    },
    money(amount: string | null, row: { currency: string; minor_unit_exponent: number | null }) {
      return formatMinorAmount(amount, row.currency, row.minor_unit_exponent, locale) ?? unavailable;
    },
    unavailable,
  };
}

export function FinanceResult<T>({ query, children }: {
  query: UseQueryResult<T>;
  children: (data: T) => ReactNode;
}) {
  const t = useTranslations('partner.finance.phaseF');
  if (query.isPending) return <p role="status" className={financeCard}>{t('loading')}</p>;
  if (query.isError) {
    const status = query.error instanceof ApiError ? query.error.status : null;
    const message = status === 401 || status === 403 ? 'denied' : status === 404 ? 'notFound' : 'loadError';
    return (
      <div role="alert" className={`${financeCard} space-y-3 text-error`}>
        <p>{t(message)}</p>
        {message === 'loadError' && (
          <button type="button" className={financeButton} onClick={() => void query.refetch()}>{t('retry')}</button>
        )}
      </div>
    );
  }
  return children(query.data);
}

export function FinanceNotice({ children }: { children: ReactNode }) {
  return <p className="rounded-lg border border-border border-s-4 border-s-accent bg-surface px-4 py-3 text-sm font-medium text-primary">{children}</p>;
}

export function FinanceBadge({ children, tone = 'neutral' }: {
  children: ReactNode;
  tone?: 'neutral' | 'warning' | 'trust' | 'error';
}) {
  const text = { neutral: 'text-primary', warning: 'text-warning', trust: 'text-trust', error: 'text-error' };
  return <span className={`inline-block rounded-full border border-border bg-surface px-2.5 py-0.5 text-xs font-semibold ${text[tone]}`}>{children}</span>;
}

export function FinanceTable<T>({ title, rows, rowKey, columns }: {
  title: string;
  rows: readonly T[];
  rowKey: (row: T) => string | number;
  columns: readonly { heading: string; cell: (row: T) => ReactNode }[];
}) {
  const t = useTranslations('partner.finance.phaseF');
  if (!rows.length) return <p role="status" className={`${financeCard} text-text-muted`}>{t('empty')}</p>;
  return (
    <div role="region" aria-label={title} tabIndex={0} className="min-w-0 max-w-full overflow-x-auto rounded-xl border border-border bg-surface focus-visible:outline-2 focus-visible:outline-primary">
      <table className="w-full border-collapse text-start text-sm text-primary">
        <caption className="sr-only">{title}</caption>
        <thead className="bg-surface-alt">
          <tr>{columns.map(({ heading }) => <th key={heading} scope="col" className="px-3 py-3 text-start font-semibold">{heading}</th>)}</tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr key={rowKey(row)} className="border-t border-border align-top">
              {columns.map(({ heading, cell }, index) => index === 0
                ? <th key={heading} scope="row" className="px-3 py-3 text-start font-semibold">{cell(row)}</th>
                : <td key={heading} className="px-3 py-3">{cell(row)}</td>)}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

export function FinancePagination({ meta, onPage }: { meta: FinancePageMeta; onPage: (page: number) => void }) {
  const t = useTranslations('partner.finance.phaseF');
  const pages = Math.max(1, Math.ceil(meta.total / meta.per_page));
  if (pages === 1 && meta.page === 1) return null;
  return (
    <nav aria-label={t('pagination')} className="flex flex-wrap items-center gap-3 text-sm text-text-muted">
      <button type="button" className={financeButton} disabled={meta.page <= 1} onClick={() => onPage(meta.page - 1)}>{t('previous')}</button>
      <p role="status">{t('pageOf', { page: meta.page, pages })}</p>
      <button type="button" className={financeButton} disabled={meta.page >= pages} onClick={() => onPage(meta.page + 1)}>{t('next')}</button>
    </nav>
  );
}

type FinanceFilter = {
  name: string;
  label: string;
  type?: 'date' | 'search' | 'number' | 'text';
  options?: { value: string; label: string }[];
  maxLength?: number;
  min?: number;
  max?: number;
  pattern?: string;
};

export function FinanceFilters({ fields, onApply }: {
  fields: FinanceFilter[];
  onApply: (values: Record<string, string>) => void;
}) {
  const t = useTranslations('partner.finance.phaseF');
  const rangeT = useTranslations('partner.finance.filters.errors');
  const [error, setError] = useState<string | null>(null);
  const control = 'mt-1 block min-h-11 w-full min-w-0 rounded-lg border border-border bg-surface px-3 py-2 text-sm font-normal text-primary focus-visible:outline-2 focus-visible:outline-primary';

  function apply(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const values: Record<string, string> = {};
    for (const [name, value] of new FormData(event.currentTarget)) {
      if (typeof value === 'string' && value.trim()) values[name] = value.trim();
    }
    const range = validateUtcRange(values.from ?? '', values.to_exclusive ?? '');
    if (range !== 'valid') {
      setError(rangeT(range));
      return;
    }
    setError(null);
    onApply(values);
  }

  return (
    <form onSubmit={apply} aria-label={t('filterHeading')} className={`${financeCard} space-y-3`}>
      <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,10rem),1fr))] gap-3">
        {fields.map(({ name, label, options, ...input }) => (
          <label key={name} className="min-w-0 text-sm font-medium text-primary">
            {label}
            {options ? (
              <select name={name} className={control}>
                <option value="">{t('all')}</option>
                {options.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
              </select>
            ) : <input name={name} className={control} {...input} />}
          </label>
        ))}
      </div>
      {error && <p role="alert" className="text-sm text-error">{error}</p>}
      <div className="flex flex-wrap gap-2">
        <button type="submit" className={`${financeButton} bg-accent`}>{t('apply')}</button>
        <button type="reset" className={financeButton} onClick={() => { setError(null); onApply({}); }}>{t('reset')}</button>
      </div>
    </form>
  );
}

export function FinanceReasonList({ reasons }: { reasons: string[] }) {
  const t = useTranslations('partner.finance.coverage.reasons');
  return reasons.length > 0 && (
    <ul className="list-disc space-y-1 ps-5 text-sm text-text-muted">
      {reasons.map((reason) => <li key={reason}>{t.has(reason) ? t(reason) : t('unknown')}</li>)}
    </ul>
  );
}

export function financeChoice<T extends string>(choices: readonly T[], value: string | undefined) {
  return choices.find((choice) => choice === value);
}
