'use client';

import { useState } from 'react';
import { useTranslations } from 'next-intl';
import { getPartnerFinanceBookings } from '@/lib/api/partner-finance';
import { formatBasisPoints } from '@/lib/partner-finance/money';
import type { PartnerFinanceBookingItem, PartnerFinanceBookingsParams } from '@/types/partner-finance';
import {
  FinanceBadge, FinanceFilters, FinanceNotice, FinancePagination, FinanceReasonList, FinanceResult,
  FinanceTable, financeChoice, useFinanceDisplay, useFinanceQuery,
} from './FinancePanelParts';

const CHANNELS = ['stripe_destination_charge', 'platform_held_untransferred', 'pre_phase_f'] as const;
const RECONCILIATION = ['reconciled', 'pending', 'discrepancy', 'incomplete'] as const;
const AMOUNTS = [
  'gross_minor', 'supplier_discount_minor', 'platform_discount_minor', 'tax_withheld_minor',
  'commission_minor', 'refund_principal_minor', 'refund_commission_reversal_minor',
  'dispute_hold_minor', 'dispute_loss_minor', 'dispute_fee_minor',
  'manual_adjustment_minor', 'net_supplier_earnings_minor',
] as const satisfies readonly (keyof NonNullable<PartnerFinanceBookingItem['amounts']>)[];
const LIFECYCLE = ['charge_status', 'transfer_status', 'payout_status', 'dispute_status', 'reconciliation_status'] as const;

export function PartnerFinanceBookingsPanel() {
  const t = useTranslations('partner.finance.phaseF');
  const finance = useTranslations('partner.finance');
  const { label, money, date, timestamp, unavailable } = useFinanceDisplay();
  const [params, setParams] = useState<PartnerFinanceBookingsParams>({ page: 1 });
  const query = useFinanceQuery(['bookings', params], (signal) => getPartnerFinanceBookings(params, signal));
  const choices = (values: readonly string[]) => values.map((value) => ({ value, label: label(value) }));

  return (
    <section className="min-w-0 space-y-4">
      <h1 className="text-page-title font-bold">{t('tabs.bookings')}</h1>
      <FinanceNotice>{t('zeroPiiNotice')}</FinanceNotice>
      <FinanceFilters fields={[
        { name: 'search', label: t('referencePrefix'), type: 'search', maxLength: 40 },
        { name: 'from', label: finance('filters.fromLabel'), type: 'date' },
        { name: 'to_exclusive', label: finance('filters.toExclusiveLabel'), type: 'date' },
        { name: 'currency', label: t('currency'), maxLength: 3, pattern: '[A-Za-z]{3}' },
        { name: 'settlement_channel', label: t('channel'), options: choices(CHANNELS) },
        { name: 'reconciliation_status', label: label('reconciliation_status'), options: choices(RECONCILIATION) },
      ]} onApply={(values) => setParams({
        page: 1, search: values.search, from: values.from, to_exclusive: values.to_exclusive,
        currency: values.currency?.toUpperCase(),
        settlement_channel: financeChoice(CHANNELS, values.settlement_channel),
        reconciliation_status: financeChoice(RECONCILIATION, values.reconciliation_status),
      })} />
      <FinanceResult query={query}>{({ data, meta }) => (
        <>
          <p className="text-sm text-text-muted">{finance('filters.effectiveRange', { from: meta.from, toExclusive: meta.to_exclusive })}</p>
          <FinanceTable title={t('tabs.bookings')} rows={data} rowKey={(row) => row.booking_reference} columns={[
            { heading: t('reference'), cell: (row) => row.booking_reference },
            { heading: t('status'), cell: (row) => <FinanceBadge>{label(row.booking_status)}</FinanceBadge> },
            { heading: t('tour'), cell: (row) => row.tour_slug ?? unavailable },
            { heading: t('tourDate'), cell: (row) => date(row.tour_date) },
            { heading: t('recordedAt'), cell: (row) => timestamp(row.recorded_at) },
            { heading: t('currency'), cell: (row) => row.currency },
            { heading: t('channel'), cell: (row) => label(row.settlement_channel) },
            { heading: t('snapshotRate'), cell: (row) => formatBasisPoints(row.commission_snapshot?.rate_bps) ?? unavailable },
            ...AMOUNTS.map((key) => ({
              heading: label(key),
              cell: (row: PartnerFinanceBookingItem) => <span className="whitespace-nowrap tabular-nums">{money(row.amounts?.[key] ?? null, row)}</span>,
            })),
            ...LIFECYCLE.map((key) => ({
              heading: label(key),
              cell: (row: PartnerFinanceBookingItem) => {
                const value = row.lifecycle[key];
                const tone = value === 'reconciled' || (key === 'payout_status' && value === 'paid')
                  ? 'trust' : ['discrepancy', 'incomplete', 'failed'].includes(value) ? 'warning' : 'neutral';
                return <FinanceBadge tone={tone}>{label(key === 'transfer_status' && value === 'succeeded'
                  ? 'transferred_to_connect' : key === 'payout_status' && value === 'paid' ? 'settled_bank_payout' : value)}</FinanceBadge>;
              },
            })),
            { heading: t('provenance'), cell: (row) => label(row.provenance) },
            { heading: t('evidenceGaps'), cell: (row) => row.coverage_reasons.length
              ? <FinanceReasonList reasons={row.coverage_reasons} /> : label('none') },
          ]} />
          <FinancePagination meta={meta} onPage={(page) => setParams({ ...params, page })} />
        </>
      )}</FinanceResult>
    </section>
  );
}
