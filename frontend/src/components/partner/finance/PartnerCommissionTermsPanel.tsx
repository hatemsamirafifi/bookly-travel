'use client';

import { useTranslations } from 'next-intl';
import { getPartnerCommissionTerms } from '@/lib/api/partner-finance';
import { formatBasisPoints } from '@/lib/partner-finance/money';
import type { PartnerCommissionRuleSummary } from '@/types/partner-finance';
import {
  FinanceNotice, FinanceResult, financeCard, financeHeading, useFinanceDisplay, useFinanceQuery,
} from './FinancePanelParts';

function RuleDetails({ rule }: { rule: PartnerCommissionRuleSummary }) {
  const t = useTranslations('partner.finance.phaseF');
  const { label, timestamp, unavailable } = useFinanceDisplay();
  return (
    <div className="space-y-2 rounded-lg border border-border bg-surface-alt p-3">
      <p className="flex flex-wrap items-baseline gap-x-4 gap-y-1">
        <strong className="text-xl tabular-nums">{formatBasisPoints(rule.rate_bps) ?? unavailable}</strong>
        <span className="break-all text-sm text-text-muted">{rule.rule_code} · {t('version', { version: rule.version })}</span>
      </p>
      <dl className="grid gap-2 text-sm sm:grid-cols-2">
        <div><dt className="text-text-muted">{t('commissionBase')}</dt><dd>{label(rule.commission_base_policy)}</dd></div>
        <div><dt className="text-text-muted">{t('refundPolicy')}</dt><dd>{label(rule.partial_refund_policy)}</dd></div>
        <div><dt className="text-text-muted">{t('effectiveFrom')}</dt><dd>{timestamp(rule.effective_from)}</dd></div>
        <div><dt className="text-text-muted">{t('effectiveUntil')}</dt><dd>{rule.effective_until ? timestamp(rule.effective_until) : t('noEnd')}</dd></div>
      </dl>
    </div>
  );
}

export function PartnerCommissionTermsPanel() {
  const t = useTranslations('partner.finance.phaseF');
  const { label, timestamp } = useFinanceDisplay();
  const query = useFinanceQuery(['commission-terms'], getPartnerCommissionTerms);

  return (
    <section className="min-w-0 space-y-4">
      <h1 className="text-page-title font-bold">{t('tabs.commission-terms')}</h1>
      <FinanceNotice>{t('commissionNotice')}</FinanceNotice>
      <FinanceResult query={query}>{({ data }) => (
        <>
          <section className={`${financeCard} space-y-3`}>
            <h2 className={financeHeading}>{t('precedence')}</h2>
            <p className="text-sm text-text-muted">{t('precedenceHelp')}</p>
            <ol className="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
              {data.precedence_order.map((scope, index) => (
                <li key={scope} className="flex items-center gap-2 rounded-lg border border-border bg-surface-alt p-2 text-sm font-semibold">
                  <span aria-hidden="true" className="rounded-md bg-accent px-2 py-1">{index + 1}</span>
                  {label(scope)}
                </li>
              ))}
            </ol>
          </section>
          <div className="grid gap-4 xl:grid-cols-2">
            <section className={`${financeCard} space-y-3`}>
              <h2 className={financeHeading}>{t('defaultRule')}</h2>
              <RuleDetails rule={data.effective_default_rule} />
            </section>
            <section className={`${financeCard} space-y-3`}>
              <h2 className={financeHeading}>{t('activeTier')}</h2>
              {data.active_performance_tier ? (
                <>
                  <p className="break-all font-semibold">{data.active_performance_tier.tier_code}</p>
                  <p className="text-sm text-text-muted">{t('evaluationWindow', {
                    start: timestamp(data.active_performance_tier.evaluation_period_start),
                    end: timestamp(data.active_performance_tier.evaluation_period_end),
                  })}</p>
                  <dl className="grid gap-2 text-sm sm:grid-cols-2">
                    <div><dt className="text-text-muted">{t('effectiveFrom')}</dt><dd>{timestamp(data.active_performance_tier.effective_from)}</dd></div>
                    <div><dt className="text-text-muted">{t('effectiveUntil')}</dt><dd>{data.active_performance_tier.effective_until ? timestamp(data.active_performance_tier.effective_until) : t('noEnd')}</dd></div>
                  </dl>
                  {data.active_performance_tier.rule && <RuleDetails rule={data.active_performance_tier.rule} />}
                </>
              ) : <p className="text-sm text-text-muted">{t('noTier')}</p>}
            </section>
            <section className={`${financeCard} space-y-3`}>
              <h2 className={financeHeading}>{label('supplier_override')}</h2>
              {data.active_supplier_override ? <RuleDetails rule={data.active_supplier_override} /> : <p className="text-sm text-text-muted">{t('noRules')}</p>}
            </section>
            <section className={`${financeCard} space-y-3`}>
              <h2 className={financeHeading}>{t('productOverrides')}</h2>
              {!data.active_product_overrides.length && <p className="text-sm text-text-muted">{t('noRules')}</p>}
              {data.active_product_overrides.map((rule) => (
                <div key={`${rule.tour_id}-${rule.rule_code}-${rule.version}`} className="space-y-2">
                  {rule.tour_id !== null && <p className="text-sm font-semibold">{t('tourNumber', { id: rule.tour_id })}</p>}
                  <RuleDetails rule={rule} />
                </div>
              ))}
            </section>
          </div>
          <section className={`${financeCard} space-y-3`}>
            <h2 className={financeHeading}>{t('scheduledRules')}</h2>
            {!data.upcoming_scheduled_rules.length && <p className="text-sm text-text-muted">{t('noRules')}</p>}
            {data.upcoming_scheduled_rules.map((rule) => (
              <div key={`${rule.scope_type}-${rule.tour_id}-${rule.rule_code}-${rule.version}`} className="space-y-2">
                <p className="text-sm font-semibold">{label(rule.scope_type)}{rule.tour_id !== null && ` · ${t('tourNumber', { id: rule.tour_id })}`}</p>
                <RuleDetails rule={rule} />
              </div>
            ))}
          </section>
        </>
      )}</FinanceResult>
    </section>
  );
}
