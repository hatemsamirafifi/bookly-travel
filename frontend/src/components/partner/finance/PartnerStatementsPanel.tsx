'use client';

import { useEffect, useRef, useState, type ReactNode } from 'react';
import { useSearchParams } from 'next/navigation';
import { useLocale, useTranslations } from 'next-intl';
import {
  downloadPartnerSettlementStatement, getPartnerSettlementStatementDetail, getPartnerSettlementStatements,
  StatementDownloadError, type StatementDownloadFormat,
} from '@/lib/api/partner-finance';
import type { PartnerStatementHeader, PartnerStatementsParams } from '@/types/partner-finance';
import {
  FinanceBadge, FinanceFilters, FinanceNotice, FinancePagination, FinanceResult, FinanceTable,
  financeButton, financeCard, financeChoice, financeHeading, useFinanceDisplay, useFinanceQuery,
} from './FinancePanelParts';

const DOCUMENT_TYPES = ['monthly_statement', 'adjustment_statement', 'credit_adjustment'] as const;
const TOTALS = [
  'opening_balance_minor', 'gross_sales_minor', 'supplier_discounts_minor', 'commission_minor',
  'tax_withheld_minor', 'refund_principal_minor', 'refund_commission_reversal_minor', 'dispute_loss_minor',
  'dispute_fee_minor', 'held_dispute_minor', 'manual_adjustments_minor', 'transferred_to_connect_minor',
  'settled_bank_payout_minor', 'closing_balance_minor',
] as const satisfies readonly (keyof NonNullable<PartnerStatementHeader['totals']>)[];

function statementHref(number: string | null, current: string) {
  const params = new URLSearchParams(current);
  params.set('tab', 'statements');
  if (number === null) params.delete('statement');
  else params.set('statement', number);
  return `?${params}`;
}

function StatementLink({ number, children }: { number: string; children: ReactNode }) {
  const params = useSearchParams();
  const href = statementHref(number, params?.toString() ?? '');
  return (
    <a href={href} className="break-all font-semibold text-primary underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-primary"
      onClick={(event) => {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        window.history.pushState(null, '', href);
      }}
    >{children}</a>
  );
}

function StatementDownloads({ number }: { number: string }) {
  const t = useTranslations('partner.finance.phaseF');
  const locale = useLocale();
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function download(format: StatementDownloadFormat) {
    setPending(true);
    setError(null);
    try {
      const file = await downloadPartnerSettlementStatement(number, format, locale);
      const objectUrl = URL.createObjectURL(file.blob);
      const link = document.createElement('a');
      link.href = objectUrl;
      link.download = file.filename;
      try {
        document.body.append(link);
        link.click();
      } finally {
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
      }
    } catch (error) {
      const code = error instanceof StatementDownloadError ? error.errorCode : undefined;
      if (code === 'UNSUPPORTED_EXPORT_FORMAT' || code === 'STATEMENT_NOT_FISCAL_INVOICE' || code === 'AUDIT_LOG_UNAVAILABLE') {
        setError(t(`downloadErrors.${code}`));
      } else if (error instanceof StatementDownloadError && (error.status === 401 || error.status === 403)) {
        setError(t('denied'));
      } else {
        setError(t('downloadErrors.generic'));
      }
    } finally {
      setPending(false);
    }
  }

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap gap-2">
        <button type="button" className={`${financeButton} bg-accent`} disabled={pending} onClick={() => void download('pdf')}>{t('downloadPdf')}</button>
        <button type="button" className={financeButton} disabled={pending} onClick={() => void download('csv')}>{t('downloadCsv')}</button>
      </div>
      {pending && <p role="status" className="text-sm text-text-muted">{t('downloadPending')}</p>}
      {error && <p role="alert" className="text-sm text-error">{error}</p>}
    </div>
  );
}

function StatementDetail({ number, close }: { number: string; close: () => void }) {
  const t = useTranslations('partner.finance.phaseF');
  const locale = useLocale();
  const { label, money, timestamp, unavailable } = useFinanceDisplay();
  const [page, setPage] = useState(1);
  const title = useRef<HTMLHeadingElement>(null);
  useEffect(() => { title.current?.focus(); }, []);
  const query = useFinanceQuery(['statement', number, page, locale], (signal) =>
    getPartnerSettlementStatementDetail(number, { page, locale }, signal),
  );

  return (
    <section className={`${financeCard} space-y-4`}>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 ref={title} tabIndex={-1} className={`${financeHeading} break-all`}>{t('statementDetail', { number })}</h2>
        <button type="button" className={financeButton} onClick={close}>{t('backToStatements')}</button>
      </div>
      <FinanceResult query={query}>{({ data, meta }) => (
        <>
          <div className="flex flex-wrap gap-2">
            <FinanceBadge>{label(data.status)}</FinanceBadge>
            <FinanceBadge>{t('version', { version: data.version })}</FinanceBadge>
            <FinanceBadge>{data.currency}</FinanceBadge>
            {data.has_open_discrepancies && <FinanceBadge tone="warning">{t('openDiscrepancies')}</FinanceBadge>}
          </div>
          <dl className="grid gap-3 text-sm sm:grid-cols-2">
            <div><dt className="text-text-muted">{t('documentType')}</dt><dd>{label(data.document_type)}</dd></div>
            <div><dt className="text-text-muted">{t('statementPeriod')}</dt><dd>{t('periodWindow', {
              start: timestamp(data.period_start_utc), end: timestamp(data.period_end_exclusive_utc),
            })}</dd></div>
            <div><dt className="text-text-muted">{t('issuedAt')}</dt><dd>{timestamp(data.issued_at)}</dd></div>
            <div><dt className="text-text-muted">{t('supersededAt')}</dt><dd>{timestamp(data.superseded_at)}</dd></div>
            <div className="min-w-0 sm:col-span-2"><dt className="text-text-muted">{t('hash')}</dt><dd className="font-mono break-all">{data.content_sha256 ?? unavailable}</dd></div>
            <div><dt className="text-text-muted">{t('supersedes')}</dt><dd>{data.supersedes_statement_number
              ? <StatementLink number={data.supersedes_statement_number}>{data.supersedes_statement_number}</StatementLink> : unavailable}</dd></div>
            <div><dt className="text-text-muted">{t('supersededBy')}</dt><dd>{data.superseded_by_statement_number
              ? <StatementLink number={data.superseded_by_statement_number}>{data.superseded_by_statement_number}</StatementLink> : unavailable}</dd></div>
          </dl>
          <h3 className={financeHeading}>{t('totals')}</h3>
          <dl className="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
            {TOTALS.map((key) => (
              <div key={key} className="min-w-0 rounded-lg bg-surface-alt p-3 text-sm">
                <dt className="text-text-muted">{label(key)}</dt>
                <dd className="font-mono font-semibold break-all">{money(data.totals?.[key] ?? null, data)}</dd>
              </div>
            ))}
          </dl>
          <StatementDownloads number={data.statement_number} />
          <h3 className={financeHeading}>{t('lines')}</h3>
          <FinanceTable title={t('lines')} rows={data.lines} rowKey={(row) => row.line_number} columns={[
            { heading: t('line'), cell: (row) => row.line_number },
            { heading: t('reference'), cell: (row) => row.booking_reference ?? unavailable },
            { heading: t('entryType'), cell: (row) => label(row.line_type) },
            { heading: t('direction'), cell: (row) => label(row.direction) },
            { heading: t('currency'), cell: (row) => row.currency },
            { heading: t('amount'), cell: (row) => <span className="whitespace-nowrap tabular-nums">{money(row.amount_minor, row)}</span> },
            { heading: t('provenance'), cell: (row) => label(row.provenance) },
            { heading: t('recordedAt'), cell: (row) => timestamp(row.effective_at) },
          ]} />
          <FinancePagination meta={meta} onPage={setPage} />
        </>
      )}</FinanceResult>
    </section>
  );
}

export function PartnerStatementsPanel() {
  const t = useTranslations('partner.finance.phaseF');
  const locale = useLocale();
  const { label, money } = useFinanceDisplay();
  const searchParams = useSearchParams();
  const number = searchParams?.get('statement');
  const title = useRef<HTMLHeadingElement>(null);
  const [params, setParams] = useState<PartnerStatementsParams>({ page: 1 });
  const query = useFinanceQuery(['statements', params, locale], (signal) => getPartnerSettlementStatements({ ...params, locale }, signal));
  const monthFormatter = new Intl.DateTimeFormat(locale, { month: 'long', timeZone: 'UTC' });
  const periodFormatter = new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone: 'UTC' });

  return (
    <section className="min-w-0 space-y-4">
      <h1 ref={title} tabIndex={-1} className="text-page-title font-bold">{t('tabs.statements')}</h1>
      <FinanceNotice>{t('nonFiscalNotice')}</FinanceNotice>
      {number ? <StatementDetail key={number} number={number} close={() => {
        window.history.pushState(null, '', statementHref(null, searchParams?.toString() ?? ''));
        title.current?.focus();
      }} /> : null}
      <div hidden={Boolean(number)} className="min-w-0 space-y-4">
        <FinanceFilters fields={[
          { name: 'currency', label: t('currency'), maxLength: 3, pattern: '[A-Za-z]{3}' },
          { name: 'year', label: t('year'), type: 'number', min: 2020, max: 2100 },
          { name: 'month', label: t('month'), options: Array.from({ length: 12 }, (_, month) => ({
            value: String(month + 1), label: monthFormatter.format(Date.UTC(2000, month, 1)),
          })) },
          { name: 'document_type', label: t('documentType'), options: DOCUMENT_TYPES.map((value) => ({ value, label: label(value) })) },
        ]} onApply={(values) => setParams({
          page: 1, currency: values.currency?.toUpperCase(),
          year: values.year ? Number(values.year) : undefined, month: values.month ? Number(values.month) : undefined,
          document_type: financeChoice(DOCUMENT_TYPES, values.document_type),
        })} />
        <FinanceResult query={query}>{({ data, meta }) => (
          <>
            <FinanceTable title={t('tabs.statements')} rows={data} rowKey={(row) => row.statement_number} columns={[
              { heading: t('statementNumber'), cell: (row) => <StatementLink number={row.statement_number}>{row.statement_number}</StatementLink> },
              { heading: t('statementPeriod'), cell: (row) => periodFormatter.format(Date.UTC(row.period_year, row.period_month - 1, 1)) },
              { heading: t('currency'), cell: (row) => row.currency },
              { heading: t('documentType'), cell: (row) => label(row.document_type) },
              { heading: t('status'), cell: (row) => <FinanceBadge>{label(row.status)}</FinanceBadge> },
              { heading: t('revision'), cell: (row) => row.version },
              { heading: label('closing_balance_minor'), cell: (row) => <span className="whitespace-nowrap tabular-nums">{money(row.totals?.closing_balance_minor ?? null, row)}</span> },
            ]} />
            <FinancePagination meta={meta} onPage={(page) => setParams({ ...params, page })} />
          </>
        )}</FinanceResult>
      </div>
    </section>
  );
}
