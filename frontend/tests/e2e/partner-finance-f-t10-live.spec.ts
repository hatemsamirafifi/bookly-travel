import fs from 'node:fs';
import { test, expect, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import en from '../../messages/en.json';
import es from '../../messages/es.json';
import it from '../../messages/it.json';

interface F10LiveFixtures {
  baseUrl: string;
  owner: { token: string; name: string };
  financeStaff: { token: string; name: string };
  catalogStaff: { token: string; name: string };
  bookingStaff: { token: string; name: string };
  bookingReference: string;
  travelerPiiMarkers: string[];
  statementNumber: string;
  transferProviderId: string;
  payoutProviderId: string;
  disputeProviderId: string;
}

const messages = { en, es, it };
type Locale = keyof typeof messages;

const VIEWPORTS = [
  { width: 390, height: 844 },
  { width: 768, height: 1024 },
  { width: 1024, height: 768 },
  { width: 1440, height: 900 },
] as const;

function loadFixtures(): F10LiveFixtures {
  const filePath = process.env.F10_LIVE_FIXTURES_FILE;
  if (!filePath || !fs.existsSync(filePath)) {
    throw new Error('F10_LIVE_FIXTURES_FILE must point to the disposable live fixture JSON.');
  }
  return JSON.parse(fs.readFileSync(filePath, 'utf8')) as F10LiveFixtures;
}

async function seedAuthToken(page: Page, token: string) {
  await page.addInitScript((tok: string) => {
    window.localStorage.setItem('auth_token', tok);
  }, token);
}

async function assertCleanAndResponsive(page: Page) {
  const { violations } = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
    .analyze();
  expect(
    violations.map(({ id, nodes }) => ({
      id,
      nodes: nodes.map(({ target, failureSummary }) => ({ target, failureSummary })),
    })),
  ).toEqual([]);

  const { scrollWidth, clientWidth } = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
  }));
  expect(scrollWidth).toBeLessThanOrEqual(clientWidth + 1);
}

async function dismissCookieBannerIfVisible(page: Page, locale: Locale) {
  const reject = page.getByRole('button', { name: messages[locale].cookieConsent.reject, exact: true });
  if (await reject.isVisible().catch(() => false)) {
    await reject.click();
  }
}

test.describe.serial('Phase F-T10 Live-Backend Partner Finance E2E & A11y (zero mocks)', () => {
  test.skip(!process.env.F10_LIVE_FIXTURES_FILE, 'Requires disposable F10_LIVE_FIXTURES_FILE seeded by the F-T10 live runner.');
  test.setTimeout(180_000);

  test('verifies live owner & finance staff flows, zero-PII bookings, real PDF/CSV downloads, unauthorized denials, and EN/ES/IT WCAG + responsive matrix', async ({ browser }) => {
    const fx = loadFixtures();
    const baseUrl = fx.baseUrl.replace(/\/$/, '');

    // ─── 1. Delegated finance staff: all 5 tabs, live API headers, zero PII, real PDF/CSV downloads ───
    const finCtx = await browser.newContext({ baseURL: baseUrl });
    const finPage = await finCtx.newPage();
    const finErrors: string[] = [];
    finPage.on('console', (m) => { if (m.type() === 'error') finErrors.push(m.text()); });
    finPage.on('pageerror', (e) => finErrors.push(e.message));
    await seedAuthToken(finPage, fx.financeStaff.token);

    for (const locale of ['en', 'es', 'it'] as const) {
      const copy = messages[locale].partner.finance.phaseF;
      const bookingsPromise = finPage.waitForResponse(
        (res) => res.url().includes('/api/partner/finance/bookings') && res.request().method() === 'GET',
      );
      await finPage.goto(`/${locale}/partner/finance?tab=bookings&from=2026-11-01&to_exclusive=2026-12-01`);
      const bookingsRes = await bookingsPromise;
      expect(bookingsRes.status()).toBe(200);
      expect((bookingsRes.headers()['cache-control'] || '').toLowerCase()).toContain('no-store');

      // Ensure date filter covers seeded November 2026 fixtures cleanly.
      const bookingsBody = await bookingsRes.text();
      for (const marker of fx.travelerPiiMarkers) {
        expect(bookingsBody).not.toContain(marker);
      }
      await expect(finPage.getByText(copy.zeroPiiNotice)).toBeVisible();
      await dismissCookieBannerIfVisible(finPage, locale);

      // Finance staff must NOT see operational bookings, messages, or team links.
      const sidebar = finPage.locator('nav').first();
      await expect(sidebar.getByRole('link', { name: /team/i })).toHaveCount(0);

      for (const vp of VIEWPORTS) {
        await finPage.setViewportSize(vp);
        await assertCleanAndResponsive(finPage);
      }
    }

    // Check full tab sweep + real headers on EN across all 5 Phase F tabs.
    const enCopy = messages.en.partner.finance.phaseF;
    await finPage.setViewportSize({ width: 1440, height: 900 });

    const earningsPromise = finPage.waitForResponse(
      (res) => res.url().includes('/api/partner/finance/earnings') && res.request().method() === 'GET',
    );
    await finPage.goto('/en/partner/finance?tab=earnings');
    const earningsRes = await earningsPromise;
    expect(earningsRes.status()).toBe(200);
    expect((earningsRes.headers()['cache-control'] || '').toLowerCase()).toContain('no-store');
    await dismissCookieBannerIfVisible(finPage, 'en');
    await expect(finPage.getByRole('table', { name: enCopy.ledger })).toBeVisible();
    await assertCleanAndResponsive(finPage);

    const tabs = finPage.getByRole('tablist', { name: enCopy.hub });

    // Owner-only Stripe Connect onboarding CTA must be hidden for delegated finance staff (OC-E1-03).
    await tabs.getByRole('tab', { name: enCopy.tabs.overview, exact: true }).click();
    await expect(finPage.getByRole('button', { name: /complete stripe|start onboarding|connect stripe/i })).toHaveCount(0);

    // Commission terms (SCOPE-08).
    const termsPromise = finPage.waitForResponse(
      (res) => res.url().includes('/api/partner/finance/commission-terms') && res.request().method() === 'GET',
    );
    await tabs.getByRole('tab', { name: enCopy.tabs['commission-terms'], exact: true }).click();
    const termsRes = await termsPromise;
    expect(termsRes.status()).toBe(200);
    expect((termsRes.headers()['cache-control'] || '').toLowerCase()).toContain('no-store');
    await expect(finPage.getByRole('heading', { name: enCopy.defaultRule })).toBeVisible();
    await assertCleanAndResponsive(finPage);

    // Settlements 3-tab separation (transfers vs bank payouts vs disputes).
    const trPromise = finPage.waitForResponse(
      (res) => res.url().includes('/api/partner/finance/settlements/transfers') && res.request().method() === 'GET',
    );
    await tabs.getByRole('tab', { name: enCopy.tabs.settlements, exact: true }).click();
    const trRes = await trPromise;
    expect(trRes.status()).toBe(200);
    expect((trRes.headers()['cache-control'] || '').toLowerCase()).toContain('no-store');
    await expect(finPage.getByRole('rowheader', { name: fx.transferProviderId })).toBeVisible();
    await expect(finPage.getByText(enCopy.transferNotice)).toBeVisible();
    await assertCleanAndResponsive(finPage);

    const settlementTabs = finPage.getByRole('tablist', { name: enCopy.settlementNavigation });
    const poPromise = finPage.waitForResponse(
      (res) => res.url().includes('/api/partner/finance/settlements/payouts') && res.request().method() === 'GET',
    );
    await settlementTabs.getByRole('tab', { name: enCopy.settlementTabs.payouts, exact: true }).click();
    const poRes = await poPromise;
    expect(poRes.status()).toBe(200);
    await expect(finPage.getByRole('rowheader', { name: fx.payoutProviderId })).toBeVisible();
    await expect(finPage.getByText(enCopy.transferNotice)).toHaveCount(0);

    const dpPromise = finPage.waitForResponse(
      (res) => res.url().includes('/api/partner/finance/settlements/disputes') && res.request().method() === 'GET',
    );
    await settlementTabs.getByRole('tab', { name: enCopy.settlementTabs.disputes, exact: true }).click();
    const dpRes = await dpPromise;
    expect(dpRes.status()).toBe(200);
    await expect(finPage.getByRole('rowheader', { name: fx.disputeProviderId })).toBeVisible();

    // Statements + non-fiscal disclaimer + NO XLSX button + real PDF/CSV downloads.
    const stmtsPromise = finPage.waitForResponse(
      (res) => res.url().includes('/api/partner/finance/statements') && !res.url().includes(fx.statementNumber),
    );
    await tabs.getByRole('tab', { name: enCopy.tabs.statements, exact: true }).click();
    const stmtsRes = await stmtsPromise;
    expect(stmtsRes.status()).toBe(200);
    await expect(finPage.getByRole('link', { name: fx.statementNumber })).toBeVisible();
    await finPage.getByRole('link', { name: fx.statementNumber }).click();
    await expect(finPage.getByRole('button', { name: /xlsx/i })).toHaveCount(0);
    await expect(finPage.getByText(/NOT a tax invoice/i)).toBeVisible();
    await assertCleanAndResponsive(finPage);

    // Verify real PDF and CSV downloads directly against the live backend with auth header.
    const pdfRes = await finCtx.request.get(`${baseUrl}/api/partner/finance/statements/${encodeURIComponent(fx.statementNumber)}/download?format=pdf&locale=en`, {
      headers: { Authorization: `Bearer ${fx.financeStaff.token}` },
    });
    expect(pdfRes.status()).toBe(200);
    expect((pdfRes.headers()['cache-control'] || '').toLowerCase()).toContain('no-store');
    expect(pdfRes.headers()['x-document-classification']).toBe('settlement_statement_non_fiscal');
    expect(pdfRes.headers()['x-content-type-options']).toBe('nosniff');
    expect(pdfRes.headers()['content-disposition'] || '').toContain('attachment');
    const pdfBytes = await pdfRes.body();
    expect(pdfBytes.subarray(0, 5).toString('utf8')).toBe('%PDF-');

    const csvRes = await finCtx.request.get(`${baseUrl}/api/partner/finance/statements/${encodeURIComponent(fx.statementNumber)}/download?format=csv&locale=en`, {
      headers: { Authorization: `Bearer ${fx.financeStaff.token}` },
    });
    expect(csvRes.status()).toBe(200);
    expect((csvRes.headers()['cache-control'] || '').toLowerCase()).toContain('no-store');
    expect(csvRes.headers()['x-document-classification']).toBe('settlement_statement_non_fiscal');
    const csvText = await csvRes.text();
    expect(csvText).toContain('settlement_statement_non_fiscal');
    for (const marker of fx.travelerPiiMarkers) {
      expect(csvText).not.toContain(marker);
    }

    expect(finErrors).toEqual([]);
    await finCtx.close();

    // ─── 2. Owner accesses finance hub with live API ──────────────────────────
    const ownerCtx = await browser.newContext({ baseURL: baseUrl });
    const ownerPage = await ownerCtx.newPage();
    await seedAuthToken(ownerPage, fx.owner.token);
    await ownerPage.goto('/en/partner/finance?tab=overview');
    await dismissCookieBannerIfVisible(ownerPage, 'en');
    await expect(ownerPage.getByRole('tablist', { name: enCopy.hub })).toBeVisible();
    await assertCleanAndResponsive(ownerPage);
    await ownerCtx.close();

    // ─── 3. Unauthorized roles see accessible TeamAccessDenied ────────────────
    for (const [roleLabel, token] of [
      ['catalog', fx.catalogStaff.token],
      ['booking', fx.bookingStaff.token],
    ] as const) {
      const deniedCtx = await browser.newContext({ baseURL: baseUrl });
      const deniedPage = await deniedCtx.newPage();
      const leakedFinanceRequests: string[] = [];
      deniedPage.on('request', (req) => {
        if (req.url().includes('/api/partner/finance/')) {
          leakedFinanceRequests.push(req.url());
        }
      });
      await seedAuthToken(deniedPage, token);
      await deniedPage.goto('/en/partner/finance');
      await dismissCookieBannerIfVisible(deniedPage, 'en');
      await expect(deniedPage.locator('main')).toContainText(/403|access|denied|permission|authorized/i);
      expect(leakedFinanceRequests, `${roleLabel} must not call partner finance API`).toEqual([]);
      await assertCleanAndResponsive(deniedPage);
      await deniedCtx.close();
    }
  });
});
