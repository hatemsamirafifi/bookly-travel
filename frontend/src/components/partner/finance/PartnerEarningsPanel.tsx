'use client';

import { useState } from 'react';
import { useTranslations } from 'next-intl';
import { getPartnerFinanceEarnings } from '@/lib/api/partner-finance';
import type { FinanceBalanceBucket, FinanceLedgerEntryType, FinanceProvenance, PartnerFinanceEarningsParams } from '@/types/partner-finance';
import {
  FinanceBadge, FinanceFilters, FinanceNotice, FinancePagination, FinanceReasonList, FinanceResult,
  FinanceTable, financeCard, financeChoice, financeHeading, useFinanceDisplay, useFinanceQuery,
} from './FinancePanelParts';

const BUCKETS = [
  'pending_earnings', 'available_earnings', 'held_dispute',
  'transferred_to_connect', 'settled_bank_payout', 'platform_obligation',
] as const satisfies readonly FinanceBalanceBucket[];
const PROVENANCE = [
  'verified_provider_effect', 'legacy_recorded', 'approved_manual_adjustment',
] as const satisfies readonly FinanceProvenance[];
const ENTRY_TYPES = [
  'booking_gross_earning', 'booking_supplier_discount', 'booking_commission', 'booking_tax_withholding',
  'refund_principal', 'refund_commission_reversal', 'transfer_to_connect', 'transfer_reversal',
  'bank_payout_settled', 'dispute_hold', 'dispute_release', 'dispute_loss', 'dispute_fee',
  'manual_adjustment', 'reversal',
] as const satisfies readonly FinanceLedgerEntryType[];

export function PartnerEarningsPanel() {
  const t = useTranslations('partner.finance.phaseF');
  const finance = useTranslations('partner.finance');
  const { label, money, timestamp, unavailable } = useFinanceDisplay();
  const [params, setParams] = useState<PartnerFinanceEarningsParams>({ page: 1 });
  const query = useFinanceQuery(['earnings', params], (signal) => getPartnerFinanceEarnings(params, signal));
  const choices = (values: readonly string[]) => values.map((value) => ({ value, label: label(value) }));

  return (
    <section className="min-w-0 space-y-4">
      <h1 className="text-page-title font-bold">{t('tabs.earnings')}</h1>
      <FinanceNotice>{t('transferNotice')}</FinanceNotice>
      <FinanceFilters fields={[
        { name: 'from', label: finance('filters.fromLabel'), type: 'date' },
        { name: 'to_exclusive', label: finance('filters.toExclusiveLabel'), type: 'date' },
        { name: 'currency', label: t('currency'), maxLength: 3, pattern: '[A-Za-z]{3}' },
        { name: 'bucket', label: t('bucket'), options: choices(BUCKETS) },
        { name: 'entry_type', label: t('entryType'), options: choices(ENTRY_TYPES) },
      ]} onApply={(values) => setParams({
        page: 1, from: values.from, to_exclusive: values.to_exclusive,
        currency: values.currency?.toUpperCase(),
        bucket: financeChoice(BUCKETS, values.bucket), entry_type: financeChoice(ENTRY_TYPES, values.entry_type),
      })} />

      <FinanceResult query={query}>{({ data, meta }) => (
        <>
          <div className="space-y-2">
            <h2 className={financeHeading}>{t('balances')}</h2>
            <FinanceBadge tone={data.coverage === 'incomplete' ? 'warning' : 'neutral'}>{finance(`coverage.${data.coverage}`)}</FinanceBadge>
            <FinanceReasonList reasons={data.coverage_reasons} />
            <p className="text-sm text-text-muted">{finance('buckets.noCrossCurrencyTotal')}</p>
            <p className="text-sm text-text-muted">{finance('filters.effectiveRange', { from: meta.from, toExclusive: meta.to_exclusive })}</p>
          </div>
          {data.currencies.length === 0 && <p className={financeCard}>{t('noBalances')}</p>}
          <div className="grid gap-4 xl:grid-cols-2">
            {data.currencies.map((bucket) => (
              <article key={bucket.currency} className={`${financeCard} space-y-4`}>
                <h3 className="border-b border-border pb-2 text-lg font-bold">{bucket.currency}</h3>
                <dl className="grid gap-2 sm:grid-cols-2">
                  {BUCKETS.map((key) => (
                    <div key={key} className="min-w-0 rounded-lg bg-surface-alt p-3">
                      <dt className="text-sm text-text-muted">{label(key)}</dt>
                      <dd className="font-mono font-semibold break-all">{money(bucket.balances?.[`${key}_minor`] ?? null, bucket)}</dd>
                      {key === 'platform_obligation' && <dd className="mt-1 text-xs text-text-muted">{t('platformNote')}</dd>}
                    </div>
                  ))}
                </dl>
                <h4 className="font-semibold">{t('provenance')}</h4>
                <dl className="space-y-1">
                  {PROVENANCE.map((key) => (
                    <div key={key} className="flex flex-wrap justify-between gap-x-4 text-sm">
                      <dt className="text-text-muted">{label(key)}</dt>
                      <dd className="font-mono break-all">{money(bucket.provenance_breakdown?.[`${key}_minor`] ?? null, bucket)}</dd>
                    </div>
                  ))}
                </dl>
              </article>
            ))}
          </div>
          <h2 className={financeHeading}>{t('ledger')}</h2>
          <FinanceTable title={t('ledger')} rows={data.entries} rowKey={(row) => row.id} columns={[
            { heading: t('entry'), cell: (row) => row.id },
            { heading: t('recordedAt'), cell: (row) => timestamp(row.effective_at) },
            { heading: t('reference'), cell: (row) => row.booking_reference ?? unavailable },
            { heading: t('entryType'), cell: (row) => label(row.entry_type) },
            { heading: t('bucket'), cell: (row) => label(row.balance_bucket) },
            { heading: t('direction'), cell: (row) => label(row.direction) },
            { heading: t('currency'), cell: (row) => row.currency },
            { heading: t('amount'), cell: (row) => <span className="whitespace-nowrap tabular-nums">{money(row.amount_minor, row)}</span> },
            { heading: t('provenance'), cell: (row) => label(row.provenance) },
            { heading: t('reversesEntry'), cell: (row) => row.reverses_entry_id ?? unavailable },
          ]} />
          <FinancePagination meta={meta} onPage={(page) => setParams({ ...params, page })} />
        </>
      )}</FinanceResult>
    </section>
  );
}
