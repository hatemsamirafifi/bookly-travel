'use client';

import { useState } from 'react';
import { useTranslations } from 'next-intl';
import { getPartnerSettlementDisputes, getPartnerSettlementPayouts, getPartnerSettlementTransfers } from '@/lib/api/partner-finance';
import type { PartnerDisputeItem, PartnerPayoutItem, PartnerSettlementsParams, PartnerSettlementsResponse, PartnerTransferItem } from '@/types/partner-finance';
import { FinanceTabs } from './FinanceTabs';
import {
  FinanceBadge, FinanceFilters, FinanceNotice, FinancePagination, FinanceResult, FinanceTable,
  useFinanceDisplay, useFinanceQuery,
} from './FinancePanelParts';

const READ = {
  transfers: getPartnerSettlementTransfers,
  payouts: getPartnerSettlementPayouts,
  disputes: getPartnerSettlementDisputes,
};
type SettlementTab = keyof typeof READ;
type SettlementItem = PartnerTransferItem | PartnerPayoutItem | PartnerDisputeItem;

const STATUSES: Record<SettlementTab, string[]> = {
  transfers: ['created', 'succeeded', 'paid', 'partially_reversed', 'reversed'],
  payouts: ['pending', 'in_transit', 'paid', 'failed', 'canceled'],
  disputes: ['warning_needs_response', 'warning_under_review', 'warning_closed', 'needs_response', 'under_review', 'won', 'lost'],
};

function SettlementTable({ tab }: { tab: SettlementTab }) {
  const t = useTranslations('partner.finance.phaseF');
  const { label, money, date, timestamp, unavailable } = useFinanceDisplay();
  const [params, setParams] = useState<PartnerSettlementsParams>({ page: 1 });
  const query = useFinanceQuery<PartnerSettlementsResponse<SettlementItem>>(['settlements', tab, params], (signal) => READ[tab](params, signal));
  const title = t(`settlementTabs.${tab}`);
  const columns = {
    transfers: [
      { heading: t('reference'), cell: (row: SettlementItem) => 'booking_reference' in row ? row.booking_reference ?? unavailable : unavailable },
      { heading: t('objectType'), cell: (row: SettlementItem) => 'object_type' in row ? label(row.object_type) : unavailable },
    ],
    payouts: [
      { heading: t('arrival'), cell: (row: SettlementItem) => 'arrival_date' in row ? date(row.arrival_date) : unavailable },
      { heading: t('failureCode'), cell: (row: SettlementItem) => 'failure_code' in row ? row.failure_code ?? unavailable : unavailable },
      { heading: t('failureMessage'), cell: (row: SettlementItem) => 'failure_message' in row ? <span className="block min-w-32 max-w-56 break-words">{row.failure_message ?? unavailable}</span> : unavailable },
    ],
    disputes: [
      { heading: t('reference'), cell: (row: SettlementItem) => 'booking_reference' in row ? row.booking_reference ?? unavailable : unavailable },
      { heading: t('fee'), cell: (row: SettlementItem) => 'fee_minor' in row ? money(row.fee_minor, row) : unavailable },
      { heading: t('evidenceDue'), cell: (row: SettlementItem) => 'evidence_due_at' in row ? timestamp(row.evidence_due_at) : unavailable },
    ],
  };

  return (
    <div className="min-w-0 space-y-4">
      {tab === 'transfers' && <FinanceNotice>{t('transferNotice')}</FinanceNotice>}
      <FinanceFilters fields={[
        { name: 'currency', label: t('currency'), maxLength: 3, pattern: '[A-Za-z]{3}' },
        { name: 'status', label: t('status'), options: STATUSES[tab].map((value) => ({ value, label: label(value) })) },
      ]} onApply={(values) => setParams({ page: 1, currency: values.currency?.toUpperCase(), status: values.status })} />
      <FinanceResult query={query}>{({ data, meta }) => (
        <>
          <FinanceTable title={title} rows={data} rowKey={(row) => row.provider_id} columns={[
            { heading: t('providerId'), cell: (row) => row.provider_id },
            { heading: t('status'), cell: (row) => {
              const paid = tab === 'payouts' && row.status === 'paid';
              const transferred = 'object_type' in row && row.object_type === 'transfer' && ['succeeded', 'paid'].includes(row.status);
              return <FinanceBadge tone={paid || transferred ? 'trust' : row.status === 'failed' ? 'error' : 'neutral'}>{label(
                paid ? 'settled_bank_payout' : transferred ? 'transferred_to_connect' : row.status,
              )}</FinanceBadge>;
            } },
            { heading: t('currency'), cell: (row) => row.currency },
            { heading: t('amount'), cell: (row) => <span className="whitespace-nowrap tabular-nums">{money(row.amount_minor, row)}</span> },
            ...columns[tab],
            { heading: t('providerEvent'), cell: (row) => timestamp(row.provider_event_created_at) },
            { heading: t('evidenceGaps'), cell: (row) => row.is_conflicting
              ? <FinanceBadge tone="warning">{t('conflict')}</FinanceBadge> : label('none') },
          ]} />
          <FinancePagination meta={meta} onPage={(page) => setParams({ ...params, page })} />
        </>
      )}</FinanceResult>
    </div>
  );
}

export function PartnerSettlementsPanel() {
  const t = useTranslations('partner.finance.phaseF');
  const [tab, setTab] = useState<SettlementTab>('transfers');

  return (
    <section className="min-w-0 space-y-4">
      <h1 className="text-page-title font-bold">{t('tabs.settlements')}</h1>
      <FinanceTabs
        label={t('settlementNavigation')}
        selected={tab}
        onSelect={setTab}
        tabs={(['transfers', 'payouts', 'disputes'] as const).map((id) => ({
          id, label: t(`settlementTabs.${id}`), content: () => <SettlementTable tab={id} />,
        }))}
      />
    </section>
  );
}
