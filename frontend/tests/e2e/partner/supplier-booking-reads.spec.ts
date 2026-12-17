import { expect, test } from '@playwright/test';
import { AxeBuilder } from '@axe-core/playwright';
import en from '../../../messages/en.json';
import es from '../../../messages/es.json';
import it from '../../../messages/it.json';

const upcoming = process.env.BOOKLY_SUPPLIER_UPCOMING_REFERENCE ?? 'BKO-PART01';
const historical = process.env.BOOKLY_SUPPLIER_HISTORICAL_REFERENCE ?? 'BKO-TEST02';

for (const [locale, messages] of Object.entries({ en, es, it })) {
  test(`${locale} verifies action center and owned booking reads`, async ({ page }) => {
    const dashboard = messages.partner.dashboard.actionCenter;
    const bookings = messages.partner.bookings;
    const main = page.getByRole('main');
    const partner = `/${locale}/partner`;

    await page.goto(partner, { waitUntil: 'domcontentloaded' });
    await expect(main.getByRole('heading', { level: 1, name: dashboard.title })).toBeVisible();
    await expect(main.getByRole('heading', { name: dashboard.account })).toBeVisible();

    await page.goto(`${partner}/bookings?period=history`, { waitUntil: 'domcontentloaded' });
    await expect(main.getByRole('link', { name: historical, exact: true })).toBeVisible();
    await expect(main.getByRole('link', { name: upcoming, exact: true })).toHaveCount(0);

    await main.getByRole('button', { name: bookings.period.all }).click();
    await main.getByRole('searchbox', { name: bookings.filters.search }).fill(upcoming);
    await main.getByRole('button', { name: bookings.filters.apply }).press('Enter');
    await expect(main.getByRole('link', { name: upcoming, exact: true })).toBeVisible();
    await expect(main.getByRole('link', { name: historical, exact: true })).toHaveCount(0);

    const results = await new AxeBuilder({ page }).include('main')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(results.violations).toEqual([]);

    await main.getByRole('link', { name: upcoming, exact: true }).click();
    await expect(main.getByRole('heading', { level: 1, name: bookings.detail.title })).toBeVisible();
    await expect(main.getByText(bookings.detail.confirmation, { exact: true })).toBeVisible();
    await expect(main.getByRole('heading', { name: bookings.detail.audit })).toBeVisible();
  });
}
