import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import en from '../../../messages/en.json';
import es from '../../../messages/es.json';
import it from '../../../messages/it.json';
import { navigationForPartnerRole } from '../../../src/lib/partner-team/capabilities';
import type { PartnerTeamRole } from '../../../src/types/partner-team';
import {
  bookingsFixture, commissionFixture, disputeFixture, earningsFixture, financePage, payoutFixture,
  previousStatementFixture, previousStatementNumber, readinessFixture, statementDetailFixture,
  statementNumber, statementsFixture, summaryFixture, transferFixture,
} from '../../fixtures/partner-finance';

const messages = { en, es, it };
type Locale = keyof typeof messages;
const authToken = 'mock-phase-f-finance-token';
const financePath = '/api/partner/finance';

async function mockSession(page: Page, role: PartnerTeamRole, locale: Locale) {
  const errors: string[] = [];
  const financeRequests: string[] = [];
  page.on('console', (message) => { if (message.type() === 'error') errors.push(message.text()); });
  page.on('pageerror', (error) => errors.push(error.message));
  await page.addInitScript((token) => localStorage.setItem('auth_token', token), authToken);

  const getResponses: Record<string, unknown> = {
    '/api/public/auth/me': {
      data: { user: {
        id: 90, name: 'Bookly Demo', email: 'finance@example.test', role: 'partner', locale, email_verified: true,
        created_at: '2026-12-01T00:00:00Z', last_login_at: null,
        partner_team: { role, is_owner: role === 'owner', membership_id: 1, navigation: navigationForPartnerRole(role) },
      } },
    },
    [`${financePath}/summary`]: summaryFixture,
    [`${financePath}/connect-readiness`]: readinessFixture,
    [`${financePath}/earnings`]: earningsFixture,
    [`${financePath}/bookings`]: bookingsFixture,
    [`${financePath}/commission-terms`]: commissionFixture,
    [`${financePath}/settlements/transfers`]: { data: [transferFixture], meta: financePage },
    [`${financePath}/settlements/payouts`]: { data: [payoutFixture], meta: financePage },
    [`${financePath}/settlements/disputes`]: { data: [disputeFixture], meta: financePage },
    [`${financePath}/statements`]: statementsFixture,
    [`${financePath}/statements/${statementNumber}`]: statementDetailFixture,
    [`${financePath}/statements/${previousStatementNumber}`]: previousStatementFixture,
  };
  await page.route('**/api/**', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    const headers = {
      'access-control-allow-origin': request.headers().origin ?? 'http://127.0.0.1:3109',
      'access-control-allow-credentials': 'true',
      'access-control-allow-headers': 'authorization, content-type, accept, accept-language',
      'access-control-allow-methods': 'GET, OPTIONS',
      'access-control-expose-headers': 'Content-Disposition, X-Document-Classification',
      'cache-control': 'private, no-store',
    };
    if (request.method() === 'OPTIONS') return route.fulfill({ status: 204, headers });
    if (url.pathname.startsWith(`${financePath}/`)) financeRequests.push(url.pathname);
    if (request.method() !== 'GET' || request.headers().authorization !== `Bearer ${authToken}`) {
      errors.push(`Unexpected request: ${request.method()} ${url.pathname}`);
      return route.fulfill({ status: 403, headers, json: { message: 'Unexpected request' } });
    }
    if (url.pathname === `${financePath}/statements/${statementNumber}/download`) {
      const format = url.searchParams.get('format');
      if (format !== 'pdf' && format !== 'csv') {
        return route.fulfill({ status: 422, headers, json: { error_code: 'UNSUPPORTED_EXPORT_FORMAT' } });
      }
      return route.fulfill({
        headers: {
          ...headers,
          'content-disposition': `attachment; filename="${statementNumber}.${format}"`,
          'x-document-classification': 'settlement_statement_non_fiscal',
        },
        contentType: format === 'pdf' ? 'application/pdf' : 'text/csv',
        body: format === 'pdf' ? '%PDF-1.7' : 'line_number,amount_minor\n1,17000',
      });
    }
    if (!(url.pathname in getResponses)) {
      errors.push(`Unmocked API request: ${url.pathname}`);
      return route.fulfill({ status: 404, headers, json: { message: 'Unmocked API request' } });
    }
    return route.fulfill({ headers, json: getResponses[url.pathname] });
  });
  return { errors, financeRequests };
}

async function expectAccessibleAndContained(page: Page) {
  const { violations } = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
  expect(violations.map(({ id, nodes }) => ({ id, nodes: nodes.map(({ target, failureSummary }) => ({ target, failureSummary })) }))).toEqual([]);
  const { scrollWidth, clientWidth } = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
  }));
  expect(scrollWidth).toBeLessThanOrEqual(clientWidth + 1);
}

for (const locale of ['en', 'es', 'it'] as const) {
  const copy = messages[locale].partner.finance.phaseF;
  for (const width of [390, 768, 1024, 1440]) {
    test(`${locale} at ${width}px: all finance views are accessible and fit the viewport`, async ({ page }) => {
      test.setTimeout(60_000);
      const { errors } = await mockSession(page, 'finance', locale);
      await page.setViewportSize({ width, height: 900 });
      await page.goto(`/${locale}/partner/finance?tab=earnings`);
      const tabs = page.getByRole('tablist', { name: copy.hub });
      await expect(page.getByRole('table', { name: copy.ledger })).toBeVisible();
      await expect(page.getByRole('heading', { name: 'ZZZ' })).toBeVisible();
      await expectAccessibleAndContained(page);
      await page.getByRole('button', { name: messages[locale].cookieConsent.reject, exact: true }).click();

      await tabs.getByRole('tab', { name: copy.tabs.bookings, exact: true }).click();
      await expect(page.getByRole('rowheader', { name: 'BKO-8K2M9Q' })).toBeVisible();
      await expect(page.getByText(copy.zeroPiiNotice)).toBeVisible();
      await expectAccessibleAndContained(page);

      await tabs.getByRole('tab', { name: copy.tabs['commission-terms'], exact: true }).click();
      await expect(page.getByRole('heading', { name: copy.defaultRule })).toBeVisible();
      await expectAccessibleAndContained(page);

      await tabs.getByRole('tab', { name: copy.tabs.settlements, exact: true }).click();
      await expect(page.getByRole('rowheader', { name: 'tr_example' })).toBeVisible();
      await expect(page.getByText(copy.transferNotice)).toBeVisible();
      await expect(page.getByText(copy.labels.transferred_to_connect)).toBeVisible();
      await expectAccessibleAndContained(page);

      const settlements = page.getByRole('tablist', { name: copy.settlementNavigation });
      await settlements.getByRole('tab', { name: copy.settlementTabs.transfers }).press('ArrowRight');
      await expect(settlements.getByRole('tab', { name: copy.settlementTabs.payouts })).toBeFocused();
      await expect(page.getByRole('rowheader', { name: 'po_example' })).toBeVisible();
      await expect(page.getByText(copy.labels.settled_bank_payout)).toBeVisible();
      await expect(page.getByText(copy.transferNotice)).toHaveCount(0);
      await expectAccessibleAndContained(page);

      await settlements.getByRole('tab', { name: copy.settlementTabs.disputes }).click();
      await expect(page.getByRole('rowheader', { name: 'dp_example' })).toBeVisible();
      await expectAccessibleAndContained(page);

      await tabs.getByRole('tab', { name: copy.tabs.statements, exact: true }).click();
      const statement = page.getByRole('link', { name: statementNumber });
      await expect(statement).toBeVisible();
      await expect(page.getByText(copy.nonFiscalNotice)).toBeVisible();
      await expectAccessibleAndContained(page);

      await statement.click();
      await expect(page.getByRole('table', { name: copy.lines })).toBeVisible();
      await expect(page.getByText(copy.nonFiscalNotice)).toBeVisible();
      await expect(page.getByRole('button', { name: copy.downloadPdf })).toBeVisible();
      await expect(page.getByRole('button', { name: copy.downloadCsv })).toBeVisible();
      await expect(page.getByRole('button', { name: /xlsx/i })).toHaveCount(0);
      await expectAccessibleAndContained(page);
      expect(errors).toEqual([]);
    });
  }
}

for (const [role, locale, width] of [['catalog', 'es', 390], ['booking', 'it', 1440]] as const) {
  test(`${role} cannot access finance and sees an accessible denial`, async ({ page }) => {
    const { errors, financeRequests } = await mockSession(page, role, locale);
    await page.setViewportSize({ width, height: 900 });
    await page.goto(`/${locale}/partner/finance?tab=statements`);
    await expect(page.getByRole('main').getByRole('alert')).toContainText(messages[locale].partner.team.denied.title);
    await expect(page.getByRole('tablist')).toHaveCount(0);
    await expectAccessibleAndContained(page);
    expect(financeRequests).toEqual([]);
    expect(errors).toEqual([]);
  });
}
