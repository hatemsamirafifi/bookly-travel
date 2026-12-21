import { test, expect } from '@playwright/test';

test.describe('Partner Analytics presentation', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/en/partner/analytics');
  });

  test('should display analytics summary cards', async ({ page }) => {
    // The dashboard page shows 4 summary cards
    await expect(page.getByText('Total Bookings')).toBeVisible();
    await expect(page.getByText('Total Revenue')).toBeVisible();
    await expect(page.getByText('Average Rating')).toBeVisible();
    await expect(page.getByText('Conversion Rate')).toBeVisible();
  });

  test('should display analytics values in summary cards', async ({ page }) => {
    // Each card should have a numeric value displayed
    const cards = page.locator('.grid div.bg-white.rounded-xl.border');
    await expect(cards).toHaveCount(4);

    // Values should be visible (could be placeholder data or real data)
    const values = page.locator('.text-2xl.font-bold');
    await expect(values.first()).toBeVisible();
  });

  test('should display bookings over time chart', async ({ page }) => {
    // The chart container should be visible
    await expect(page.getByText('Bookings Over Time')).toBeVisible();

    // The chart should render inside a container
    const chartContainer = page.locator('.recharts-responsive-container');
    await expect(chartContainer).toBeVisible();
  });

  test('should show icon badges on each summary card', async ({ page }) => {
    // Each card has an icon with colored background
    const iconBadges = page.locator('.grid div.bg-white.rounded-xl.border .p-2.rounded-lg');
    // At least 4 icon badges (one per card)
    await expect(iconBadges).toHaveCount(4);
  });

  test('summary cards should be in a responsive grid', async ({ page }) => {
    // Cards grid should adapt to viewport width
    const grid = page.locator('.grid.grid-cols-1');
    await expect(grid).toBeVisible();
  });
});

test.describe('Partner Analytics - Mobile View', () => {
  test('should stack summary cards on mobile', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/en/partner/analytics');

    // Cards should still be visible but in single column
    await expect(page.getByText('Total Bookings')).toBeVisible();
    await expect(page.getByText('Total Revenue')).toBeVisible();
  });

  test('should show chart below cards on mobile', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/en/partner/analytics');

    await expect(page.getByText('Bookings Over Time')).toBeVisible();
  });
});

test.describe('Partner Action Center', () => {
  test('shows the owned API metrics and links to upcoming bookings', async ({ page }) => {
    const metricsResponse = page.waitForResponse((response) =>
      new URL(response.url()).pathname === '/api/partner/action-center'
      && response.request().method() === 'GET'
      && response.ok());
    await page.goto('/en/partner');
    const { data } = await (await metricsResponse).json();
    const main = page.getByRole('main');
    const format = new Intl.NumberFormat('en');
    await expect(main.getByRole('heading', { level: 1, name: 'Action center' })).toBeVisible();
    await expect(main.getByText('Total Bookings', { exact: true })).toHaveCount(0);
    await expect(main.getByRole('heading', { name: 'Bookings Over Time', exact: true })).toHaveCount(0);
    for (const [label, value] of [
      ['Today’s bookings', data.bookings.today],
      ['Upcoming confirmed', data.bookings.upcoming_confirmed],
      ['Participants on upcoming bookings', data.bookings.participants],
    ] as const) {
      await expect(main.locator('dl').filter({ hasText: label }).locator('dd')).toHaveText(format.format(value));
    }
    const link = main.getByRole('link', { name: 'View upcoming bookings' });
    await expect(link).toHaveAttribute('href', '/en/partner/bookings?period=upcoming');
    await link.click();
    await expect(page).toHaveURL(/\/en\/partner\/bookings\?period=upcoming$/);
  });

  test('keeps the action center in view on a narrow screen', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/en/partner');
    const main = page.getByRole('main');
    await expect(main.getByRole('heading', { name: 'Today and upcoming departures' })).toBeVisible();
    await expect(main.getByRole('heading', { name: 'Tours needing attention' })).toBeVisible();
    await expect(main.getByRole('heading', { name: 'Account and payments' })).toBeVisible();
    const hasHorizontalOverflow = await main.evaluate((element) => element.scrollWidth > element.clientWidth);
    expect(hasHorizontalOverflow).toBe(false);
  });
});

test('opens the reviews screen from localized supplier quality signals', async ({ page }) => {
  for (const [locale, linkName] of [
    ['en', 'View reviews'],
    ['es', 'Ver reseñas'],
    ['it', 'Vedi le recensioni'],
  ] as const) {
    const dashboard = page.waitForResponse((response) =>
      new URL(response.url()).pathname === '/api/partner/action-center' && response.ok());
    await page.goto(`/${locale}/partner`);
    const { data } = await (await dashboard).json();
    expect(data.reviews.unanswered_visible_count).toBeGreaterThanOrEqual(0);
    const reviewLink = page.getByRole('link', { name: linkName, exact: true });
    await expect(reviewLink).toBeVisible();
    await expect(reviewLink).toHaveAttribute('href', `/${locale}/partner/reviews`);
  }
  await page.getByRole('link', { name: 'Vedi le recensioni', exact: true }).click();
  await expect(page).toHaveURL(/\/it\/partner\/reviews$/);
});
