import { fireEvent, screen, within } from '@testing-library/react';
import { getPartnerConnectReadiness, getPartnerFinanceEarnings, getPartnerFinanceSummary, getPartnerSettlementStatements } from '@/lib/api/partner-finance';
import { navigationForPartnerRole } from '@/lib/partner-team/capabilities';
import type { PartnerTeamRole } from '@/types/partner-team';
import {
  earningsFixture, readinessFixture, statementsFixture, summaryFixture,
} from '../../../../../tests/fixtures/partner-finance';
import { PartnerFinanceHub } from '../PartnerFinanceHub';
import { mockFinanceHistory, renderFinance, testTranslations, useTestSearchParams } from '../../../../../tests/fixtures/partner-finance-test-utils';

jest.mock('next-intl', () => ({
  useLocale: () => 'en',
  useTranslations: (...args: Parameters<typeof testTranslations>) => testTranslations(...args),
}));
jest.mock('next/navigation', () => ({ useSearchParams: () => useTestSearchParams() }));
jest.mock('@/lib/hooks/useAuth', () => ({
  useAuth: () => ({
    user: {
      id: 1, role: 'partner', partnerTeam: { role: mockRole, navigation: navigationForPartnerRole(mockRole) },
    },
    sessionVersion: 1,
  }),
}));
jest.mock('@/lib/api/partner-finance', () => ({
  getPartnerConnectReadiness: jest.fn(),
  getPartnerFinanceSummary: jest.fn(),
  getPartnerFinanceEarnings: jest.fn(),
  getPartnerSettlementStatements: jest.fn(),
}));

let mockRole: PartnerTeamRole;

beforeEach(() => {
  jest.clearAllMocks();
  mockRole = 'owner';
  mockFinanceHistory('/en/partner/finance');
  jest.mocked(getPartnerFinanceSummary).mockResolvedValue(summaryFixture);
  jest.mocked(getPartnerConnectReadiness).mockResolvedValue(readinessFixture);
  jest.mocked(getPartnerFinanceEarnings).mockResolvedValue(earningsFixture);
  jest.mocked(getPartnerSettlementStatements).mockResolvedValue(statementsFixture);
});
afterEach(() => jest.restoreAllMocks());

it.each(['owner', 'finance'] as const)('allows %s but only the owner can onboard', async (role) => {
  mockRole = role;
  renderFinance(<PartnerFinanceHub />);
  expect(within(screen.getByRole('tablist')).getAllByRole('tab')).toHaveLength(6);
  await screen.findByText('Not connected');
  const action = screen.queryByRole('button', { name: 'Start or continue Stripe onboarding' });
  if (role === 'owner') expect(action).toBeVisible();
  else expect(action).not.toBeInTheDocument();
});

it.each(['catalog', 'booking', 'marketing', 'read_only'] as const)('denies %s before fetching finance records', (role) => {
  mockRole = role;
  renderFinance(<PartnerFinanceHub />);
  expect(screen.getByRole('alert')).toHaveTextContent(testTranslations('partner.team.denied')('title'));
  expect(screen.queryByRole('tablist')).not.toBeInTheDocument();
  expect(getPartnerFinanceSummary).not.toHaveBeenCalled();
});

it('selects a deep-linked tab and synchronizes click and keyboard navigation with the URL', async () => {
  window.history.replaceState(null, '', '?tab=earnings&onboarding=return');
  renderFinance(<PartnerFinanceHub />);
  const tab = (name: string) => screen.getByRole('tab', { name });
  expect(tab('Earnings')).toHaveAttribute('aria-selected', 'true');
  expect(screen.getByRole('tabpanel').id).toBe(tab('Earnings').getAttribute('aria-controls'));
  await screen.findByText('Ledger history', { selector: 'h2' });

  fireEvent.click(tab('Overview'));
  expect(window.location.search).toBe('?tab=overview&onboarding=return');
  fireEvent.keyDown(tab('Overview'), { key: 'ArrowLeft' });
  expect(tab('Statements')).toHaveFocus();
  expect(tab('Statements')).toHaveAttribute('aria-selected', 'true');
  expect(window.location.search).toContain('tab=statements');
  fireEvent.keyDown(tab('Statements'), { key: 'Home' });
  expect(tab('Overview')).toHaveFocus();
  fireEvent.keyDown(tab('Overview'), { key: 'ArrowRight' });
  expect(tab('Earnings')).toHaveFocus();
  fireEvent.keyDown(tab('Earnings'), { key: 'End' });
  expect(tab('Statements')).toHaveFocus();
  await screen.findByRole('table', { name: 'Statements' });
});
