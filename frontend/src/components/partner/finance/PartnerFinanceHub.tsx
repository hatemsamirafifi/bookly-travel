'use client';

import { useSearchParams } from 'next/navigation';
import { useTranslations } from 'next-intl';
import { TeamAccessDenied } from '@/components/partner/team/TeamAccessDenied';
import { useAuth } from '@/lib/hooks/useAuth';
import { resolvePartnerNavigation } from '@/lib/partner-team/capabilities';
import { FinanceTabs } from './FinanceTabs';
import { PartnerFinanceOverview } from './PartnerFinanceOverview';
import { PartnerEarningsPanel } from './PartnerEarningsPanel';
import { PartnerFinanceBookingsPanel } from './PartnerFinanceBookingsPanel';
import { PartnerCommissionTermsPanel } from './PartnerCommissionTermsPanel';
import { PartnerSettlementsPanel } from './PartnerSettlementsPanel';
import { PartnerStatementsPanel } from './PartnerStatementsPanel';

const PANELS = {
  overview: PartnerFinanceOverview,
  earnings: PartnerEarningsPanel,
  bookings: PartnerFinanceBookingsPanel,
  'commission-terms': PartnerCommissionTermsPanel,
  settlements: PartnerSettlementsPanel,
  statements: PartnerStatementsPanel,
};
type FinanceSection = keyof typeof PANELS;
const SECTIONS = Object.keys(PANELS) as FinanceSection[];

export function PartnerFinanceHub() {
  const { user } = useAuth();
  const t = useTranslations('partner.finance.phaseF');
  const requested = useSearchParams()?.get('tab');
  const selected = SECTIONS.find((section) => section === requested) ?? 'overview';

  if (!resolvePartnerNavigation(user?.partnerTeam).finance) return <TeamAccessDenied statusCode={403} />;

  function onSelect(section: FinanceSection) {
    const url = new URL(window.location.href);
    url.searchParams.set('tab', section);
    window.history.pushState(null, '', url);
  }

  return (
    <div className="min-w-0 space-y-5 text-primary">
      <FinanceTabs label={t('hub')} selected={selected} onSelect={onSelect} tabs={SECTIONS.map((id) => {
        const Panel = PANELS[id];
        return { id, label: t(`tabs.${id}`), content: () => <Panel /> };
      })} />
    </div>
  );
}
